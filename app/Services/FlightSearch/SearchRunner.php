<?php

namespace App\Services\FlightSearch;

use App\Models\FlightSearch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs a saved search at once, inside the web request that asks for it (no queue, no worker): the results page
 * asks the server to run its search and shows the progress meanwhile. Only one request runs a search (claim);
 * the progress is saved on the flight_searches row for the status page, then the results, which identical
 * searches reuse for a while (cache_minutes).
 */
class SearchRunner
{
    /** @var CheapestFlightService */
    private $service;

    public function __construct(CheapestFlightService $service)
    {
        $this->service = $service;
    }

    /**
     * Take the search for this request. False when another request has already started it (or it has finished).
     */
    public function claim(FlightSearch $search): bool
    {
        $claimed = FlightSearch::whereKey($search->id)->where('status', FlightSearch::QUEUED)->update([
            'status'        => FlightSearch::RUNNING,
            'started_at'    => now(),
            'progress_note' => 'Starting…',
            'error'         => null,
            'updated_at'    => now(),
        ]);
        $search->refresh();

        return $claimed === 1;
    }

    /** Run a claimed search to the end; the outcome is saved on the search. */
    public function run(FlightSearch $search): void
    {
        $lastSave = 0.0;
        $progress = function (int $done, int $total, string $note) use ($search, &$lastSave) {
            // always when the counts change; a new note alone at most once per second
            $now = microtime(true);
            $changed = $done !== (int) $search->progress_done || $total !== (int) $search->progress_total;
            if (!$changed && $now - $lastSave < 1) {
                return;
            }
            $lastSave = $now;
            $search->forceFill(['progress_done' => $done, 'progress_total' => $total, 'progress_note' => mb_substr($note, 0, 250)])->save();
        };

        try {
            $results = $this->service->run($search->params ?? [], $progress);
        } catch (SearchFailedException | SearchTooLargeException $e) {
            $this->fail($search, $e->getMessage());

            return;
        } catch (Throwable $e) {
            Log::error('[flight-finder] search crashed', [
                'search_id' => $search->id, 'params' => $search->params, 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            $this->fail($search, 'The search stopped because of an unexpected error. Please try again; if it happens again, tell an admin (see the app log).');

            return;
        }

        $cheapest = $results['cheapest']['price'] ?? null;
        $search->forceFill([
            'status'         => FlightSearch::DONE,
            'results'        => $results,
            'source'         => $results['source'] ?? null,
            'cheapest_price' => $cheapest,
            'currency'       => $results['currency'] ?? $search->currency,
            'progress_done'  => max($search->progress_done, $search->progress_total),
            'progress_total' => max($search->progress_done, $search->progress_total),
            'progress_note'  => 'Finished',
            'finished_at'    => now(),
        ])->save();

        // identical searches reuse these results for a while (not empty results: a later try may do better)
        if ($cheapest !== null) {
            Cache::put(FlightSearch::cacheKey($search->params_hash), $results, now()->addMinutes((int) config('flight_search.cache_minutes', 60)));
        }
    }

    /**
     * A running search whose progress has not moved for run.stale_seconds was stopped by the server (restart,
     * time limit), and a search that was saved but never started (its page was closed at once) is too old to run
     * after run.start_within_minutes: mark it failed so the page stops waiting. True when it was marked.
     */
    public static function failIfStale(FlightSearch $search): bool
    {
        if ($search->status === FlightSearch::QUEUED && $search->created_at
            && $search->created_at->lt(now()->subMinutes((int) config('flight_search.run.start_within_minutes', 60)))) {
            (new static(app(CheapestFlightService::class)))->fail($search, 'This search was saved but never started (its page was closed straight away). Please click Run again.');

            return true;
        }
        if ($search->status !== FlightSearch::RUNNING || !$search->updated_at) {
            return false;
        }
        if ($search->updated_at->gt(now()->subSeconds((int) config('flight_search.run.stale_seconds', 300)))) {
            return false;
        }
        Log::warning('[flight-finder] search stopped without finishing', ['search_id' => $search->id, 'last_progress' => $search->updated_at->toIso8601String()]);
        (new static(app(CheapestFlightService::class)))->fail($search, 'The search stopped before it finished (the server ended it). Please click Run again.');

        return true;
    }

    private function fail(FlightSearch $search, string $message): void
    {
        $search->forceFill([
            'status'        => FlightSearch::FAILED,
            'error'         => $message,
            'progress_note' => 'Stopped',
            'finished_at'   => now(),
        ])->save();
    }
}
