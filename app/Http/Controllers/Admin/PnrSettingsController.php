<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\PnrAlertLog;
use App\Services\GreenApiService;
use App\Services\Pnr\AlertRunner;
use App\Services\Pnr\PnrAlertSender;
use App\Services\Pnr\TravelReminderSender;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PNR alert settings (admins): when time-limit alerts and the daily reminders (TTL passed, travel date) go out,
 * to which emails, and the WhatsApp groups (Green-API): the alerts group and the "travelling today" group.
 * Also shows whether the automatic alert check is running (server cron) and can run it at once.
 */
class PnrSettingsController extends Controller
{
    public function edit()
    {
        $whatsapp = GreenApiService::fromSettings();

        return view('admin.pnr.settings', [
            'hours' => [
                'upcoming'  => AppSetting::get('pnr.hours_upcoming', 48),
                'due'       => AppSetting::get('pnr.hours_due', 24),
                'urgent'    => AppSetting::get('pnr.hours_urgent', 6),
                'last_call' => AppSetting::get('pnr.hours_last_call', 1),
            ],
            'channels'     => AppSetting::get('pnr.alert_channels', 'both'),
            'daily'        => TravelReminderSender::settings(),
            'emails'       => AppSetting::get('pnr.alert_emails', ''),
            'systems'      => AppSetting::get('pnr.booking_systems', ''),
            'instance'     => AppSetting::get('pnr.whatsapp_instance', ''),
            'apiUrl'       => AppSetting::get('pnr.whatsapp_api_url', ''),
            'hasToken'     => (bool) AppSetting::getSecret('pnr.whatsapp_token'),
            'groupId'      => AppSetting::get('pnr.whatsapp_group_id', ''),
            'groupName'    => AppSetting::get('pnr.whatsapp_group_name', ''),
            'todayGroupId'   => AppSetting::get('pnr.whatsapp_today_group_id', ''),
            'todayGroupName' => AppSetting::get('pnr.whatsapp_today_group_name', ''),
            'connected'    => $whatsapp->isConfigured() && AppSetting::get('pnr.whatsapp_group_id'),
            'lastSent'     => [
                'email'    => PnrAlertLog::where('channel', 'email')->where('status', 'sent')->max('sent_at'),
                'whatsapp' => PnrAlertLog::where('channel', 'whatsapp')->where('status', 'sent')->max('sent_at'),
                'today'    => PnrAlertLog::where('channel', TravelReminderSender::TODAY_CHANNEL)->where('status', 'sent')->max('sent_at'),
            ],
            'lastFailure'  => PnrAlertLog::where('status', 'failed')->latest('updated_at')->first(),
            'runner'       => AlertRunner::status(),
            'cronCommand'  => 'cd ' . base_path() . ' && ' . self::cliPhp() . ' artisan schedule:run >/dev/null 2>&1',
        ]);
    }

