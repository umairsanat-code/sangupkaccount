<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\FlightSearchRequest;
use App\Models\FlightSearch;
use App\Models\User;
use App\Services\FlightSearch\SearchParams;
use App\Services\FlightSearch\SearchRunner;
use App\Services\FlightSearch\SerpApiClient;
use App\Services\FlightSearch\SerpApiKeys;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Cheapest Flight Finder: agents search several dates at once (round trip, one way or multi-city) on Google
 * Flights through SerpApi and get the cheapest and the best option. A search starts as soon as its results page
 * opens (the page asks the server to run it and shows the progress); there is no queue. The module never books:
 * agents re-check the price and book in Amadeus.
 * Staff see their own searches, Admin and SuperAdmin everyone's.
 */
class FlightFinderController extends Controller
{
    public function create(Request $request, SerpApiKeys $keys)
    {
        $user = $request->user();
        $from = $request->filled('from') ? FlightSearch::visibleTo($user)->find((int) $request->input('from')) : null;

        return view('admin.flight_finder.create', [
            'form'        => $this->formValues($request, $from ? $from->params : null),
            'recent'      => FlightSearch::visibleTo($user)->with('user')->latest('id')->limit(5)->get(),
            'today'       => today()->toDateString(),
            'keysSet'     => $keys->any(),
            'canSettings' => Access::allows($user, 'module.flight_finder_settings'),
        ]);
    }

    public function store(FlightSearchRequest $request, SerpApiKeys $keys)
    {
        if (!$keys->any()) {
            return back()->withInput()->withErrors(['origin' => 'Searches need a SerpApi key, and none is set up yet. An admin adds it on Flight Finder → Settings.']);
        }

        return redirect()->route('flight_finder.show', $this->start($request->searchParams(), $request->user()));
    }

    public function show(Request $request, FlightSearch $search)
    {
        abort_unless($search->isVisibleTo($request->user()), 404);
        SearchRunner::failIfStale($search);

        return view('admin.flight_finder.show', [
            'search'      => $search,
            'params'      => new SearchParams($search->params ?? []),
            'r'           => $search->results ?? [],
            'canSettings' => Access::allows($request->user(), 'module.flight_finder_settings'),
        ]);
    }

    /**
     * Run the search now, in this request (the results page sends it once, then polls status). The search keeps
     * running when the browser leaves the page; a second call while it runs only answers its status.
     */
    public function run(Request $request, FlightSearch $search, SearchRunner $runner)
    {
        abort_unless($search->isVisibleTo($request->user()), 404);

        if ($runner->claim($search)) {
            ignore_user_abort(true);
            @set_time_limit((int) config('flight_search.run.time_limit', 300));
            $runner->run($search);
            $search->refresh();
        } else {
            SearchRunner::failIfStale($search);
        }

        return response()->json($this->statusPayload($search));
    }

    /** Progress for the results page (polled while the search runs). */
    public function status(Request $request, FlightSearch $search)
    {
        abort_unless($search->isVisibleTo($request->user()), 404);
        SearchRunner::failIfStale($search);

        return response()->json($this->statusPayload($search));
    }

    /** SerpApi searches left on each key (counts only), for the search form. */
    public function quota(SerpApiClient $serp)
    {
        if (!$serp->configured()) {
            return response()->json(['configured' => false, 'keys' => []]);
        }
        $data = $serp->cachedAccounts();

        $keys = [];
        foreach ($data['accounts'] as $name => $info) {
            $keys[] = ['name' => $name, 'label' => SerpApiKeys::LABELS[$name] ?? $name] + array_intersect_key($info,
                array_flip(['ok', 'invalid', 'searches_left', 'per_month', 'hour_left', 'per_hour']));
        }

        return response()->json(['configured' => true, 'keys' => $keys, 'checked_at' => $data['checked_at']]);
    }

    public function history(Request $request)
    {
        $user = $request->user();
        $searches = FlightSearch::visibleTo($user)->with('user')->latest('id')->paginate(25);

        return view('admin.flight_finder.history', [
            'searches' => $searches,
            'seesAll'  => Access::seesAllBookings($user),
        ]);
    }

    /** Run a saved search again with the same parameters (checked again: its dates may be in the past now). */
    public function again(Request $request, FlightSearch $search)
    {
        abort_unless($search->isVisibleTo($request->user()), 404);

        try {
            $params = FlightSearchRequest::validateInput($search->params ?? []);
        } catch (ValidationException $e) {
            return redirect()->route('flight_finder.create', ['from' => $search->id])
                ->withErrors($e->errors())
                ->with('again_failed', true);
        }

        return redirect()->route('flight_finder.show', $this->start($params, $request->user()));
    }

