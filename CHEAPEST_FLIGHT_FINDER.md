# Cheapest Flight Finder

Agents enter a route (round trip, one way or multi-city), the passengers and **several possible dates**. The module
searches the date combinations on Google Flights and shows the **cheapest** and the **best** option, a ranked top 10
and (round trip) a price grid. It never books: agents re-verify the price and book in Amadeus ("Copy for Amadeus"
gives the dates, flight numbers, cabin and passengers as plain text).

Prices come from Google Flights through **SerpApi** (serpapi.com). There is no AI/LLM, no Python, no queue and no cron
job. Running cost: €0 on SerpApi's free plan: 250 searches a month and 50 an hour per account. One flight search
usually uses 3–10 SerpApi searches, so one key covers about 25–80 flight searches a month. An admin can add a
**backup key** (a second SerpApi account) that searches switch to when the main key runs out.

- Menu: **Cheapest Flight Finder** (permission `module.flight_finder`; Admin and Staff have it at first). Staff see
  their own searches, Admin and SuperAdmin everyone's.
- Keys page: permission `module.flight_finder_settings` (Admin at first; the SuperAdmin has every permission and can
  give it to other roles on Roles & permissions).
- Pages: `/flight-finder` (search form), `/flight-finder/{id}` (progress + results), `/flight-finder/history`,
  `/flight-finder/settings` (SerpApi keys).

## Install on the server

1. **Code and database.** Deploy the code, then either `php artisan migrate --force` or, without a terminal, run
   [`database/sql/2026-12-04_cheapest_flight_finder.sql`](database/sql/2026-12-04_cheapest_flight_finder.sql) in
   phpMyAdmin (back up first; it is safe to run again; its last result must show "yes" and 3 of 3). It creates the
   `flight_searches` table and the two permissions. It needs the 2026-12-01 update first (the roles, and the
   `app_settings` table that keeps the keys). Then clear the cache (`/config-clear` as SuperAdmin, or
   `php artisan optimize:clear`).
2. **SerpApi keys.** Sign up at serpapi.com (free plan) and copy *Your Private API Key* from
   serpapi.com/manage-api-key. Sign in as Admin or SuperAdmin → **Cheapest Flight Finder → Settings**: paste it as the
   **main key**, optionally the key of a second SerpApi account as the **backup key**, and click **Save keys**. The page
   then shows each key's searches left. The keys are stored encrypted with the app's `APP_KEY` and afterwards shown
   only as "ends in 1a2b". Never put them in the env file or in git.
3. **Long requests.** A search runs inside the request its results page sends (`POST /flight-finder/{id}/run`):
   usually 10–40 seconds, at most 300 (`run.time_limit`), while the page shows the progress.
   - LiteSpeed (most cPanel hosts): `.htaccess` has a rule that lets this request finish when the agent leaves the
     page (`noabort`, `noconntimeout`). Keep it when `.htaccess` is replaced.
   - Apache with PHP-FPM: nothing to do (the code calls `ignore_user_abort` and `set_time_limit`).
   - If searches end with "The search stopped before it finished", the host cuts long requests: set
     `max_execution_time` to 300 in cPanel → *MultiPHP INI Editor*.
   - The server must reach `https://serpapi.com` (outgoing HTTPS, normal on cPanel).
4. `php artisan config:clear` after changing the env file or `config/flight_search.php`.

## Settings

Env file (also in `.env.example`):

| Variable | Default | What |
|---|---|---|
| `FLIGHT_CURRENCY` | `EUR` | currency selected in the form at first |
| `FLIGHT_COUNTRY` | `ES` | Google Flights point of sale |

The SerpApi keys are set on Flight Finder → Settings, not in the env file. Everything else (form defaults, limits
such as 31 dates and the 200-search cap, Phase B sizes, the "best" weights €25 per stop and €5 per extra hour, cache
time, SerpApi timeout and parallel requests, run time limits) is in [`config/flight_search.php`](config/flight_search.php)
with a comment on each value.

### The keys page

- **Main key:** every search uses it first. **Backup key:** searches switch to it by themselves when SerpApi refuses
  the main key (no searches left this month, hourly limit reached, invalid or disabled key). The rest of that search
  uses the backup key, and the results page says so.
- An empty field keeps the saved key; tick *Remove the saved … key* to remove one. The same key twice is refused.
- *Searches left* shows each key's searches left this month and this hour (a free check: it uses no search).
- If the app's `APP_KEY` changes (for example on a new server), the saved keys can't be read and show "not set": add
  them again.

## How a search works

**Searches left first.** A free SerpApi call reads each key's searches left. A key with none left (this month or this
hour), or one SerpApi refuses, is skipped from the start. The search plans within what the usable keys have left
(per key, the monthly or the hourly number, whichever is lower): it checks fewer date pairs when few are left, or
stops with "Not enough SerpApi searches left: this search needs at least N and the keys have M left". The form shows
the estimate before searching ("≈ N SerpApi searches · M left").

Round trip / one way
- **Phase A** (adults only): Google's price calendar. Round trip: one search per outbound date (it prices the return
  dates within the stay limits), or one per trip length when that needs fewer searches and every stay is 23 days or
  less (Google prices "trips of N days" only up to about that). One way: one search per 60 days of dates. Each
  airport combination (nearby airports) has its own searches. The cabin, stops, airline and departure-time filters
  apply here; the layover and travel-time limits are checked in Phase B.
- **Phase B**: the 3 cheapest date pairs (or dates) with every passenger and filter: one flight search each, which
  gives the real flights and the round-trip price.
