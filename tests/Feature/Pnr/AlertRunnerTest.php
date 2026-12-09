<?php

namespace Tests\Feature\Pnr;

use App\Http\Middleware\RunPnrAlertsWhenDue;
use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use App\Models\User;
use App\Services\Pnr\AlertRunner;
use App\Services\Pnr\PnrAlertSender;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Concerns\DefaultRolePermissions;
use Tests\TestCase;

/**
 * Who runs the alert check and whether it runs: the server cron (every minute, in-process), the app's backup check
 * after a page when the cron is late, and the "Run the alert check now" button; one check at a time; the
 * "is the cron running?" status on Alert settings and the PNR Tracker.
 * WhatsApp (Http) and email are faked. Runs against the local database inside a transaction rolled back after each test.
 */
class AlertRunnerTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    private $admin;
    private $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(['*' => Http::response(['idMessage' => 'MSG1'])]);
        $this->useDefaultRolePermissions();

        // only the PNRs created by the test should be considered
        DailySaleTicket::query()->update(['status' => 'issue']);

        AppSetting::flushCache();
        AppSetting::set('pnr.alert_channels', 'both');
        AppSetting::set('pnr.alert_emails', 'team@example.com');
        AppSetting::set('pnr.whatsapp_instance', '710700000000');
        AppSetting::setSecret('pnr.whatsapp_token', 'secret-token');
        AppSetting::set('pnr.whatsapp_group_id', '120363000000000001@g.us');
        AppSetting::set('pnr.travel_hold_days', 0);   // travel-date reminders are tested in TravelReminderSenderTest
        AppSetting::set('pnr.travel_today', '0');
        foreach (['hours_last_call' => 1, 'hours_urgent' => 6, 'hours_due' => 24, 'hours_upcoming' => 48] as $key => $value) {
            AppSetting::set('pnr.' . $key, $value);
        }
        foreach ([AlertRunner::LAST_RUN, AlertRunner::LAST_CRON, AlertRunner::LAST_TRIGGER] as $key) {
            AppSetting::set($key, null);
        }

        $this->admin = $this->user('runner-admin', 'Admin');
        $this->staff = $this->user('runner-staff', 'Staff');
    }

    private function user(string $name, string $role): User
    {
        $user = User::create([
            'firstName' => 'Runner', 'lastName' => 'Tester', 'email' => $name . '@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function pnr(string $pnr, int $minutesLeft): DailySaleTicket
    {
        return DailySaleTicket::create([
            'date' => Carbon::now()->toDateString(), 'pnr' => $pnr, 'system' => 'Amadeus', 'pax_name' => 'TEST/PAX MR',
            'time_limit' => Carbon::now()->addMinutes($minutesLeft), 'status' => 'booked', 'user_id' => $this->admin->id,
            'sale_price' => 500, 'payment' => 0, 'pendings' => 500, 'issued_price' => 450, 'type' => 'pending',
        ]);
    }

    private function assertWhatsAppSentFor(string $pnr): void
    {
        Http::assertSent(function ($request) use ($pnr) {
            return strpos((string) $request['message'], $pnr) !== false;
        });
    }

    private function setting(string $key)
    {
        AppSetting::flushCache();

        return AppSetting::get($key);
    }

    public function test_the_scheduler_runs_the_check_every_minute_inside_its_own_php_process(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(function ($event) {
            return $event->description === 'pnr:alerts';
        });
        $this->assertCount(1, $events);
        $event = $events->first();
        // a callback, not `php artisan pnr:alerts` in a second process (that fails silently on shared cPanel hosting)
        $this->assertInstanceOf(CallbackEvent::class, $event);
        $this->assertSame('* * * * *', $event->expression);

        $this->pnr('SCHED1', 3 * 60);
        $event->run($this->app);

        $this->assertWhatsAppSentFor('SCHED1');
        $this->assertSame(AlertRunner::CRON, $this->setting(AlertRunner::LAST_TRIGGER));
        $this->assertTrue(AlertRunner::status()['cron_ok']);
    }

    public function test_records_when_the_check_ran_and_what_started_it(): void
    {
        $runner = app(AlertRunner::class);

        $runner->run(AlertRunner::CRON, true); // a dry run doesn't count
        $this->assertNull($this->setting(AlertRunner::LAST_RUN));

        $runner->run(AlertRunner::WEB);
        $status = AlertRunner::status();
        $this->assertNotNull($status['last_run']);
        $this->assertNull($status['last_cron']);
        $this->assertSame(AlertRunner::WEB, $status['last_trigger']);
        $this->assertFalse($status['cron_ok']); // the backup check is not the cron

        $runner->run(AlertRunner::CRON);
        $this->assertTrue(AlertRunner::status()['cron_ok']);
        $this->assertFalse(AlertRunner::status(Carbon::now()->addMinutes(AlertRunner::CRON_STALE_MINUTES + 1))['cron_ok']);
    }

    public function test_only_one_check_runs_at_a_time(): void
    {
        $this->pnr('LOCKD1', 3 * 60);
        $busy = Cache::lock(AlertRunner::LOCK, 60);
        $this->assertTrue($busy->get());

        $this->assertNull(app(AlertRunner::class)->run(AlertRunner::CRON));
        Http::assertNothingSent();

        $busy->release();
        $this->assertNotNull(app(AlertRunner::class)->run(AlertRunner::CRON));
        $this->assertWhatsAppSentFor('LOCKD1');
    }

    public function test_a_broken_part_does_not_stop_the_check(): void
    {
        $this->mock(PnrAlertSender::class, function ($mock) {
            $mock->shouldReceive('run')->andThrow(new RuntimeException('database went away'));
        });

        $result = app(AlertRunner::class)->run(AlertRunner::CRON);

        $this->assertSame(['Could not check the time-limit alerts: database went away'], $result['time_limits']['failed']);
        $this->assertArrayHasKey('note', $result['travel']); // the travel-date reminders still ran
        $this->assertNotNull($this->setting(AlertRunner::LAST_CRON));
    }

    public function test_backup_check_runs_after_a_page_when_no_check_ran_for_a_few_minutes(): void
    {
        config(['pnr.backup_check' => true]);
        AppSetting::set(AlertRunner::LAST_RUN, Carbon::now()->subMinutes(AlertRunner::BACKUP_AFTER_MINUTES + 2)->format('Y-m-d H:i:s'));
        $this->pnr('BACKUP', 3 * 60);

        $this->actingAs($this->staff)->get(route('pnr.index'))->assertOk();

        $this->assertWhatsAppSentFor('BACKUP');
        $this->assertSame(AlertRunner::WEB, $this->setting(AlertRunner::LAST_TRIGGER));
    }

    public function test_no_backup_check_while_the_cron_keeps_up(): void
    {
        config(['pnr.backup_check' => true]);
        AppSetting::set(AlertRunner::LAST_RUN, Carbon::now()->subMinute()->format('Y-m-d H:i:s'));
        $this->pnr('NOBAK1', 3 * 60);

        $this->actingAs($this->staff)->get(route('pnr.index'))->assertOk();

        Http::assertNothingSent();
    }

    public function test_backup_check_needs_a_signed_in_user_and_looks_at_most_once_a_minute(): void
    {
        config(['pnr.backup_check' => true]);
        $this->pnr('NOBAK2', 3 * 60);

        $this->get(route('login'));
        Http::assertNothingSent();

        $this->actingAs($this->staff)->get(route('pnr.index'))->assertOk(); // never ran: runs now
        $this->assertWhatsAppSentFor('NOBAK2');

        AppSetting::set(AlertRunner::LAST_RUN, null);
        $this->pnr('NOBAK3', 3 * 60);
        $this->actingAs($this->staff)->get(route('pnr.index'))->assertOk(); // same minute: no second look
        Http::assertSentCount(1);
    }

    public function test_backup_check_is_off_in_tests_and_on_the_local_dev_server(): void
    {
        config(['pnr.backup_check' => null]); // automatic: PHP_SAPI is "cli" here, "cli-server" for `php -S`
        $this->assertFalse(RunPnrAlertsWhenDue::enabled());
        $this->pnr('NOBAK4', 3 * 60);

        $this->actingAs($this->staff)->get(route('pnr.index'))->assertOk();

        Http::assertNothingSent();
    }

    public function test_run_now_sends_what_is_due_and_says_what_happened(): void
    {
        $this->pnr('RUNNOW', 3 * 60);

        $response = $this->actingAs($this->admin)->postJson(route('pnr.settings.run'))
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertContains('✅ Sent — whatsapp: RUNNOW', $response->json('lines'));
        $this->assertWhatsAppSentFor('RUNNOW');
        $this->assertSame(AlertRunner::MANUAL, $this->setting(AlertRunner::LAST_TRIGGER));

        $again = $this->actingAs($this->admin)->postJson(route('pnr.settings.run'))->assertOk();
        $this->assertContains('Nothing new to send: every alert due so far has already gone out.', $again->json('lines'));
        Http::assertSentCount(1);
    }

    public function test_staff_cannot_run_the_check(): void
    {
        $this->pnr('RUNNO2', 3 * 60);

        $this->actingAs($this->staff)->postJson(route('pnr.settings.run'))->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_settings_page_says_whether_the_server_cron_is_running(): void
    {
        $this->actingAs($this->admin)->get(route('pnr.settings'))
            ->assertOk()
            ->assertSee('The server cron job is not running')
            ->assertSee(base_path() . ' &amp;&amp; ', false)
            ->assertSee('artisan schedule:run')
            ->assertSee('Run the alert check now');

        AppSetting::set(AlertRunner::LAST_CRON, Carbon::now()->subMinute()->format('Y-m-d H:i:s'));
        $this->actingAs($this->admin)->get(route('pnr.settings'))
            ->assertOk()
            ->assertSee('Running every minute')
            ->assertDontSee('The server cron job is not running');

        $stopped = Carbon::now()->subHours(2);
        AppSetting::set(AlertRunner::LAST_CRON, $stopped->format('Y-m-d H:i:s'));
        $this->actingAs($this->admin)->get(route('pnr.settings'))
            ->assertOk()
            ->assertSee('The server cron job is not running')
            ->assertSee('has not run the alert check since <b>' . $stopped->copy()->timezone('Europe/Madrid')->format('d M H:i'), false);
    }

    public function test_tracker_warns_admins_but_not_staff_when_the_cron_is_not_running(): void
    {
        $warning = 'Automatic WhatsApp / email alerts are not running on the server';

        $this->actingAs($this->admin)->get(route('pnr.index'))->assertOk()->assertSee($warning);
        $this->actingAs($this->staff)->get(route('pnr.index'))->assertOk()->assertDontSee($warning);

        AppSetting::set(AlertRunner::LAST_CRON, Carbon::now()->subMinute()->format('Y-m-d H:i:s'));
        $this->actingAs($this->admin)->get(route('pnr.index'))->assertOk()->assertDontSee($warning);
    }
}
