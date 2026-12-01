<?php

namespace App\Console\Commands;

use App\Services\Pnr\PnrAlertSender;
use App\Services\Pnr\TravelReminderSender;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Runs every 5 minutes from the scheduler (app/Console/Kernel.php): time-limit alerts as soon as they are due,
 * plus the once-a-day travel-date reminders (on-hold PNRs travelling soon, passengers travelling today).
 */
class SendPnrAlerts extends Command
{
    protected $signature = 'pnr:alerts {--dry-run : Show what would be sent without sending anything}';

    protected $description = 'Send PNR time-limit alerts and the daily travel-date reminders by email and WhatsApp';

    public function handle(PnrAlertSender $sender, TravelReminderSender $travel): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $sender->run($dryRun);
        $daily = $travel->run($dryRun);

        $this->info('Open PNRs near their time limit: ' . $result['checked']);
        foreach (['alerts' => 'Alert level', 'sent' => 'Sent', 'skipped' => 'Skipped', 'failed' => 'FAILED'] as $key => $label) {
            foreach ($result[$key] as $line) {
                $key === 'failed' ? $this->error("$label: $line") : $this->line("$label: $line");
            }
        }

        $this->info('Travel-date reminders: ' . $daily['note']);
        foreach (['sent' => 'Sent', 'skipped' => 'Skipped', 'failed' => 'FAILED'] as $key => $label) {
            foreach ($daily[$key] as $line) {
                $key === 'failed' ? $this->error("$label: $line") : $this->line("$label: $line");
            }
        }

        if ($result['sent'] || $result['failed'] || $daily['sent'] || $daily['failed']) {
            Log::info('pnr:alerts', ['time_limits' => $result, 'travel' => $daily]);
        }

        return ($result['failed'] || $daily['failed']) ? 1 : 0;
    }
}
