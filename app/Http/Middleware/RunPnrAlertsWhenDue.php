<?php

namespace App\Http\Middleware;

use App\Services\Pnr\AlertRunner;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Backup for the server cron. After a page has been sent to a signed-in user, the PNR alert check runs if none has
 * run for a few minutes (AlertRunner::BACKUP_AFTER_MINUTES). If the cron job is missing or broken, time-limit alerts
 * still go out while the team uses the app (the PNR Tracker page also reloads itself every 5 minutes).
 * The page is not slowed down: the check runs after the response is sent (PHP-FPM / LiteSpeed), at most one look per
 * minute for all users together, and only one check at a time.
 *
 * Off in tests and on the local `php -S` dev server, where it would post real WhatsApp messages from a developer's
 * machine. config('pnr.backup_check') (env PNR_ALERTS_BACKUP_CHECK) can force it on or off.
 */
class RunPnrAlertsWhenDue
{
    private const LOOK = 'pnr-alerts:backup-look';

    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }

    public function terminate(Request $request, $response): void
    {
        if (!self::enabled() || !$request->user()) {
            return;
        }

        try {
            if (!Cache::add(self::LOOK, 1, 60) || !AlertRunner::backupDue()) {
                return;
            }
            ignore_user_abort(true);
            @set_time_limit(180);
            app(AlertRunner::class)->run(AlertRunner::WEB);
        } catch (Throwable $e) {
            report($e); // the backup must never break a page
        }
    }

    public static function enabled(): bool
    {
        $setting = config('pnr.backup_check');
        if ($setting !== null && $setting !== '') {
            return filter_var($setting, FILTER_VALIDATE_BOOLEAN);
        }

        return !in_array(PHP_SAPI, ['cli', 'cli-server', 'phpdbg'], true);
    }
}
