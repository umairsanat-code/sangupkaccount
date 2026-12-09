<?php

namespace App\Services\Pnr;

use App\Mail\PnrPassedReminder;
use App\Mail\PnrTravelReminder;
use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use App\Models\PnrAlertLog;
use App\Services\GreenApiService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Once-a-day reminders, sent by the alert check (App\Services\Pnr\AlertRunner, every minute); nothing goes out
 * before the daily time in PNR alert settings (08:00 Madrid by default).
 *
 *  - 🔔 TTL passed, not ticketed yet: a Reserved PNR whose time limit has passed (the "⛔ TTL passed" alert went
 *    out when it passed) is reminded to the team from the next day on: every M days (default 7), and every day
 *    once the travel date is within N days (default 7), up to the travel date. PNRs without a travel date are
 *    reminded every M days. It stops as soon as the PNR is ticketed, gets a new time limit (e.g. rebooked
 *    with a new PNR) or is marked Expired / Cancelled, and after the travel date.
 *  - 🧳 Still on hold: a Reserved (not ticketed) PNR whose travel date is within N days (default 30) is sent
 *    to the team, then again every M days (default 7) for as long as it stays on hold. While the reminders
 *    above are on, a PNR whose time limit has passed gets those instead.
 *  - ✈️ Travelling today: every ticketed or on-hold booking with today's travel date is posted in its own
 *    WhatsApp group (chosen in the settings). On-hold ones are flagged as not ticketed.
 *
 * The first two go to the same emails / WhatsApp group as the time-limit alerts; all PNRs due on a day go out
 * as one message. Each send is recorded in pnr_alert_logs (level ttl_passed / travel_hold / travel_today,
 * ttl_at = the day), so nothing is sent twice and a failed send is retried on the next checks that day,
 * further apart each time (PnrAlertLog::shouldSend).
 */
class TravelReminderSender
{
    public const PASSED = 'ttl_passed';
    public const HOLD = 'travel_hold';
    public const TODAY = 'travel_today';
    /** Log channel of the "travelling today" WhatsApp group. */
    public const TODAY_CHANNEL = 'whatsapp_today';

    public static function settings(): array
    {
        $time = (string) AppSetting::get('pnr.daily_time', '08:00');

        return [
            'time'       => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '08:00',
            'hold_days'  => max(0, (int) AppSetting::get('pnr.travel_hold_days', 30)),
            'hold_every' => max(1, (int) AppSetting::get('pnr.travel_hold_every', 7)),
            'today'      => (bool) AppSetting::get('pnr.travel_today', '1'),
            // 🔔 TTL passed, not ticketed yet: on/off, every how many days, and every day this close to travel
            'passed'       => (bool) AppSetting::get('pnr.passed_reminders', '1'),
            'passed_every' => max(1, (int) AppSetting::get('pnr.passed_every', 7)),
            'passed_daily' => max(0, (int) AppSetting::get('pnr.passed_daily_days', 7)),
        ];
    }

    /**
     * @return array{note:string, passed:int, hold:int, today:int, sent:array, skipped:array, failed:array}
     */
    public function run(bool $dryRun = false, ?Carbon $now = null): array
    {
        $now = $now ? $now->copy() : Carbon::now();
        $local = $now->copy()->timezone(PnrTracker::TIMEZONE);
        $settings = self::settings();
        $result = ['note' => '', 'passed' => 0, 'hold' => 0, 'today' => 0, 'sent' => [], 'skipped' => [], 'failed' => []];

        if ($local->format('H:i') < $settings['time']) {
            $result['note'] = 'go out at ' . $settings['time'] . ' (Madrid)';
            return $result;
        }
        $day = $local->toDateString();

        $this->ttlPassed($day, $settings, $now, $dryRun, $result);
        $this->onHold($day, $settings, $now, $dryRun, $result);
        $this->travellingToday($day, $settings, $now, $dryRun, $result);
        $result['note'] = $result['passed'] . ' with the TTL passed (not ticketed), '
            . $result['hold'] . ' on hold with a travel date soon, ' . $result['today'] . ' travelling today';

        return $result;
    }

    /**
     * Should a PNR whose TTL has passed be reminded every day? Yes once its travel date is this close
     * (the last week by default); otherwise every few days.
     */
    public static function passedDaily(DailySaleTicket $ticket, array $settings, Carbon $now): bool
    {
        return $ticket->travel_date !== null && PnrTracker::daysUntil($ticket->travel_date, $now) <= $settings['passed_daily'];
    }