- **Return flights** (round trip): of the cheapest and of the best option, one search each (`departure_token`).
- **Small searches** skip Phase A: when checking every date pair costs no more (and there are at most 12), every pair
  is checked directly. When the calendar shows no price at all (Google shows none for some long stays), up to 12
  pairs spread over the dates are checked one by one instead.
- The price grid shows the Phase A prices: with children or infants these are the adults' fare (the caption says so).

Multi-city
- **Phase A** (adults only): a one-way price calendar per leg; every combination that keeps the legs in order and
  within the min/max days between legs (at most 200), ranked by the sum of the leg prices.
- **Phase B**: the 3 cheapest combinations priced as one multi-city trip with the real passengers and filters, then
  the later legs' flights of the cheapest and the best option (`departure_token`). When no combination gets a
  multi-city price, the Phase A result is shown as "Estimated (sum of one-ways)".

Cards: **Cheapest** = lowest price; **Best** = lowest price + €25 per stop + €5 per hour slower than the fastest option.

SerpApi searches used, for example:

| Search | SerpApi searches |
|---|---|
| Round trip, 5 outbound × 4 return dates (20 date pairs) | 5 calendar + 3 + 2 return flights = **10** (9 when the cheapest is also the best) |
| Round trip, 2 outbound × 1 return date | every pair directly: 2 + 2 return flights = **4** |
| One way, dates within 60 days | 1 calendar + 3 = **4** |
| Multi-city, 2 legs | 2 calendars + 3 + 2 second legs = **7** |

### Running (no queue)

- **Search** saves the search and opens its results page ("Starting…"). The page asks the server to run it
  (`POST /flight-finder/{id}/run`), checks the progress every second (`/status`) and shows the results by itself.
- The SerpApi requests of a step go out together (8 at a time), each with a 45 s timeout; a connection or server
  error is retried once.
- A search runs once: a reload or a second tab only follows its progress. Leaving the page does not stop it
  (see "Long requests"); open it later from History.
- A search saved but never started (its page was closed at once) starts when its page is opened, up to 60 minutes
  later. After that it is marked failed ("saved but never started"): click **Run again**.
- A running search whose progress has not moved for 5 minutes is marked failed ("stopped before it finished").
- The same search (same parameters) within 1 hour reuses the saved results and uses no SerpApi search.
- Errors are logged with the request parameters (`storage/logs/laravel.log`, lines with `[flight-finder]`). The keys
  are never logged and never shown in an error.
- Locally, `./dev.sh start` runs PHP's built-in server with 4 workers (`PHP_CLI_SERVER_WORKERS=4`), so the page can
  check the progress while its search runs. Local searches need the keys saved on the local Settings page, and they
  use the same SerpApi plan as the server.

## Files

| Part | File |
|---|---|
| Config | `config/flight_search.php` |
| Database | `database/migrations/2026_12_04_00000{2,3,4}_*.php`, `database/sql/2026-12-04_cheapest_flight_finder.sql`; keys in `app_settings` |
| Model | `app/Models/FlightSearch.php` (keys: `app/Models/AppSetting.php`, encrypted) |
| Form rules | `app/Http/Requests/Admin/FlightSearchRequest.php` |
| Controllers / routes | `app/Http/Controllers/Admin/FlightFinderController.php`, `FlightFinderSettingsController.php`, `routes/web.php` (`flight_finder.*`) |
| Services | `app/Services/FlightSearch/`: `CheapestFlightService` (the algorithm), `SearchRunner` (runs a search in its request), `SerpApiClient`, `SerpApiKeys`, `PairBuilder`, `MultiCityBuilder`, `Scorer`, `OptionFilter`, `AmadeusText`, `SearchParams` |
| Pages | `resources/views/admin/flight_finder/*.blade.php`, `public/js/flight-finder.js`, `public/css/flight-finder.css` |
| Airports | `resources/data/airports.json` (autocomplete + nearby-airport groups; any 3-letter code can still be typed) |
| Access | `app/Support/Access.php` (`module.flight_finder`, `module.flight_finder_settings`), sidebar |
| Server | `.htaccess` (LiteSpeed rule for `/flight-finder/{id}/run`), `dev.sh` (4 workers locally) |
| Tests | `tests/Unit/FlightSearch/*`, `tests/Feature/FlightFinderTest.php`, `tests/Support/FlightSearchFakes.php` |

## Troubleshooting

- **"No SerpApi key is set up yet":** an admin adds the keys on Flight Finder → Settings.
- **"No SerpApi key can search now (main key: …)":** "no searches left this month": add a backup key, or wait until
  the plan renews (SerpApi's billing cycle). "hourly search limit reached": try again later in the hour.
  "refused by SerpApi (invalid or disabled key)": copy the key again from serpapi.com/manage-api-key.
- **"Not enough SerpApi searches left …":** pick fewer dates or airports (the form shows the estimate), or add a key.
- **"The search stopped before it finished":** the server ended the request. Check the LiteSpeed rule in `.htaccess`
  and `max_execution_time` (see "Long requests"), then click Run again.
- **Locally the progress bar doesn't move until the end:** start the app with `./dev.sh start` (4 workers); a plain
  `php -S` answers one request at a time.
- **The keys show "not set" after a move:** `APP_KEY` changed; add the keys again.
- **"no price" for some dates:** Google has no fare for them (or none with the chosen cabin and filters).

## Tests

```bash
./dev.sh artisan test --filter=FlightSearch
./dev.sh artisan test --filter=FlightFinder
```

They fake SerpApi (`Http::fake`), so they run offline and use no search.
