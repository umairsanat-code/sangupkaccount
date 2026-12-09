<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per PNR + alert level + day/time + channel, so nothing is sent twice:
 *  - time-limit alerts (App\Services\Pnr\PnrAlertSender): level due / urgent / last_call / passed, ttl_at = the time limit (UTC);
 *  - daily reminders (App\Services\Pnr\TravelReminderSender): level ttl_passed / travel_hold / travel_today,
 *    ttl_at = the day of the reminder (Madrid date, 00:00).
 * channel: email, whatsapp (alerts group) or whatsapp_today ("travelling today" group).
 * updated_at = the time of the last attempt (used to space out the retries).
 */
class PnrAlertLog extends Model
{
    /**
     * A failed send is retried 1, 2, 4 and 8 minutes later, then every 15 minutes, up to this many attempts
     * (about 7 hours) — for as long as the PNR stays at that level. WhatsApp or the phone being offline for a
     * while must not lose an alert.
     */
    public const MAX_ATTEMPTS = 30;
    public const MAX_RETRY_GAP_MINUTES = 15;

    protected $table = 'pnr_alert_logs';

    protected $fillable = ['daily_sale_ticket_id', 'level', 'ttl_at', 'channel', 'status', 'attempts', 'error', 'sent_at'];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function ticket()
    {
        return $this->belongsTo(DailySaleTicket::class, 'daily_sale_ticket_id');
    }

    /** Should this alert be (re)sent now? No once it is sent; a failed one waits a little longer after each attempt. */
    public function shouldSend(Carbon $now): bool
    {
        if ($this->status === 'sent' || $this->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }
        if ($this->status !== 'failed' || !$this->updated_at) {
            return true;
        }

        $gap = min(self::MAX_RETRY_GAP_MINUTES, 2 ** max(0, (int) $this->attempts - 1));

        // a few seconds of slack: a check that starts a little early must not skip a retry for a whole minute
        return $this->updated_at->copy()->addMinutes($gap)->subSeconds(30)->lte($now);
    }

    /** Record one attempt (at the time of the check that made it). */
    public function recordAttempt(string $status, ?string $error, Carbon $now): void
    {
        $at = $now->copy()->timezone(config('app.timezone')); // stored like every other timestamp (UTC)

        $this->attempts = (int) $this->attempts + 1;
        $this->status = $status;
        $this->error = $error ? mb_substr($error, 0, 1000) : null;
        if ($status === 'sent') {
            $this->sent_at = $at;
        }
        $this->updated_at = $at;
        $this->save();
    }
}
