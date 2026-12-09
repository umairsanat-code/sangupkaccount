<?php

namespace App\Services\Pnr;

use App\Mail\PnrTtlAlert;
use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use App\Models\PnrAlertLog;
use App\Services\GreenApiService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends the TTL alerts (run every minute by App\Services\Pnr\AlertRunner: server cron, backup check or Run now).
 *
 * A Reserved PNR alerts once when it reaches each level (Due soon, Urgent, Last call) and once when its
 * TTL passes. Every send is recorded in pnr_alert_logs per PNR + level + TTL + channel, so:
 *  - an alert is never sent twice, even if the job runs late or twice;
 *  - changing the TTL starts the alerts again for the new time;
 *  - a failed send is retried on the next checks, further apart each time, for as long as the PNR stays at
 *    that level (PnrAlertLog::shouldSend, up to MAX_ATTEMPTS).
 * All PNRs alerted in one run go out as ONE WhatsApp message and ONE email (WhatsApp first: it is what the team watches).
 */
class PnrAlertSender
{
    public const MAX_ATTEMPTS = PnrAlertLog::MAX_ATTEMPTS;
    /** "TTL passed" is only announced if it passed in the last 24 h (no flood of old bookings). */
    public const PASSED_WINDOW_HOURS = 24;

    public static function channels(): array
    {
        $mode = AppSetting::get('pnr.alert_channels', 'both');

        return [
            'both'     => ['whatsapp', 'email'],
            'email'    => ['email'],
            'whatsapp' => ['whatsapp'],
        ][$mode] ?? [];
    }

    public static function emails(): array
    {
        $list = preg_split('/[\s,;]+/', (string) AppSetting::get('pnr.alert_emails', ''), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter($list, function ($email) {
            return filter_var($email, FILTER_VALIDATE_EMAIL);
        })));
    }

    /**
     * @return array{checked:int, alerts:array, sent:array, skipped:array, failed:array}
     */
    public function run(bool $dryRun = false, ?Carbon $now = null): array
    {
        $now = $now ? $now->copy() : Carbon::now();
        $result = ['checked' => 0, 'alerts' => [], 'sent' => [], 'skipped' => [], 'failed' => []];

        $channels = self::channels();
        if (!$channels) {
            $result['skipped'][] = 'Alerts are switched off in PNR alert settings.';
            return $result;
        }

        $thresholds = PnrTracker::thresholds();
        $alertHours = max($thresholds[PnrTracker::DUE], $thresholds[PnrTracker::URGENT], $thresholds[PnrTracker::LAST_CALL]);

        $tickets = DailySaleTicket::open()
            ->with(['airline', 'user'])
            ->where('time_limit', '<=', $now->copy()->addMinutes((int) round($alertHours * 60)))
            ->where('time_limit', '>=', $now->copy()->subHours(self::PASSED_WINDOW_HOURS))
            ->orderBy('time_limit')
            ->get();
        $result['checked'] = $tickets->count();

        // What each channel still has to send: [channel => [level => [ticket, …]]]
        $pending = [];
        foreach ($tickets as $ticket) {
            $level = PnrTracker::level($ticket, $now, $thresholds);
            if (!in_array($level, PnrTracker::ALERT_LEVELS, true)) {
                continue;
            }
            $result['alerts'][] = $ticket->pnr . ' → ' . PnrTracker::LEVELS[$level]['label'];

            foreach ($channels as $channel) {
                if (!$this->log($ticket, $level, $channel)->shouldSend($now)) {
                    continue;
                }
                $pending[$channel][$level][] = $ticket;
            }
        }

        foreach ($pending as $channel => $byLevel) {
            $byLevel = $this->sortLevels($byLevel);
            $pnrs = collect($byLevel)->flatten()->pluck('pnr')->implode(', ');

            if ($dryRun) {
                $result['sent'][] = "[dry run] $channel: $pnrs";
                continue;
            }

            try {
                $this->send($channel, $byLevel, $now);
                $this->mark($byLevel, $channel, 'sent', null, $now);
                $result['sent'][] = "$channel: $pnrs";
            } catch (NotConfiguredException $e) {
                // Not set up yet: nothing is recorded, so the alert still goes out once it is configured.
                $result['skipped'][] = "$channel: " . $e->getMessage();
            } catch (Throwable $e) {
                $this->mark($byLevel, $channel, 'failed', $e->getMessage(), $now);
                $result['failed'][] = "$channel: " . $e->getMessage();
            }
        }

        return $result;
    }

    /** Send one combined alert for the given PNRs. Throws on failure. */
    public function send(string $channel, array $byLevel, Carbon $now): void
    {
        if ($channel === 'email') {
            $emails = self::emails();
            if (!$emails) {
                throw new NotConfiguredException('no team emails in PNR alert settings');
            }
            Mail::to($emails)->send(new PnrTtlAlert($byLevel, $now));
            return;
        }

        $whatsapp = GreenApiService::fromSettings();
        $group = AppSetting::get('pnr.whatsapp_group_id');
        if (!$whatsapp->isConfigured() || !$group) {
            throw new NotConfiguredException('WhatsApp group not connected in PNR alert settings');
        }
        $whatsapp->sendMessage($group, PnrAlertMessage::whatsapp($byLevel, $now));
    }

    private function log(DailySaleTicket $ticket, string $level, string $channel): PnrAlertLog
    {
        return PnrAlertLog::firstOrNew([
            'daily_sale_ticket_id' => $ticket->id,
            'level'                => $level,
            'ttl_at'               => $ticket->time_limit->copy()->timezone('UTC')->format('Y-m-d H:i:s'),
            'channel'              => $channel,
        ], ['status' => 'pending', 'attempts' => 0]);
    }

    private function mark(array $byLevel, string $channel, string $status, ?string $error, Carbon $now): void
    {
        foreach ($byLevel as $level => $tickets) {
            foreach ($tickets as $ticket) {
                $this->log($ticket, $level, $channel)->recordAttempt($status, $error, $now);
            }
        }
    }

    private function sortLevels(array $byLevel): array
    {
        $sorted = [];
        foreach (PnrTracker::ALERT_LEVELS as $level) {
            if (!empty($byLevel[$level])) {
                $sorted[$level] = $byLevel[$level];
            }
        }

        return $sorted;
    }
}
