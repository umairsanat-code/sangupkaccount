<?php

namespace App\Mail;

use App\Services\Pnr\PnrTracker;
use App\Services\Pnr\TravelReminderMessage;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;

/** Daily email: on-hold (not ticketed) PNRs whose travel date is coming up. */
class PnrTravelReminder extends Mailable
{
    use Queueable;

    /** @var array<int, array> alert rows */
    public $rows = [];
    /** @var string */
    public $sentAt;

    public function __construct(array $tickets, Carbon $now)
    {
        $this->rows = array_map(function ($ticket) use ($now) {
            return PnrTracker::alertRow($ticket, $now);
        }, $tickets);
        $this->sentAt = $now->copy()->timezone(PnrTracker::TIMEZONE)->format('D d M Y');
        $this->subject(TravelReminderMessage::onHoldSubject($tickets));
    }

    public function build()
    {
        return $this->view('emails.pnr_travel_reminder');
    }
}