    /** "Run the alert check now": the same check the server cron runs every minute; sends whatever is due now. */
    public function run()
    {
        @set_time_limit(180);
        $result = app(AlertRunner::class)->run(AlertRunner::MANUAL);
        if ($result === null) {
            return response()->json(['ok' => false, 'message' => 'An alert check is running right now. Try again in a minute.']);
        }

        $failed = $result['time_limits']['failed'] || $result['travel']['failed'];

        return response()->json([
            'ok'      => !$failed,
            'message' => $failed ? 'The check ran, but some alerts could not be sent (they are retried automatically).' : 'Alert check done.',
            'lines'   => AlertRunner::summary($result),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'hours_upcoming'  => 'required|numeric|min:1|max:720',
            'hours_due'       => 'required|numeric|min:1|max:720',
            'hours_urgent'    => 'required|numeric|min:0.5|max:720',
            'hours_last_call' => 'nullable|numeric|min:0|max:720',
            'alert_channels'  => 'required|in:both,email,whatsapp,off',
            'daily_time'        => 'required|date_format:H:i',
            'travel_hold_days'  => 'required|integer|min:0|max:365',
            'travel_hold_every' => 'required|integer|min:1|max:90',
            'travel_today'      => 'nullable|boolean',
            'passed_reminders'  => 'nullable|boolean',
            'passed_every'      => 'nullable|integer|min:1|max:90',
            'passed_daily_days' => 'nullable|integer|min:0|max:90',
            'alert_emails'    => 'nullable|string|max:2000',
            'booking_systems' => 'nullable|string|max:2000',
            'whatsapp_instance' => 'nullable|string|max:30',
            'whatsapp_api_url'  => 'nullable|url|max:200',
            'whatsapp_token'    => 'nullable|string|max:200',
            'whatsapp_group_id'   => 'nullable|string|max:100',
            'whatsapp_group_name' => 'nullable|string|max:200',
            'whatsapp_today_group_id'   => 'nullable|string|max:100',
            'whatsapp_today_group_name' => 'nullable|string|max:200',
            'remove_token'      => 'nullable|boolean',
        ]);

        $lastCall = (float) ($data['hours_last_call'] ?? 0);
        if (!($data['hours_urgent'] < $data['hours_due'] && $data['hours_due'] <= $data['hours_upcoming'] && $lastCall < $data['hours_urgent'])) {
            throw ValidationException::withMessages(['hours_due' => 'The hours must go from small to big: Last call < Urgent < Due soon ≤ Upcoming.']);
        }

        $emails = preg_split('/[\s,;]+/', (string) ($data['alert_emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $bad = array_filter($emails, function ($email) {
            return !filter_var($email, FILTER_VALIDATE_EMAIL);
        });
        if ($bad) {
            throw ValidationException::withMessages(['alert_emails' => 'Not a valid email: ' . implode(', ', $bad)]);
        }

        AppSetting::set('pnr.hours_upcoming', $data['hours_upcoming']);
        AppSetting::set('pnr.hours_due', $data['hours_due']);
        AppSetting::set('pnr.hours_urgent', $data['hours_urgent']);
        AppSetting::set('pnr.hours_last_call', $lastCall);
        AppSetting::set('pnr.alert_channels', $data['alert_channels']);
        AppSetting::set('pnr.daily_time', $data['daily_time']);
        AppSetting::set('pnr.travel_hold_days', (int) $data['travel_hold_days']);
        AppSetting::set('pnr.travel_hold_every', (int) $data['travel_hold_every']);
        AppSetting::set('pnr.travel_today', $request->boolean('travel_today') ? '1' : '0');
        // 🔔 TTL passed reminders: left as they are when the form didn't send them (a page opened before an update),
        // so they are never switched off by accident
        if ($request->has('passed_reminders')) {
            AppSetting::set('pnr.passed_reminders', $request->boolean('passed_reminders') ? '1' : '0');
        }
        foreach (['passed_every' => 'pnr.passed_every', 'passed_daily_days' => 'pnr.passed_daily_days'] as $field => $key) {
            if (isset($data[$field])) {
                AppSetting::set($key, (int) $data[$field]);
            }
        }
        AppSetting::set('pnr.alert_emails', implode("\n", array_unique($emails)));
        AppSetting::set('pnr.booking_systems', trim(preg_replace("/\r\n?/", "\n", (string) ($data['booking_systems'] ?? ''))));
        AppSetting::set('pnr.whatsapp_instance', preg_replace('/\D/', '', (string) ($data['whatsapp_instance'] ?? '')));
        AppSetting::set('pnr.whatsapp_api_url', rtrim((string) ($data['whatsapp_api_url'] ?? ''), '/'));
        AppSetting::set('pnr.whatsapp_group_id', trim((string) ($data['whatsapp_group_id'] ?? '')));
        AppSetting::set('pnr.whatsapp_group_name', trim((string) ($data['whatsapp_group_name'] ?? '')));
        AppSetting::set('pnr.whatsapp_today_group_id', trim((string) ($data['whatsapp_today_group_id'] ?? '')));
        AppSetting::set('pnr.whatsapp_today_group_name', trim((string) ($data['whatsapp_today_group_name'] ?? '')));
        if ($request->boolean('remove_token')) {
            AppSetting::setSecret('pnr.whatsapp_token', null);
        } elseif (!empty($data['whatsapp_token'])) {
            AppSetting::setSecret('pnr.whatsapp_token', trim($data['whatsapp_token']));
        }

        toastr()->success('PNR alert settings saved.');

        return redirect()->route('pnr.settings');
    }

    /** "Load my groups": lists the WhatsApp groups of the linked account (uses the values typed in the form). */
    public function groups(Request $request)
    {
        try {
            $service = $this->serviceFromForm($request);
            $state = $service->state();
            if ($state !== 'authorized') {
                return response()->json(['ok' => false, 'message' => 'The WhatsApp account is not linked (Green-API status: ' . $state . '). Scan the QR code in the Green-API console first.']);
            }

            return response()->json(['ok' => true, 'groups' => $service->groups()]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    /** "Send test" buttons. */
    public function test(Request $request)
    {
        $request->validate(['channel' => 'required|in:email,whatsapp,whatsapp_today']);
        $now = Carbon::now();

        try {
            if ($request->channel === 'email') {
                $emails = PnrAlertSender::emails();
                if (!$emails) {
                    return response()->json(['ok' => false, 'message' => 'Add at least one team email and save first.']);
                }
                Mail::raw("This is a test from Sangu Accounts.\n\nPNR time-limit alerts will arrive at this address.", function ($message) use ($emails) {
                    $message->to($emails)->subject('✅ Test: PNR alerts are working');
                });

                return response()->json(['ok' => true, 'message' => 'Test email sent to ' . implode(', ', $emails) . '.']);
            }

            if ($request->channel === 'whatsapp_today') {
                $group = AppSetting::get('pnr.whatsapp_today_group_id');
                if (!$group) {
                    return response()->json(['ok' => false, 'message' => 'Choose the “Travelling today” group and save first.']);
                }
                GreenApiService::fromSettings()->sendMessage($group, "✅ *Test from Sangu Accounts*\nEvery morning the passengers travelling with us that day will be posted in this group.");

                return response()->json(['ok' => true, 'message' => 'Test message sent to the “Travelling today” group.']);
            }

            $group = AppSetting::get('pnr.whatsapp_group_id');
            if (!$group) {
                return response()->json(['ok' => false, 'message' => 'Choose the WhatsApp group and save first.']);
            }
            GreenApiService::fromSettings()->sendMessage($group, "✅ *Test from Sangu Accounts*\nPNR time-limit alerts will be posted in this group.");

            return response()->json(['ok' => true, 'message' => 'Test message sent to the WhatsApp group.']);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Command-line PHP for the cron job. On cPanel the web server runs e.g. /opt/cpanel/ea-php81/root/usr/sbin/php-fpm;
     * the matching command-line PHP is /opt/cpanel/ea-php81/root/usr/bin/php.
     */
    private static function cliPhp(): string
    {
        $binary = (string) PHP_BINARY;
        if (preg_match('#^(/opt/cpanel/ea-php\d+)/#', $binary, $m)) {
            return $m[1] . '/root/usr/bin/php';
        }
        if (preg_match('#^(/opt/alt/php\d+)/#', $binary, $m)) { // CloudLinux PHP selector
            return $m[1] . '/usr/bin/php';
        }

        return '/usr/local/bin/php';
    }

    private function serviceFromForm(Request $request): GreenApiService
    {
        $token = trim((string) $request->whatsapp_token) ?: AppSetting::getSecret('pnr.whatsapp_token');

        return new GreenApiService(
            $request->whatsapp_api_url ?: null,
            $request->whatsapp_instance ?: AppSetting::get('pnr.whatsapp_instance'),
            $token
        );
    }
}