    private function ttlPassed(string $day, array $settings, Carbon $now, bool $dryRun, array &$result): void
    {
        $channels = PnrAlertSender::channels();
        if (!$settings['passed'] || !$channels) {
            return;
        }

        // TTL passed before today (the "⛔ TTL passed" alert went out when it passed), travel date not gone yet
        $startOfDay = Carbon::parse($day, PnrTracker::TIMEZONE)->timezone('UTC');
        $tickets = DailySaleTicket::open()
            ->with(['airline', 'user'])
            ->where('time_limit', '<', $startOfDay)
            ->where(function ($q) use ($day) {
                $q->whereNull('travel_date')->orWhere('travel_date', '>=', $day);
            })
            ->orderByRaw('travel_date IS NULL')
            ->orderBy('travel_date')
            ->orderBy('time_limit')
            ->get();
        $result['passed'] = $tickets->count();
        if ($tickets->isEmpty()) {
            return;
        }

        $lastSent = $this->lastSent(self::PASSED, $tickets);

        foreach ($channels as $channel) {
            $due = [];
            foreach ($tickets as $ticket) {
                $log = $this->log($ticket, self::PASSED, $day, $channel);
                if (!$log->shouldSend($now)) {
                    continue;
                }
                // every day close to travel; otherwise every N days, counted from the last reminder about this
                // time limit: a reminder sent on day D was about a time limit that passed before D, so one sent on or
                // before the day this time limit passed was about an earlier one, and a new time limit that passes
                // starts again the next morning. A failed one from today is simply retried.
                if (!$log->exists && !self::passedDaily($ticket, $settings, $now)) {
                    $last = $lastSent[$ticket->id . '|' . $channel] ?? null;
                    $passedOn = $ticket->time_limit->copy()->timezone(PnrTracker::TIMEZONE)->toDateString();
                    if ($last && $last > $passedOn && Carbon::parse($last)->diffInDays(Carbon::parse($day)) < $settings['passed_every']) {
                        continue;
                    }
                }
                $due[] = $ticket;
            }
            if ($due) {
                $this->deliver($channel, self::PASSED, $day, $due, $now, $dryRun, $result);
            }
        }
    }

    private function onHold(string $day, array $settings, Carbon $now, bool $dryRun, array &$result): void
    {
        $channels = PnrAlertSender::channels();
        if ($settings['hold_days'] === 0 || !$channels) {
            return;
        }

        $tickets = DailySaleTicket::open()
            ->with(['airline', 'user'])
            ->whereNotNull('travel_date')
            ->whereBetween('travel_date', [$day, Carbon::parse($day)->addDays($settings['hold_days'])->toDateString()])
            ->when($settings['passed'], function ($query) use ($now) {
                // a PNR whose time limit has passed gets the "TTL passed" reminders instead (ttlPassed)
                $query->where(function ($q) use ($now) {
                    $q->whereNull('time_limit')->orWhere('time_limit', '>=', $now->copy()->timezone('UTC'));
                });
            })
            ->orderBy('travel_date')
            ->orderBy('time_limit')
            ->get();
        $result['hold'] = $tickets->count();
        if ($tickets->isEmpty()) {
            return;
        }

        $lastSent = $this->lastSent(self::HOLD, $tickets);

        foreach ($channels as $channel) {
            $due = [];
            foreach ($tickets as $ticket) {
                $log = $this->log($ticket, self::HOLD, $day, $channel);
                if (!$log->shouldSend($now)) {
                    continue;
                }
                // a new reminder only every N days (a failed one from today is simply retried)
                $last = $lastSent[$ticket->id . '|' . $channel] ?? null;
                if (!$log->exists && $last && Carbon::parse($last)->diffInDays(Carbon::parse($day)) < $settings['hold_every']) {
                    continue;
                }
                $due[] = $ticket;
            }
            if ($due) {
                $this->deliver($channel, self::HOLD, $day, $due, $now, $dryRun, $result);
            }
        }
    }

