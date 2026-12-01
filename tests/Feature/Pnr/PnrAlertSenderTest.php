<?php

namespace Tests\Feature\Pnr;

use App\Mail\PnrTtlAlert;
use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use App\Models\PnrAlertLog;
use App\Services\Pnr\PnrAlertSender;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Runs against the local database inside a transaction that is rolled back after each test.
 */
class PnrAlertSenderTest extends TestCase
{
    use DatabaseTransactions;

    private $now;
    private $whatsappDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(function () {
            return $this->whatsappDown ? Http::response('server down', 500) : Http::response(['idMessage' => 'MSG1']);
        });

        // only the PNRs created by the test should be considered
        DailySaleTicket::query()->update(['status' => 'issue']);

        AppSetting::flushCache();
        AppSetting::set('pnr.alert_channels', 'both');
        AppSetting::set('pnr.alert_emails', 'team@example.com');
        AppSetting::set('pnr.whatsapp_instance', '710700000000');
        AppSetting::setSecret('pnr.whatsapp_token', 'secret-token');
        AppSetting::set('pnr.whatsapp_group_id', '120363000000000001@g.us');
        foreach (['hours_last_call' => 1, 'hours_urgent' => 6, 'hours_due' => 24, 'hours_upcoming' => 48] as $key => $value) {
            AppSetting::set('pnr.' . $key, $value);
        }

        $this->now = Carbon::now();
    }

    private function pnr(string $pnr, int $minutesLeft, string $status = 'booked'): DailySaleTicket
    {
        return DailySaleTicket::create([
            'date' => $this->now->toDateString(), 'pnr' => $pnr, 'system' => 'Amadeus', 'pax_name' => 'TEST/PAX MR',
            'time_limit' => $this->now->copy()->addMinutes($minutesLeft), 'status' => $status,
            'sale_price' => 500, 'payment' => 0, 'pendings' => 500, 'issued_price' => 450, 'type' => 'pending',
        ]);
    }

    private function run_(): array
    {
        AppSetting::flushCache();

        return (new PnrAlertSender())->run(false, $this->now);
    }

    public function test_sends_one_email_and_one_whatsapp_for_all_due_pnrs(): void
    {
        $this->pnr('DUEAA1', 20 * 60);        // due soon
        $this->pnr('URGNT1', 3 * 60);         // urgent
        $this->pnr('LASTC1', 30);             // last call
        $this->pnr('LATER1', 40 * 60);        // upcoming: no alert
        $this->pnr('TKTED1', 30, 'issue');    // ticketed: never

        $result = $this->run_();

        $this->assertEmpty($result['failed']);
        Mail::assertSent(PnrTtlAlert::class, 1);
        Mail::assertSent(PnrTtlAlert::class, function (PnrTtlAlert $mail) {
            return array_keys($mail->sections) === ['last_call', 'urgent', 'due'] && $mail->hasTo('team@example.com');
        });
        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $text = $request['message'];
            return strpos($text, 'LASTC1') !== false && strpos($text, 'URGNT1') !== false && strpos($text, 'DUEAA1') !== false
                && strpos($text, 'LATER1') === false && strpos($text, 'TKTED1') === false;
        });
        $this->assertSame(6, PnrAlertLog::where('status', 'sent')->count()); // 3 PNRs × 2 channels
    }

    public function test_never_sends_the_same_alert_twice(): void
    {
        $this->pnr('URGNT2', 3 * 60);

        $this->run_();
        $second = $this->run_();

        $this->assertEmpty($second['sent']);
        Mail::assertSent(PnrTtlAlert::class, 1);
        Http::assertSentCount(1);
    }

    public function test_next_level_and_new_time_limit_alert_again(): void
    {
        $ticket = $this->pnr('MOVES1', 20 * 60);
        $this->run_();                                   // due soon

        $this->now = $this->now->copy()->addMinutes(15 * 60); // 5h left → urgent
        $this->run_();
        Mail::assertSent(PnrTtlAlert::class, 2);

        $ticket->update(['time_limit' => $this->now->copy()->addMinutes(20 * 60)]); // airline extended the TTL
        $this->run_();
        Mail::assertSent(PnrTtlAlert::class, 3);         // due soon again, for the new time limit
    }

    public function test_passed_alert_only_for_recent_time_limits(): void
    {
        $this->pnr('PASSD1', -30);           // passed 30 min ago → alert
        $this->pnr('OLDPS1', -3 * 24 * 60);  // passed 3 days ago → no flood

        $this->run_();

        Mail::assertSent(PnrTtlAlert::class, function (PnrTtlAlert $mail) {
            $pnrs = array_column($mail->sections['passed']['rows'] ?? [], 'pnr');
            return $pnrs === ['PASSD1'];
        });
    }

    public function test_failed_whatsapp_is_retried_and_email_still_goes(): void
    {
        $this->whatsappDown = true;
        $this->pnr('RETRY1', 3 * 60);

        $first = $this->run_();
        $this->assertCount(1, $first['failed']);
        Mail::assertSent(PnrTtlAlert::class, 1);

        $this->run_();
        $this->run_();
        $this->run_(); // 4th run: stops after MAX_ATTEMPTS
        $log = PnrAlertLog::where('channel', 'whatsapp')->first();
        $this->assertSame('failed', $log->status);
        $this->assertSame(PnrAlertSender::MAX_ATTEMPTS, (int) $log->attempts);
        Http::assertSentCount(PnrAlertSender::MAX_ATTEMPTS);
    }

    public function test_channel_not_set_up_is_skipped_without_using_attempts(): void
    {
        AppSetting::set('pnr.whatsapp_group_id', null);
        $this->pnr('NOGRP1', 3 * 60);

        $result = $this->run_();

        $this->assertCount(1, $result['skipped']);
        $this->assertSame(0, PnrAlertLog::where('channel', 'whatsapp')->count());
        Mail::assertSent(PnrTtlAlert::class, 1);
    }

    public function test_switched_off(): void
    {
        AppSetting::set('pnr.alert_channels', 'off');
        $this->pnr('OFFOF1', 30);

        $this->run_();

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }
}
