<?php

namespace Tests\Feature\Pnr;

use App\Mail\PnrPassedReminder;
use App\Mail\PnrTravelReminder;
use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use App\Models\PnrAlertLog;
use App\Services\Pnr\TravelReminderSender;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * 🔔 Reminders about Reserved PNRs whose time limit has passed and that are still not ticketed: from the day after
 * the TTL passed, every week, and every day in the last week before travel, until the PNR is ticketed, gets a new
 * time limit (rebooked with a new PNR) or is closed. Nothing reaches a real WhatsApp group or mailbox: WhatsApp
 * (Green-API) and mail are faked. Runs against the local database inside a transaction.
 */
class TtlPassedReminderTest extends TestCase
{
    use DatabaseTransactions;

    private const ALERTS_GROUP = '120363000000000001@g.us';

    /** @var string[][] [chatId, message] of every WhatsApp message "sent" */
    private $whatsapp = [];
    private $whatsappDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(function ($request) {
            if ($this->whatsappDown) {
                return Http::response('server down', 500);
            }
            $this->whatsapp[] = [$request->data()['chatId'] ?? '', $request->data()['message'] ?? ''];

            return Http::response(['idMessage' => 'MSG' . count($this->whatsapp)]);
        });

        // only the bookings created by the test should be considered
        DailySaleTicket::query()->update(['status' => 'issue', 'travel_date' => null]);

