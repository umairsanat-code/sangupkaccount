<?php

namespace App\Console;

use App\Services\Pnr\AlertRunner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     * Needs the server cron, every minute: * * * * * cd /path/to/app && php artisan schedule:run >/dev/null 2>&1
     * (Alert settings shows the exact line for this server.)
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // PNR time-limit alerts + daily travel-date reminders by WhatsApp and email (App\Services\Pnr\AlertRunner).
        // Every minute, inside this same PHP process: no second `php artisan` process is started, because on shared
        // cPanel hosting that fails silently (proc_open switched off, or a different PHP binary for sub-processes).
        // Nothing is sent twice (pnr_alert_logs) and only one check runs at a time (the runner's lock).
        // Settings and the "is the cron running?" status: PNR Tracker → Alert settings.
        $schedule->call(function () {
            app(AlertRunner::class)->run(AlertRunner::CRON);
        })->name('pnr:alerts')->everyMinute();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
