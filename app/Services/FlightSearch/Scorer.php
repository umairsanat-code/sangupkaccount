<?php

namespace App\Services\FlightSearch;

/**
 * "Cheapest" = lowest total price. "Best" = lowest score, where
 *   score = price + per_stop × stops + per_extra_hour × hours slower than the fastest option
 * (weights in config/flight_search.php → scoring, in the search currency).
 * Options need price, stops and duration (minutes); options without them get no score.
 */
class Scorer
{
    /** @var float */
    private $perStop;
    /** @var float */
    private $perExtraHour;

    public function __construct(?float $perStop = null, ?float $perExtraHour = null)
    {
        $this->perStop = $perStop ?? (float) config('flight_search.scoring.per_stop', 25);
        $this->perExtraHour = $perExtraHour ?? (float) config('flight_search.scoring.per_extra_hour', 5);
    }

    /**
     * Adds score and extra_hours to every option that can be scored (keys are kept).
     */
    public function score(array $options): array
    {
        $durations = [];
        foreach ($options as $option) {
            if (self::scorable($option)) {
                $durations[] = (int) $option['duration'];
            }
        }
        $fastest = $durations ? min($durations) : null;

        foreach ($options as $key => $option) {
            if ($fastest === null || !self::scorable($option)) {
                $options[$key]['score'] = null;
                $options[$key]['extra_hours'] = null;
                continue;
            }
            $extraHours = max(0, (int) $option['duration'] - $fastest) / 60;
            $options[$key]['extra_hours'] = round($extraHours, 2);
            $options[$key]['score'] = round((float) $option['price'] + $this->perStop * (int) $option['stops'] + $this->perExtraHour * $extraHours, 2);
        }

        return $options;
    }

    /** Lowest price; on a tie the lower score, then the shorter trip. */
    public function cheapest(array $options): ?array
    {
        $priced = array_filter($options, function ($option) {
            return isset($option['price']) && is_numeric($option['price']);
        });
        if (!$priced) {
            return null;
        }
        usort($priced, function ($a, $b) {
            return [(float) $a['price'], $a['score'] ?? INF, $a['duration'] ?? PHP_INT_MAX]
                <=> [(float) $b['price'], $b['score'] ?? INF, $b['duration'] ?? PHP_INT_MAX];
        });

        return $priced[0];
    }

    /** Lowest score; on a tie the lower price. */
    public function best(array $options): ?array
    {
        $scored = array_filter($options, function ($option) {
            return isset($option['score']) && $option['score'] !== null;
        });
        if (!$scored) {
            return null;
        }
        usort($scored, function ($a, $b) {
            return [(float) $a['score'], (float) $a['price']] <=> [(float) $b['score'], (float) $b['price']];
        });

        return $scored[0];
    }

    private static function scorable(array $option): bool
    {
        return isset($option['price'], $option['stops'], $option['duration'])
            && is_numeric($option['price']) && is_numeric($option['stops']) && is_numeric($option['duration']);
    }
}