        AppSetting::flushCache();
        foreach ([
            'pnr.alert_channels' => 'both', 'pnr.alert_emails' => 'team@example.com',
            'pnr.whatsapp_instance' => '710700000000', 'pnr.whatsapp_group_id' => self::ALERTS_GROUP,
            'pnr.daily_time' => '08:00', 'pnr.travel_hold_days' => 30, 'pnr.travel_hold_every' => 7, 'pnr.travel_today' => '0',
            'pnr.passed_reminders' => '1', 'pnr.passed_every' => 7, 'pnr.passed_daily_days' => 7,
        ] as $key => $value) {
            AppSetting::set($key, $value);
        }
        AppSetting::setSecret('pnr.whatsapp_token', 'secret-token');
    }

    private function madrid(string $madridTime): Carbon
    {
        return Carbon::parse($madridTime, 'Europe/Madrid')->timezone('UTC');
    }

    /** A booking; by default Reserved with its time limit on Sat 5 Dec 2026 at 17:00 (Madrid). */
    private function booking(string $pnr, ?string $travelDate, string $ttl = '2026-12-05 17:00', string $status = 'booked'): DailySaleTicket
    {
        return DailySaleTicket::create([
            'date' => '2026-11-20', 'pnr' => $pnr, 'system' => 'Amadeus', 'pax_name' => 'PAX/' . $pnr,
            'time_limit' => $this->madrid($ttl), 'status' => $status, 'travel_date' => $travelDate,
            'sale_price' => 500, 'payment' => 0, 'pendings' => 500, 'issued_price' => 450, 'type' => 'pending',
        ]);
    }

    private function run_(string $madridTime, bool $dryRun = false): array
    {
        AppSetting::flushCache();

        return (new TravelReminderSender())->run($dryRun, $this->madrid($madridTime));
    }

    /** The WhatsApp messages sent so far that contain a text. */
    private function messagesWith(string $text): array
    {
        return array_values(array_filter(array_column($this->whatsapp, 1), function ($message) use ($text) {
            return strpos($message, $text) !== false;
        }));
    }

    /** The "TTL passed" reminders sent so far (WhatsApp). */
    private function passedMessages(): array
    {
        return $this->messagesWith('TTL passed, not ticketed yet');
    }

    /** How many "TTL passed" reminders (WhatsApp) listed this PNR. */
    private function remindedTimes(string $pnr): int
    {
        return count(array_filter($this->passedMessages(), function ($message) use ($pnr) {
            return strpos($message, '*' . $pnr . '*') !== false;
        }));
    }

    public function test_a_pnr_past_its_time_limit_gets_a_friendly_reminder_from_the_next_morning(): void
    {
        $this->booking('PASSED', '2027-01-20');                                  // travels in a month and a half
        $this->booking('MIDNIT', '2027-01-20', '2026-12-06 00:30');              // passed just after midnight (Madrid)
        $this->booking('NOTYET', '2027-01-20', '2026-12-10 17:00');              // time limit still ahead
        $this->booking('TKTED1', '2027-01-20', '2026-12-05 17:00', 'issue');     // ticketed
        $this->booking('CANCL1', '2027-01-20', '2026-12-05 17:00', 'cancel');    // cancelled
        $this->booking('GONE01', '2026-12-03', '2026-12-01 17:00');              // travel date gone

        // the day it passed: the "⛔ TTL passed" alert has just gone out, so no reminder yet
        $this->run_('2026-12-05 20:00');
        $this->run_('2026-12-06 07:59'); // nothing before the daily time
        $this->assertSame([], $this->passedMessages());

        $dry = $this->run_('2026-12-06 08:00', true);
        $this->assertSame(['[dry run] TTL passed, not ticketed → whatsapp: PASSED', '[dry run] TTL passed, not ticketed → email: PASSED'], $dry['sent']);
        $this->assertSame(0, PnrAlertLog::where('level', TravelReminderSender::PASSED)->count());

        $result = $this->run_('2026-12-06 08:00');
        $this->assertEmpty($result['failed']);
        $this->assertStringContainsString('1 with the TTL passed (not ticketed)', $result['note']);
        $messages = $this->passedMessages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Friendly reminder', $messages[0]);
        $this->assertStringContainsString('*PASSED*', $messages[0]);
        $this->assertStringContainsString('Travel later – reminder every week', $messages[0]);
        $this->assertStringContainsString('TTL Sat 05 Dec', $messages[0]);
        $this->assertStringContainsString('(passed 15h', $messages[0]);
        foreach (['MIDNIT', 'NOTYET', 'TKTED1', 'CANCL1', 'GONE01'] as $pnr) {
            $this->assertStringNotContainsString($pnr, $messages[0]);
        }
        Mail::assertSent(PnrPassedReminder::class, 1);
        Mail::assertSent(PnrPassedReminder::class, function (PnrPassedReminder $mail) {
            return array_column($mail->rows, 'pnr') === ['PASSED'] && $mail->hasTo('team@example.com');
        });

        // once a day: the check runs every minute
        $this->run_('2026-12-06 08:01');
        $this->run_('2026-12-06 18:00');
        $this->assertCount(1, $this->passedMessages());
        Mail::assertSent(PnrPassedReminder::class, 1);

        // the one that passed after midnight starts the next morning
        $this->run_('2026-12-07 08:00');
        $this->assertSame(1, $this->remindedTimes('MIDNIT'));
        $this->assertSame(1, $this->remindedTimes('PASSED'));
    }

    public function test_reminded_every_week_then_every_day_in_the_last_week_before_travel(): void
    {
        $this->booking('WEEKLY', '2026-12-31'); // TTL Sat 5 Dec 17:00

        $sentOn = [];
        foreach (CarbonPeriod::create('2026-12-05', '2027-01-02') as $date) {
            $before = $this->remindedTimes('WEEKLY');
            $this->run_($date->toDateString() . ' 09:00');
            if ($this->remindedTimes('WEEKLY') > $before) {
                $sentOn[] = $date->format('d M');
            }
        }

        // from the day after the TTL passed: every week; from 7 days before travel: every day; after travel: never
        $this->assertSame(
            ['06 Dec', '13 Dec', '20 Dec', '24 Dec', '25 Dec', '26 Dec', '27 Dec', '28 Dec', '29 Dec', '30 Dec', '31 Dec'],
            $sentOn
        );
        $this->assertStringContainsString('Travel within 7 days – reminder every day', $this->passedMessages()[3]);
        $this->assertStringContainsString('(in 7 days)', $this->passedMessages()[3]);
        $this->assertStringContainsString('(today)', $this->passedMessages()[10]);

        // the 🧳 on-hold reminder had it only while its time limit was still ahead (5 Dec, 09:00)
        $this->assertCount(1, $this->messagesWith('still on hold'));
    }

    public function test_the_reminders_stop_once_the_pnr_is_ticketed_rebooked_or_closed(): void
    {
        $ticketed = $this->booking('TKTLTR', '2027-01-20');
        $rebooked = $this->booking('OLDPNR', '2027-01-20');
        $expired = $this->booking('EXPIRD', '2027-01-20');
        $this->booking('STILL1', '2027-01-20');

        $this->run_('2026-12-06 09:00');
        $this->assertCount(1, $this->passedMessages());
        foreach (['TKTLTR', 'OLDPNR', 'EXPIRD', 'STILL1'] as $pnr) {
            $this->assertSame(1, $this->remindedTimes($pnr));
        }

        $ticketed->update(['status' => 'issue']);
        $expired->update(['status' => 'expired']);
        // rebooked: the booking is updated with the new PNR and its new time limit
        $rebooked->update(['pnr' => 'NEWPNR', 'time_limit' => $this->madrid('2026-12-15 17:00')]);

        $this->run_('2026-12-13 09:00'); // a week later: only the one that is still waiting
        $this->assertCount(2, $this->passedMessages());
        $this->assertSame(2, $this->remindedTimes('STILL1'));
        foreach (['TKTLTR', 'EXPIRD', 'NEWPNR'] as $pnr) {
            $this->assertStringNotContainsString($pnr, $this->passedMessages()[1]);
        }

        // the new time limit passes too: reminded again the next morning, not a week after the old reminder
        $this->run_('2026-12-16 09:00');
        $this->assertSame(1, $this->remindedTimes('NEWPNR'));
        $this->assertSame(2, $this->remindedTimes('STILL1'));
    }

    public function test_a_new_time_limit_that_passes_the_same_day_starts_the_reminders_again(): void
    {
        $ticket = $this->booking('EXTEND', '2027-01-20');

        $this->run_('2026-12-06 09:00');
        $this->assertSame(1, $this->remindedTimes('EXTEND'));

        // the airline gave a few more hours, and they passed too (the "⛔ TTL passed" alert went out for it)
        $ticket->update(['time_limit' => $this->madrid('2026-12-06 12:00')]);
        $this->run_('2026-12-07 09:00');
        $this->assertSame(2, $this->remindedTimes('EXTEND'));

        // then weekly again from there
        $this->run_('2026-12-08 09:00');
        $this->run_('2026-12-13 09:00');
        $this->assertSame(2, $this->remindedTimes('EXTEND'));
        $this->run_('2026-12-14 09:00');
        $this->assertSame(3, $this->remindedTimes('EXTEND'));
    }

    public function test_pnrs_without_a_travel_date_are_reminded_every_week(): void
    {
        $this->booking('NODATE', null);

        $this->run_('2026-12-06 09:00');
        $this->run_('2026-12-12 09:00');
        $this->run_('2026-12-13 09:00');

        $this->assertSame(2, $this->remindedTimes('NODATE'));
        $this->assertStringContainsString('No travel date – reminder every week', $this->passedMessages()[0]);
    }

    public function test_one_message_lists_travel_soon_first_then_later_then_no_travel_date(): void
    {
        $this->booking('LATER1', '2027-01-20');
        $this->booking('SOON01', '2026-12-10', '2026-12-04 12:00'); // travels in 4 days
        $this->booking('NODAT1', null);

        $this->run_('2026-12-06 09:00');

        $messages = $this->passedMessages();
        $this->assertCount(1, $messages);
        $this->assertMatchesRegularExpression(
            '/Travel within 7 days – reminder every day\*\n• \*SOON01\*.*Travel later – reminder every week\*\n• \*LATER1\*.*No travel date – reminder every week[^\n]*\n• \*NODAT1\*/su',
            $messages[0]
        );
        $this->assertStringContainsString('✈️ Travels Thu 10 Dec', $messages[0]);
        $this->assertStringContainsString('(in 4 days)', $messages[0]);

        $mail = Mail::sent(PnrPassedReminder::class)->first();
        $this->assertSame(['SOON01', 'LATER1', 'NODAT1'], array_column($mail->rows, 'pnr'));
        $this->assertCount(3, $mail->groups);
        $html = view('emails.pnr_passed_reminder', $mail->buildViewData())->render();
        $this->assertStringContainsString('TTL passed, not ticketed yet', $html);
        $this->assertStringContainsString('No travel date – reminder every week', $html);
        $this->assertStringContainsString('not set', $html);
        $this->assertStringContainsString('NODAT1', $html);
    }

    public function test_the_on_hold_reminder_leaves_a_passed_pnr_to_these_reminders_unless_they_are_switched_off(): void
    {
        $this->booking('HOLDPS', '2026-12-20'); // TTL passed on 5 Dec, travels within 30 days

        $this->run_('2026-12-06 09:00');
        $this->assertSame(1, $this->remindedTimes('HOLDPS'));
        $this->assertSame([], $this->messagesWith('still on hold'));
        Mail::assertNotSent(PnrTravelReminder::class);

        // switched off: no 🔔 reminders, and the 🧳 on-hold reminder covers it again, as before
        AppSetting::set('pnr.passed_reminders', '0');
        $result = $this->run_('2026-12-07 09:00');
        $this->assertSame(0, $result['passed']);
        $this->assertSame(1, $this->remindedTimes('HOLDPS'));
        $this->assertCount(1, $this->messagesWith('still on hold'));
        $this->assertStringContainsString('*HOLDPS*', $this->messagesWith('still on hold')[0]);
    }

    public function test_a_failed_whatsapp_reminder_is_retried_and_email_still_goes(): void
    {
        $ticket = $this->booking('RETRY1', '2027-01-20');

        $this->whatsappDown = true;
        $result = $this->run_('2026-12-06 09:00');
        $this->assertNotEmpty($result['failed']);
        Mail::assertSent(PnrPassedReminder::class, 1);
        $log = PnrAlertLog::where('daily_sale_ticket_id', $ticket->id)->where('level', TravelReminderSender::PASSED)
            ->where('channel', 'whatsapp')->first();
        $this->assertSame('failed', $log->status);

        $this->whatsappDown = false;
        $this->run_('2026-12-06 09:01');
        $this->assertSame(1, $this->remindedTimes('RETRY1'));
        $this->assertSame('sent', $log->fresh()->status);
        Mail::assertSent(PnrPassedReminder::class, 1);
    }
}
