<?php

namespace App\Console\Commands;

use App\Services\Pnr\AlertRunner;
use Illuminate\Console\Command;

/**
 * One PNR alert check by hand or from a cron job: time-limit alerts as soon as they are due, plus the once-a-day
 * reminders (TTL passed but not ticketed, on-hold PNRs travelling soon, passengers travelling today). The scheduler
 * (app/Console/Kernel.php) runs the same check every minute; see App\Services\Pnr\AlertRunner.
 */
class SendPnrAlerts extends Command
{
    protected $signature = 'pnr:alerts {--dry-run : Show what would be sent without sending anything}';

    protected $description = 'Send PNR time-limit alerts and the daily reminders by WhatsApp and email';

    public function handle(AlertRunner $runner): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $all = $runner->run(AlertRunner::CRON, $dryRun);
        if ($all === null) {
            $this->info('Another alert check is running right now; nothing to do.');
            return 0;
        }
        $result = $all['time_limits'];
        $daily = $all['travel'];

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

        return ($result['failed'] || $daily['failed']) ? 1 : 0;
    }
}
