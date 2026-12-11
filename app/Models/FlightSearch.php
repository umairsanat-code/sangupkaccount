<?php

namespace App\Models;

use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One Cheapest Flight Finder search: its parameters (the form input, normalised by FlightSearchRequest),
 * progress while it runs (SearchRunner, inside the request the results page sends), and the results (JSON).
 * Staff see their own searches, Admin and SuperAdmin see everyone's (same rule as the bookings,
 * Access::seesAllBookings).
 */
class FlightSearch extends Model
{
    public const QUEUED = 'queued';     // saved, starts when its results page asks the server to run it
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';

    public const TRIP_TYPES = [
        'round_trip' => 'Round trip',
        'one_way'    => 'One way',
        'multi_city' => 'Multi-city',
    ];

    protected $fillable = [
        'user_id', 'trip_type', 'summary', 'params', 'params_hash', 'status', 'progress_done', 'progress_total',
        'progress_note', 'source', 'cheapest_price', 'currency', 'results', 'error', 'from_cache', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'params'         => 'array',
        'results'        => 'array',
        'from_cache'     => 'boolean',
        'cheapest_price' => 'float',
        'started_at'     => 'datetime',
        'finished_at'    => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (!Access::seesAllBookings($user)) {
            $query->where('user_id', $user ? $user->id : 0);
        }

        return $query;
    }

    public function isVisibleTo(?User $user): bool
    {
        return Access::seesAllBookings($user) || ($user && (int) $this->user_id === (int) $user->id);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::DONE, self::FAILED], true);
    }

    public function tripLabel(): string
    {
        return self::TRIP_TYPES[$this->trip_type] ?? $this->trip_type;
    }

    /**
     * The status as the lists show it. A search that can no longer start or finish says so; it is marked failed
     * when its page is opened (SearchRunner::failIfStale, same time limits).
     */
    public function statusLabel(): string
    {
        if ($this->status === self::QUEUED) {
            $startBy = now()->subMinutes((int) config('flight_search.run.start_within_minutes', 60));

            return $this->created_at && $this->created_at->lt($startBy) ? 'Not started' : 'Starting';
        }
        if ($this->status === self::RUNNING) {
            $movedBy = now()->subSeconds((int) config('flight_search.run.stale_seconds', 300));

            return $this->updated_at && $this->updated_at->lt($movedBy) ? 'Stopped' : 'Running';
        }

        return ucfirst((string) $this->status);
    }

    /** Same parameters (and Google Flights country) = same hash, whatever the order of the keys. */
    public static function hashParams(array $params): string
    {
        $sorted = self::sortKeys($params);

        return sha1(json_encode([$sorted, 'serpapi', config('flight_search.country')]));
    }

    public static function cacheKey(string $hash): string
    {
        return 'flight_finder:results:' . $hash;
    }

    private static function sortKeys(array $value): array
    {
        if (array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortKeys($item);
            }
        }

        return $value;
    }
}
