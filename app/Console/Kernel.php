<?php

namespace App\Console;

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
     * Needs the server cron: * * * * * php /path/to/artisan schedule:run
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // PNR ticketing time-limit alerts by email + WhatsApp (replaces the old 1-hour / 20-minute reminder emails).
        // Settings: PNR Tracker → Alert settings. Logic: App\Services\Pnr\PnrAlertSender.
        $schedule->command('pnr:alerts')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);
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
