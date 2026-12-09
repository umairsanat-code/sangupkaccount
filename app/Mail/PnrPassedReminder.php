<?php

namespace App\Mail;

use App\Services\Pnr\PnrTracker;
use App\Services\Pnr\TravelReminderMessage;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;

/** Daily email: Reserved PNRs whose time limit has passed and that are still not ticketed (TravelReminderSender). */
class PnrPassedReminder extends Mailable
{
    use Queueable;

    /** @var array<int, array{title:string, rows:array}> the PNRs in groups (travel soon, later, no travel date) */
    public $groups = [];
    /** @var array<int, array> every alert row, in order */
    public $rows = [];
    /** @var string */
    public $sentAt;

    public function __construct(array $tickets, Carbon $now)
    {
        foreach (TravelReminderMessage::ttlPassedGroups($tickets, $now) as $group) {
            $rows = array_map(function ($ticket) use ($now) {
                return PnrTracker::alertRow($ticket, $now);
            }, $group['tickets']);
            $this->groups[] = ['title' => $group['title'], 'rows' => $rows];
            $this->rows = array_merge($this->rows, $rows);
        }
        $this->sentAt = $now->copy()->timezone(PnrTracker::TIMEZONE)->format('D d M Y');
        $this->subject(TravelReminderMessage::ttlPassedSubject($tickets));
    }

    public function build()
    {
        return $this->view('emails.pnr_passed_reminder');
    }
}
