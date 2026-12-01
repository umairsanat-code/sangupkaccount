<?php

namespace App\Mail;

use App\Services\Pnr\PnrAlertMessage;
use App\Services\Pnr\PnrTracker;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;

/** TTL alert email: every PNR that reached a new alert level, grouped by level. */
class PnrTtlAlert extends Mailable
{
    use Queueable;

    /** @var array<string, array<int, array>> level => alert rows */
    public $sections = [];
    /** @var string */
    public $sentAt;

    public function __construct(array $byLevel, Carbon $now)
    {
        foreach ($byLevel as $level => $tickets) {
            $this->sections[$level] = [
                'heading' => PnrAlertMessage::heading($level),
                'css'     => PnrTracker::LEVELS[$level]['css'] ?? $level,
                'rows'    => array_map(function ($ticket) use ($now) {
                    return PnrTracker::alertRow($ticket, $now);
                }, $tickets),
            ];
        }
        $this->sentAt = $now->copy()->timezone(PnrTracker::TIMEZONE)->format('D d M Y, H:i');
        $this->subject(PnrAlertMessage::subject($byLevel));
    }

    public function build()
    {
        return $this->view('emails.pnr_ttl_alert');
    }
}
