<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per PNR + alert level + day/time + channel, so nothing is sent twice:
 *  - time-limit alerts (App\Services\Pnr\PnrAlertSender): level due / urgent / last_call / passed, ttl_at = the time limit (UTC);
 *  - travel-date reminders (App\Services\Pnr\TravelReminderSender): level travel_hold / travel_today,
 *    ttl_at = the day of the reminder (Madrid date, 00:00).
 * channel: email, whatsapp (alerts group) or whatsapp_today ("travelling today" group).
 */
class PnrAlertLog extends Model
{
    protected $table = 'pnr_alert_logs';

    protected $fillable = ['daily_sale_ticket_id', 'level', 'ttl_at', 'channel', 'status', 'attempts', 'error', 'sent_at'];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function ticket()
    {
        return $this->belongsTo(DailySaleTicket::class, 'daily_sale_ticket_id');
    }
}
