<?php

namespace Tests\Feature\Pnr;

use App\Mail\PnrTravelReminder;
use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use App\Models\PnrAlertLog;
use App\Services\Pnr\TravelReminderSender;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Daily travel-date reminders: on-hold PNRs from 30 days before travel (then weekly) to the team,
 * and the "travelling today" list in its own WhatsApp group. Nothing reaches a real WhatsApp group or mailbox:
 * WhatsApp (Green-API) and mail are faked. Runs against the local database inside a transaction.
 */
class TravelReminderSenderTest extends TestCase
{
    use DatabaseTransactions;

    private const ALERTS_GROUP = '120363000000000001@g.us';
    private const TODAY_GROUP = '120363000000000002@g.us';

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
            'pnr.whatsapp_today_group_id' => self::TODAY_GROUP,
            'pnr.daily_time' => '08:00', 'pnr.travel_hold_days' => 30, 'pnr.travel_hold_every' => 7, 'pnr.travel_today' => '1',
        ] as $key => $value) {
            AppSetting::set($key, $value);
        }
        AppSetting::setSecret('pnr.whatsapp_token', 'secret-token');
    }

    private function madrid(string $madridTime): Carbon
    {
        return Carbon::parse($madridTime, 'Europe/Madrid')->timezone('UTC');
    }

    private function booking(string $pnr, ?string $travelDate, string $status = 'booked', array $extra = []): DailySaleTicket
    {
        return DailySaleTicket::create($extra + [
            'date' => '2026-11-20', 'pnr' => $pnr, 'system' => 'Amadeus', 'pax_name' => 'PAX/' . $pnr,
            'time_limit' => $this->madrid('2026-12-05 17:00'), 'status' => $status, 'travel_date' => $travelDate,
            'sale_price' => 500, 'payment' => 0, 'pendings' => 500, 'issued_price' => 450, 'type' => 'pending',
        ]);
    }

    private function run_(string $madridTime): array
    {
        AppSetting::flushCache();

        return (new TravelReminderSender())->run(false, $this->madrid($madridTime));
    }

    /** WhatsApp messages sent to a group. */
    private function messagesTo(string $group): array
    {
        return array_values(array_map(function ($m) {
            return $m[1];
        }, array_filter($this->whatsapp, function ($m) use ($group) {
            return $m[0] === $group;
        })));
    }

    public function test_on_hold_pnrs_travelling_within_30_days_are_reminded_to_the_team(): void
    {
        $this->booking('HOLD30', '2026-12-31');           // exactly 30 days: yes
        $this->booking('HOLD10', '2026-12-11');           // 10 days: yes
        $this->booking('HOLD31', '2027-01-01');           // 31 days: not yet
        $this->booking('NOTRAV', null);                   // no travel date: never
        $this->booking('TKTED1', '2026-12-11', 'issue');  // ticketed: never
        $this->booking('CANCL1', '2026-12-11', 'cancel'); // cancelled: never

        $result = $this->run_('2026-12-01 09:00');

        $this->assertEmpty($result['failed']);
        Mail::assertSent(PnrTravelReminder::class, 1);
        Mail::assertSent(PnrTravelReminder::class, function (PnrTravelReminder $mail) {
            return array_column($mail->rows, 'pnr') === ['HOLD10', 'HOLD30'] && $mail->hasTo('team@example.com');
        });
        $messages = $this->messagesTo(self::ALERTS_GROUP);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('still on hold', $messages[0]);
        $this->assertStringContainsString('*HOLD10*', $messages[0]);
        $this->assertStringContainsString('in 30 days', $messages[0]);
        foreach (['HOLD31', 'NOTRAV', 'TKTED1', 'CANCL1'] as $pnr) {
            $this->assertStringNotContainsString($pnr, $messages[0]);
        }

        // the job runs every 5 minutes: nothing more that day
        $this->run_('2026-12-01 09:05');
        $this->run_('2026-12-01 18:00');
        Mail::assertSent(PnrTravelReminder::class, 1);
        $this->assertCount(1, $this->messagesTo(self::ALERTS_GROUP));
    }

    public function test_on_hold_reminder_repeats_weekly_until_ticketed(): void
    {
        // time limit still ahead all along (once it passes, the "TTL passed" reminders take over: TtlPassedReminderTest)
        $ticket = $this->booking('WEEKLY', '2026-12-28', 'booked', ['time_limit' => $this->madrid('2026-12-20 17:00')]);
        $sentOn = function () {
            return count(array_filter($this->messagesTo(self::ALERTS_GROUP), function ($m) {
                return strpos($m, 'WEEKLY') !== false;
            }));
        };

        $this->run_('2026-12-01 09:00');
        $this->assertSame(1, $sentOn());
        $this->run_('2026-12-07 09:00'); // 6 days later
        $this->assertSame(1, $sentOn());
        $this->run_('2026-12-08 09:00'); // a week later
        $this->assertSame(2, $sentOn());

        $ticket->update(['status' => 'issue']);
        $this->run_('2026-12-15 09:00');
        $this->assertSame(2, $sentOn());
    }

    public function test_nothing_goes_out_before_the_daily_time(): void
    {
        $this->booking('EARLY1', '2026-12-10');
        $this->booking('TODAY1', '2026-12-01', 'issue');

        $result = $this->run_('2026-12-01 07:59');
        $this->assertSame([], $this->whatsapp);
        Mail::assertNothingSent();
        $this->assertStringContainsString('08:00', $result['note']);

        $this->run_('2026-12-01 08:00');
        $this->assertCount(1, $this->messagesTo(self::ALERTS_GROUP));
        $this->assertCount(1, $this->messagesTo(self::TODAY_GROUP));
    }

    public function test_passengers_travelling_today_go_to_their_own_group(): void
    {
        $this->booking('TODAY1', '2026-12-01', 'issue', [
            'ticket_number' => '157-2412345678', 'customer_phone' => '+34 600 111 222', 'pax_count' => 2, 'pendings' => 0,
        ]);
        $this->booking('TODAY2', '2026-12-01', 'booked');   // on hold and travelling today: flagged
        $this->booking('TODAY3', '2026-12-01', 'cancel');   // cancelled: not listed
        $this->booking('TMRW01', '2026-12-02', 'issue');    // tomorrow: not listed

        $this->run_('2026-12-01 08:00');

        $today = $this->messagesTo(self::TODAY_GROUP);
        $this->assertCount(1, $today);
        $this->assertStringContainsString('Travelling with us today', $today[0]);
        $this->assertStringContainsString('3 passengers', $today[0]);
        $this->assertStringContainsString('*TODAY1*', $today[0]);
        $this->assertStringContainsString('157-2412345678', $today[0]);
        $this->assertStringContainsString('+34 600 111 222', $today[0]);
        $this->assertMatchesRegularExpression('/\*TODAY2\*[^•]*NOT TICKETED/u', $today[0]); // flagged in its own entry
        $this->assertStringNotContainsString('TODAY3', $today[0]);
        $this->assertStringNotContainsString('TMRW01', $today[0]);
        // the ticketed passenger is not posted in the alerts group
        foreach ($this->messagesTo(self::ALERTS_GROUP) as $message) {
            $this->assertStringNotContainsString('TODAY1', $message);
        }

        // once per booking; one added later that day is posted on its own
        $this->run_('2026-12-01 08:05');
        $this->assertCount(1, $this->messagesTo(self::TODAY_GROUP));
        $this->booking('TODAY4', '2026-12-01', 'issue');
        $this->run_('2026-12-01 14:00');
        $today = $this->messagesTo(self::TODAY_GROUP);
        $this->assertCount(2, $today);
        $this->assertStringContainsString('TODAY4', $today[1]);
        $this->assertStringNotContainsString('TODAY1', $today[1]);
    }

    public function test_travelling_today_needs_its_group_and_can_be_switched_off(): void
    {
        $this->booking('TODAY1', '2026-12-01', 'issue');

        AppSetting::set('pnr.travel_today', '0');
        $this->run_('2026-12-01 09:00');
        $this->assertSame([], $this->messagesTo(self::TODAY_GROUP));

        // switched on, but no group chosen: skipped and nothing recorded, so it goes out once the group is set
        AppSetting::set('pnr.travel_today', '1');
        AppSetting::set('pnr.whatsapp_today_group_id', '');
        $result = $this->run_('2026-12-01 09:05');
        $this->assertNotEmpty($result['skipped']);
        $this->assertSame(0, PnrAlertLog::where('level', TravelReminderSender::TODAY)->count());

        AppSetting::set('pnr.whatsapp_today_group_id', self::TODAY_GROUP);
        $this->run_('2026-12-01 09:10');
        $this->assertCount(1, $this->messagesTo(self::TODAY_GROUP));
    }

    public function test_a_failed_whatsapp_message_is_retried(): void
    {
        $ticket = $this->booking('TODAY1', '2026-12-01', 'issue');

        $this->whatsappDown = true;
        $result = $this->run_('2026-12-01 09:00');
        $this->assertNotEmpty($result['failed']);
        $log = PnrAlertLog::where('daily_sale_ticket_id', $ticket->id)->where('level', TravelReminderSender::TODAY)->first();
        $this->assertSame('failed', $log->status);

        $this->whatsappDown = false;
        $this->run_('2026-12-01 09:05');
        $this->assertCount(1, $this->messagesTo(self::TODAY_GROUP));
        $this->assertSame('sent', $log->fresh()->status);
    }
}
