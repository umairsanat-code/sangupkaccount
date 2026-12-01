<?php

namespace App\Http\View\Composers;

use App\Models\DailySaleTicket;
use App\Services\Pnr\PnrTracker;
use Carbon\Carbon;
use Illuminate\View\View;
use Throwable;

/**
 * Number of Reserved PNRs that need ticketing now (🔴 urgent or ⛔ time limit passed),
 * shown as a red badge in the header and the sidebar on every page.
 * Admins count every PNR, staff only the ones they added (what they see in the PNR Tracker).
 */
class PnrAttentionComposer
{
    public function compose(View $view): void
    {
        $view->with('pnrAttention', $this->count());
    }

    /** Computed once per request (header + sidebar), per user: admins and staff get different counts. */
    private function count(): int
    {
        $user = auth()->user();
        if (!$user) {
            return 0;
        }
        $cache = request()->attributes;
        $key = 'pnrAttention.' . $user->id;
        if ($cache->has($key)) {
            return $cache->get($key);
        }

        try {
            $hours = PnrTracker::thresholds()[PnrTracker::URGENT];
            $count = DailySaleTicket::visibleTo($user)->open()
                ->where('time_limit', '<=', Carbon::now()->addMinutes((int) round($hours * 60)))
                ->count();
        } catch (Throwable $e) {
            $count = 0; // e.g. before the PNR migrations have run
        }
        $cache->set($key, $count);

        return $count;
    }
}