    private function travellingToday(string $day, array $settings, Carbon $now, bool $dryRun, array &$result): void
    {
        if (!$settings['today']) {
            return;
        }

        $tickets = DailySaleTicket::with(['airline', 'user'])
            ->whereIn('status', array_merge(DailySaleTicket::TICKETED_STATUSES, DailySaleTicket::OPEN_STATUSES))
            ->where('travel_date', $day)
            ->orderBy('pnr')
            ->get();
        $result['today'] = $tickets->count();

        $due = [];
        foreach ($tickets as $ticket) {
            if ($this->log($ticket, self::TODAY, $day, self::TODAY_CHANNEL)->shouldSend($now)) {
                $due[] = $ticket;
            }
        }
        if ($due) {
            $this->deliver(self::TODAY_CHANNEL, self::TODAY, $day, $due, $now, $dryRun, $result);
        }
    }

    private function deliver(string $channel, string $level, string $day, array $tickets, Carbon $now, bool $dryRun, array &$result): void
    {
        $what = [
            self::PASSED => 'TTL passed, not ticketed',
            self::HOLD   => 'on hold, travel soon',
            self::TODAY  => 'travelling today',
        ][$level] . ' → ' . $channel;
        $pnrs = collect($tickets)->pluck('pnr')->implode(', ');

        if ($dryRun) {
            $result['sent'][] = "[dry run] $what: $pnrs";
            return;
        }

        try {
            $this->send($channel, $level, $tickets, $now);
            $this->mark($tickets, $level, $day, $channel, 'sent', null, $now);
            $result['sent'][] = "$what: $pnrs";
        } catch (NotConfiguredException $e) {
            // Not set up yet: nothing is recorded, so the reminder still goes out once it is configured.
            $result['skipped'][] = "$what: " . $e->getMessage();
        } catch (Throwable $e) {
            $this->mark($tickets, $level, $day, $channel, 'failed', $e->getMessage(), $now);
            $result['failed'][] = "$what: " . $e->getMessage();
        }
    }

    /** Send one reminder listing the given PNRs. Throws on failure. */
    public function send(string $channel, string $level, array $tickets, Carbon $now): void
    {
        if ($channel === 'email') {
            $emails = PnrAlertSender::emails();
            if (!$emails) {
                throw new NotConfiguredException('no team emails in PNR alert settings');
            }
            Mail::to($emails)->send($level === self::PASSED ? new PnrPassedReminder($tickets, $now) : new PnrTravelReminder($tickets, $now));
            return;
        }

        if ($channel === self::TODAY_CHANNEL) {
            $group = AppSetting::get('pnr.whatsapp_today_group_id');
            $text = TravelReminderMessage::today($tickets, $now);
            $missing = '"Travelling today" WhatsApp group not chosen in PNR alert settings';
        } else {
            $group = AppSetting::get('pnr.whatsapp_group_id');
            $text = $level === self::PASSED ? TravelReminderMessage::ttlPassed($tickets, $now) : TravelReminderMessage::onHold($tickets, $now);
            $missing = 'WhatsApp group not connected in PNR alert settings';
        }

        $whatsapp = GreenApiService::fromSettings();
        if (!$whatsapp->isConfigured() || !$group) {
            throw new NotConfiguredException($missing);
        }
        $whatsapp->sendMessage($group, $text);
    }

    /** The last day a reminder of this kind was sent, per PNR + channel: ["id|channel" => "Y-m-d"]. */
    private function lastSent(string $level, Collection $tickets): Collection
    {
        return PnrAlertLog::where('level', $level)
            ->where('status', 'sent')
            ->whereIn('daily_sale_ticket_id', $tickets->pluck('id'))
            ->selectRaw('daily_sale_ticket_id, channel, MAX(ttl_at) AS last_day')
            ->groupBy('daily_sale_ticket_id', 'channel')
            ->get()
            ->mapWithKeys(function ($log) {
                return [$log->daily_sale_ticket_id . '|' . $log->channel => substr($log->last_day, 0, 10)];
            });
    }

    private function log(DailySaleTicket $ticket, string $level, string $day, string $channel): PnrAlertLog
    {
        return PnrAlertLog::firstOrNew([
            'daily_sale_ticket_id' => $ticket->id,
            'level'                => $level,
            'ttl_at'               => $day . ' 00:00:00', // the day of the reminder (Madrid date)
            'channel'              => $channel,
        ], ['status' => 'pending', 'attempts' => 0]);
    }

    private function mark(array $tickets, string $level, string $day, string $channel, string $status, ?string $error, Carbon $now): void
    {
        foreach ($tickets as $ticket) {
            $this->log($ticket, $level, $day, $channel)->recordAttempt($status, $error, $now);
        }
    }
}
