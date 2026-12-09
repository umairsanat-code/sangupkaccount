<?php

namespace App\Services\Pnr;

use App\Models\AppSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One PNR alert check: the time-limit alerts (PnrAlertSender) and the daily reminders: TTL passed but not
 * ticketed, travel date coming up, travelling today (TravelReminderSender). It is started by:
 *  - the server cron, every minute: `schedule:run` (app/Console/Kernel.php, inside the same PHP process) or
 *    `php artisan pnr:alerts`;
 *  - the app itself as a backup, right after a page is served to a signed-in user, when no check has run for a few
 *    minutes (App\Http\Middleware\RunPnrAlertsWhenDue), so alerts still go out if the cron job stops;
 *  - the "Run the alert check now" button in PNR alert settings.
 *
 * Only one check runs at a time (cache lock), so two triggers can never send the same alert twice. Each finished
 * check is recorded in app_settings (when, and what started it), shown in Alert settings and on the PNR Tracker.
 */
class AlertRunner
{
    public const CRON = 'cron';
    public const WEB = 'web';
    public const MANUAL = 'manual';

    public const TRIGGERS = [
        self::CRON   => 'the server cron',
        self::WEB    => 'the app (backup check)',
        self::MANUAL => 'Run now in Alert settings',
    ];

    /** UTC "Y-m-d H:i:s" of the last finished check (any trigger) and of the last one started by the server cron. */
    public const LAST_RUN = 'pnr.alerts_last_run';
    public const LAST_CRON = 'pnr.alerts_last_cron';
    public const LAST_TRIGGER = 'pnr.alerts_last_trigger';

    /** The app runs a backup check when the last check is at least this old … */
    public const BACKUP_AFTER_MINUTES = 3;
    /** … and Alert settings says the cron is not running when it hasn't run for this long. */
    public const CRON_STALE_MINUTES = 10;

    public const LOCK = 'pnr-alerts:running';
    /** A check still holding the lock after this long is assumed dead (e.g. its process was killed). */
    private const LOCK_SECONDS = 240;

    /** @var PnrAlertSender */
    private $alerts;
    /** @var TravelReminderSender */
    private $travel;

    public function __construct(PnrAlertSender $alerts, TravelReminderSender $travel)
    {
        $this->alerts = $alerts;
        $this->travel = $travel;
    }

    /**
     * Runs one check. Returns null, without doing anything, when another check is running right now.
     *
     * @return array{time_limits: array, travel: array}|null
     */
    public function run(string $trigger, bool $dryRun = false, ?Carbon $now = null): ?array
    {
        try {
            $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
            if (!$lock->get()) {
                return null;
            }
        } catch (Throwable $e) {
            // the cache can't lock on this server: better to run (sends are still logged) than to send nothing
            report($e);
            $lock = null;
        }

        try {
            AppSetting::flushCache(); // a long-running process (or the page that triggered us) may hold old settings
            $now = $now ? $now->copy() : Carbon::now();

            // each part on its own: a problem with one must not stop the other
            $result = [
                'time_limits' => $this->part('time-limit alerts', function () use ($dryRun, $now) {
                    return $this->alerts->run($dryRun, $now);
                }, ['checked' => 0, 'alerts' => []]),
                'travel' => $this->part('travel-date reminders', function () use ($dryRun, $now) {
                    return $this->travel->run($dryRun, $now);
                }, ['note' => 'could not run', 'passed' => 0, 'hold' => 0, 'today' => 0]),
            ];

            if (!$dryRun) {
                $this->record($trigger, $now);
            }
        } finally {
            if ($lock) {
                $lock->release();
            }
        }

        // only real sends and failures: a channel that isn't set up is "skipped" on every check
        if (self::hasActivity($result, ['sent', 'failed'])) {
            Log::info('pnr:alerts', ['trigger' => $trigger] + $result);
        }

        return $result;
    }

    /** Backup check (RunPnrAlertsWhenDue): true when no check has finished in the last few minutes. */
    public static function backupDue(?Carbon $now = null): bool
    {
        AppSetting::flushCache();
        $last = self::time(AppSetting::get(self::LAST_RUN));

        return !$last || $last->lte(($now ?: Carbon::now())->copy()->subMinutes(self::BACKUP_AFTER_MINUTES));
    }

    /**
     * Is the alert check running? For Alert settings and the warning on the PNR Tracker.
     *
     * @return array{last_run: ?Carbon, last_cron: ?Carbon, last_trigger: ?string, cron_ok: bool}
     */
    public static function status(?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now();
        $lastCron = self::time(AppSetting::get(self::LAST_CRON));

        return [
            'last_run'     => self::time(AppSetting::get(self::LAST_RUN)),
            'last_cron'    => $lastCron,
            'last_trigger' => AppSetting::get(self::LAST_TRIGGER),
            'cron_ok'      => $lastCron !== null && $lastCron->gt($now->copy()->subMinutes(self::CRON_STALE_MINUTES)),
        ];
    }

    /** One line per thing that happened, for the "Run now" button. */
    public static function summary(array $result): array
    {
        $alerts = $result['time_limits'];
        $travel = $result['travel'];
        $lines = [];

        $lines[] = 'Time-limit alerts: ' . (count($alerts['alerts'])
            ? count($alerts['alerts']) . ' Reserved PNR(s) at an alert level (' . implode(', ', $alerts['alerts']) . ').'
            : 'no Reserved PNR is within the alert hours.');
        $lines[] = 'Travel-date reminders: ' . $travel['note'] . '.';

        foreach ([$alerts, $travel] as $part) {
            foreach ($part['sent'] as $line) {
                $lines[] = '✅ Sent — ' . $line;
            }
            foreach ($part['skipped'] as $line) {
                $lines[] = '⚠️ Not sent — ' . $line;
            }
            foreach ($part['failed'] as $line) {
                $lines[] = '❌ Failed (retried automatically) — ' . $line;
            }
        }
        if (!self::hasActivity($result)) {
            $lines[] = 'Nothing new to send: every alert due so far has already gone out.';
        }

        return $lines;
    }

    public static function hasActivity(array $result, array $kinds = ['sent', 'skipped', 'failed']): bool
    {
        foreach (['time_limits', 'travel'] as $part) {
            foreach ($kinds as $kind) {
                if (!empty($result[$part][$kind])) {
                    return true;
                }
            }
        }

        return false;
    }

    private function part(string $name, callable $run, array $empty): array
    {
        try {
            return $run();
        } catch (Throwable $e) {
            report($e);

            return $empty + ['sent' => [], 'skipped' => [], 'failed' => ['Could not check the ' . $name . ': ' . $e->getMessage()]];
        }
    }

    private function record(string $trigger, Carbon $now): void
    {
        try {
            $time = $now->copy()->timezone('UTC')->format('Y-m-d H:i:s');
            AppSetting::set(self::LAST_RUN, $time);
            AppSetting::set(self::LAST_TRIGGER, $trigger);
            if ($trigger === self::CRON) {
                AppSetting::set(self::LAST_CRON, $time);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function time(?string $value): ?Carbon
    {
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse($value, 'UTC');
        } catch (Throwable $e) {
            return null;
        }
    }
}