    /** Static airport list for the autocomplete (behind login, cached by the browser for a day). */
    public function airports()
    {
        return response()->file(resource_path('data/airports.json'), [
            'Content-Type'  => 'application/json; charset=UTF-8',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    private function statusPayload(FlightSearch $search): array
    {
        return [
            'status'   => $search->status,
            'done'     => (int) $search->progress_done,
            'total'    => (int) $search->progress_total,
            'note'     => $search->progress_note,
            'finished' => $search->isFinished(),
        ];
    }

    /**
     * Save the search (its results page then runs it), or reuse the results of an identical search of the last
     * hour (SerpApi would answer the same from its own 1-hour cache). A second click on the same search while it
     * still runs opens the running one.
     */
    private function start(array $params, User $user): FlightSearch
    {
        $hash = FlightSearch::hashParams($params);

        $running = FlightSearch::where('user_id', $user->id)->where('params_hash', $hash)
            ->whereIn('status', [FlightSearch::QUEUED, FlightSearch::RUNNING])
            ->where('created_at', '>=', now()->subMinutes((int) config('flight_search.cache_minutes', 60)))
            ->latest('id')->first();
        if ($running && !SearchRunner::failIfStale($running)) {
            return $running;
        }

        $p = new SearchParams($params);
        $search = FlightSearch::create([
            'user_id'       => $user->id,
            'trip_type'     => $p->tripType(),
            'summary'       => mb_substr($p->summary(), 0, 250),
            'params'        => $params,
            'params_hash'   => $hash,
            'status'        => FlightSearch::QUEUED,
            'currency'      => $p->currency(),
            'progress_note' => 'Starting…',
        ]);

        $cached = Cache::get(FlightSearch::cacheKey($hash));
        if (is_array($cached)) {
            $search->forceFill([
                'status'         => FlightSearch::DONE,
                'results'        => $cached,
                'source'         => $cached['source'] ?? null,
                'cheapest_price' => $cached['cheapest']['price'] ?? null,
                'from_cache'     => true,
                'progress_note'  => 'Same search less than ' . config('flight_search.cache_minutes', 60) . ' minutes ago: results reused',
                'started_at'     => now(),
                'finished_at'    => now(),
            ])->save();
        }

        return $search;
    }

    /** Form values: what was just typed (after an error), else the search to repeat, else the defaults. */
    private function formValues(Request $request, ?array $from): array
    {
        $defaults = config('flight_search.defaults');
        $values = [
            'trip_type'        => $defaults['trip_type'],
            'origin'           => '',
            'destination'      => '',
            'nearby'           => false,
            'origin_extra'     => [],
            'destination_extra' => [],
            'outbound_dates'   => [],
            'return_dates'     => [],
            'min_stay'         => null,
            'max_stay'         => null,
            'legs'             => [
                ['origin' => '', 'destination' => '', 'dates' => [], 'time_from' => null, 'time_to' => null, 'max_hours' => null],
                ['origin' => '', 'destination' => '', 'dates' => [], 'time_from' => null, 'time_to' => null, 'max_hours' => null],
            ],
            'leg_min_gap'      => $defaults['leg_min_gap'],
            'leg_max_gap'      => $defaults['leg_max_gap'],
            'adults'           => $defaults['adults'],
            'children'         => 0,
            'infants_lap'      => 0,
            'infants_seat'     => 0,
            'cabin'            => $defaults['cabin'],
            'stops'            => $defaults['stops'],
            'currency'         => config('flight_search.currency'),
            'include_airlines' => [],
            'exclude_airlines' => [],
            'alliances'        => [],
            'layover_min'      => $defaults['layover_min'],
            'layover_max'      => $defaults['layover_max'],
            'out_time_from'    => null,
            'out_time_to'      => null,
            'ret_time_from'    => null,
            'ret_time_to'      => null,
            'out_max_hours'    => null,
            'ret_max_hours'    => null,
        ];

        $old = $request->old();
        $source = is_array($old) && $old ? FlightSearchRequest::prepareInput($old) : $from;
        foreach ((array) $source as $key => $value) {
            if (array_key_exists($key, $values) && !($key === 'legs' && empty($value))) {
                $values[$key] = $value;
            }
        }

        return $values;
    }
}
