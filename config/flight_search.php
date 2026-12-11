<?php

/*
|--------------------------------------------------------------------------
| Cheapest Flight Finder
|--------------------------------------------------------------------------
| Defaults and limits of the flight search module (/flight-finder). Staff can change the values below;
| after a change on a server that caches its config, run `php artisan config:clear`.
| Full guide: CHEAPEST_FLIGHT_FINDER.md
*/

return [

    // Google Flights point of sale and language (prices can differ slightly by country).
    'country'  => env('FLIGHT_COUNTRY', 'ES'),
    'language' => 'en',

    'currency'   => env('FLIGHT_CURRENCY', 'EUR'),
    'currencies' => ['EUR', 'USD', 'GBP', 'PKR', 'AED', 'SAR'],

    // Values the search form starts with.
    'defaults' => [
        'trip_type'    => 'round_trip',   // round_trip | one_way | multi_city
        'cabin'        => 'economy',      // economy | premium_economy | business | first
        'stops'        => 'max1',         // any | nonstop | max1 | max2
        'layover_min'  => 60,             // minutes
        'layover_max'  => 540,            // minutes (9 hours)
        'leg_min_gap'  => 0,              // multi-city: days between legs
        'leg_max_gap'  => 30,
        'adults'       => 1,
    ],

    'limits' => [
        'max_dates'      => 31,   // outbound dates, and return dates (round trip / one way)
        'max_leg_dates'  => 14,   // dates per multi-city leg
        'min_legs'       => 2,
        'max_legs'       => 4,
        'max_nearby'     => 2,    // extra airports per side ("also search nearby airports")
        'max_searches'   => 200,  // date pairs × airport combinations, or multi-city date combinations
        'max_passengers' => 9,
        'max_stay_days'  => 365,
        'max_gap_days'   => 365,
    ],

    // Phase B: every passenger and filter, for the cheapest dates of Phase A (Google's price calendar).
    // Each checked date pair / combination is one SerpApi search.
    'phase_b' => [
        'top_pairs'      => 3,   // round trip / one way: cheapest date pairs (or dates) checked with their flights
        'top_multi_city' => 3,   // multi-city: cheapest date combinations priced as one trip
        'max_options'    => 15,  // flight options kept per date pair
    ],

    // "Best" = price + per_stop × stops + per_extra_hour × hours slower than the fastest option (search currency).
    'scoring' => [
        'per_stop'       => 25,
        'per_extra_hour' => 5,
    ],

    'results' => [
        'top'                  => 10,  // rows in the ranked table
        'rows_per_dates'       => 3,   // at most this many flight options of the same dates in the table
        'grid_highlight_pct'   => 10,  // price grid: also highlight cells within this % of the cheapest
    ],

    // Identical searches (same parameters) reuse the results for this many minutes.
    'cache_minutes' => 60,

    // SerpApi (Google Flights). The API keys are not here: an admin sets the main key and a backup key on
    // Flight Finder → Settings (stored encrypted). Searches use the main key and switch to the backup key when
    // SerpApi refuses the main one (no searches left this month, hourly limit reached, invalid key).
    // Free plan: 250 searches a month and 50 an hour per key; the same search again within 1 hour is free.
    'serpapi' => [
        'base_url'          => 'https://serpapi.com',
        'timeout'           => 45,    // seconds per search
        'retries'           => 1,     // after a connection or server error
        'retry_pause_ms'    => 1000,
        'concurrency'       => 8,     // searches sent at the same time
        'calendar_max_days' => 60,    // longest date range asked in one price-calendar search
        // Round trips: Google prices "trips of N days" only up to about this many days (checked December 2026),
        // so longer trips are priced per outbound date (fixed_outbound_date) instead. 0 = never per trip length.
        'calendar_trip_days' => 23,
        // Searches without a price-calendar step (small searches, or when the calendar shows no price) check
        // at most this many date pairs / combinations, one SerpApi search each.
        'max_direct_checks' => 12,
    ],

    // Searches run in the web request that starts them (no queue, no worker): the results page asks the server
    // to run the search and shows its progress meanwhile.
    'run' => [
        'time_limit'    => 300,   // seconds a search may take (PHP time limit of that request)
        // A running search whose progress has not moved for this long is marked as stopped (the server ended
        // the request, e.g. a restart). A search saves its progress after every group of SerpApi answers.
        'stale_seconds' => 300,
        // A search starts when its results page opens. One saved but never started (the page was closed at
        // once) is not run after this long: its dates may have passed.
        'start_within_minutes' => 60,
    ],

    // Labels shown in the form.
    'cabins' => [
        'economy'         => 'Economy',
        'premium_economy' => 'Premium Economy',
        'business'        => 'Business',
        'first'           => 'First',
    ],
    'stops_options' => [
        'any'     => 'Any number of stops',
        'nonstop' => 'Non-stop only',
        'max1'    => '1 stop or fewer',
        'max2'    => '2 stops or fewer',
    ],
    'alliances' => [
        'STAR_ALLIANCE' => 'Star Alliance',
        'ONEWORLD'      => 'oneworld',
        'SKYTEAM'       => 'SkyTeam',
    ],
];
