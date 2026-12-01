<?php

namespace App\Services\Pnr;

use App\Mail\PnrTravelReminder;
use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use App\Models\PnrAlertLog;
use App\Services\GreenApiService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Once-a-day reminders about the travel date, sent by `php artisan pnr:alerts` (which runs every 5 minutes);
 * nothing goes out before the daily time in PNR alert settings (08:00 Madrid by default).
 *
 *  - 🧳 Still on hold: a Reserved (not ticketed) PNR whose travel date is within N days (default 30) is sent
 *    to the team (the same emails / WhatsApp group as the time-limit alerts), then again every M days
 *    (default 7) for as long as it stays on hold. All PNRs due on a day go out as one message.
 *  - ✈️ Travelling today: every ticketed or on-hold booking with today's travel date is posted in its own
 *    WhatsApp group (chosen in the settings). On-hold ones are flagged as not ticketed.
 *
 * Each send is recorded in pnr_alert_logs (level travel_hold / travel_today, ttl_at = the day), so nothing
 * is sent twice and a failed send is retried on the next runs (up to PnrAlertSender::MAX_ATTEMPTS).
 */
class TravelReminderSender
{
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
        ];
    }

    /**
     * @return array{note:string, hold:int, today:int, sent:array, skipped:array, failed:array}
     */
    public function run(bool $dryRun = false, ?Carbon $now = null): array
    {
        $now = $now ? $now->copy() : Carbon::now();
        $local = $now->copy()->timezone(PnrTracker::TIMEZONE);
        $settings = self::settings();
        $result = ['note' => '', 'hold' => 0, 'today' => 0, 'sent' => [], 'skipped' => [], 'failed' => []];

        if ($local->format('H:i') < $settings['time']) {
            $result['note'] = 'go out at ' . $settings['time'] . ' (Madrid)';
            return $result;
        }
        $day = $local->toDateString();

        $this->onHold($day, $settings, $now, $dryRun, $result);
        $this->travellingToday($day, $settings, $now, $dryRun, $result);
        $result['note'] = $result['hold'] . ' on hold with a travel date soon, ' . $result['today'] . ' travelling today';

        return $result;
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
            ->orderBy('travel_date')
            ->orderBy('time_limit')
            ->get();
        $result['hold'] = $tickets->count();
        if ($tickets->isEmpty()) {
            return;
        }

        // the last day a reminder was sent, per PNR + channel
        $lastSent = PnrAlertLog::where('level', self::HOLD)
            ->where('status', 'sent')
            ->whereIn('daily_sale_ticket_id', $tickets->pluck('id'))
            ->selectRaw('daily_sale_ticket_id, channel, MAX(ttl_at) AS last_day')
            ->groupBy('daily_sale_ticket_id', 'channel')
            ->get()
            ->mapWithKeys(function ($log) {
                return [$log->daily_sale_ticket_id . '|' . $log->channel => substr($log->last_day, 0, 10)];
            });

        foreach ($channels as $channel) {
            $due = [];
            foreach ($tickets as $ticket) {
                $log = $this->log($ticket, self::HOLD, $day, $channel);
                if ($log->status === 'sent' || $log->attempts >= PnrAlertSender::MAX_ATTEMPTS) {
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
            $log = $this->log($ticket, self::TODAY, $day, self::TODAY_CHANNEL);
            if ($log->status !== 'sent' && $log->attempts < PnrAlertSender::MAX_ATTEMPTS) {
                $due[] = $ticket;
            }
        }
        if ($due) {
            $this->deliver(self::TODAY_CHANNEL, self::TODAY, $day, $due, $now, $dryRun, $result);
        }
    }

    private function deliver(string $channel, string $level, string $day, array $tickets, Carbon $now, bool $dryRun, array &$result): void
    {
        $what = ($level === self::HOLD ? 'on hold, travel soon' : 'travelling today') . ' → ' . $channel;
        $pnrs = collect($tickets)->pluck('pnr')->implode(', ');

        if ($dryRun) {
            $result['sent'][] = "[dry run] $what: $pnrs";
            return;
        }

        try {
            $this->send($channel, $level, $tickets, $now);
            $this->mark($tickets, $level, $day, $channel, 'sent', null);
            $result['sent'][] = "$what: $pnrs";
        } catch (NotConfiguredException $e) {
            // Not set up yet: nothing is recorded, so the reminder still goes out once it is configured.
            $result['skipped'][] = "$what: " . $e->getMessage();
        } catch (Throwable $e) {
            $this->mark($tickets, $level, $day, $channel, 'failed', $e->getMessage());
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
            Mail::to($emails)->send(new PnrTravelReminder($tickets, $now));
            return;
        }

        if ($channel === self::TODAY_CHANNEL) {
            $group = AppSetting::get('pnr.whatsapp_today_group_id');
            $text = TravelReminderMessage::today($tickets, $now);
            $missing = '"Travelling today" WhatsApp group not chosen in PNR alert settings';
        } else {
            $group = AppSetting::get('pnr.whatsapp_group_id');
            $text = TravelReminderMessage::onHold($tickets, $now);
            $missing = 'WhatsApp group not connected in PNR alert settings';
        }

        $whatsapp = GreenApiService::fromSettings();
        if (!$whatsapp->isConfigured() || !$group) {
            throw new NotConfiguredException($missing);
        }
        $whatsapp->sendMessage($group, $text);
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

    private function mark(array $tickets, string $level, string $day, string $channel, string $status, ?string $error): void
    {
        foreach ($tickets as $ticket) {
            $log = $this->log($ticket, $level, $day, $channel);
            $log->attempts = $log->attempts + 1;
            $log->status = $status;
            $log->error = $error ? mb_substr($error, 0, 1000) : null;
            $log->sent_at = $status === 'sent' ? Carbon::now() : $log->sent_at;
            $log->save();
        }
    }
}
