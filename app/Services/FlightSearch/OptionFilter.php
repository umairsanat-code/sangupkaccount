<?php

namespace App\Services\FlightSearch;

/**
 * Checks Phase B flight options against the search filters once more, after the source has answered:
 * stops, layover limits, departure window and maximum travel time per direction/leg, included and
 * excluded airlines. Options that break one are dropped.
 */
class OptionFilter
{
    /**
     * @param  array  $options  each with directions[] (duration, stops, layovers[], legs[])
     */
    public function apply(array $options, SearchParams $params): array
    {
        $limits = $params->directionLimits();
        $filters = $params->filters();
        $maxStops = $params->maxStops();

        return array_values(array_filter($options, function (array $option) use ($limits, $filters, $maxStops) {
            foreach ((array) ($option['directions'] ?? []) as $index => $direction) {
                if (!$this->directionOk($direction, $limits[$index] ?? ['times' => null, 'max_minutes' => null], $filters, $maxStops)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** Does one direction (outbound, return or a multi-city leg) pass every filter? */
    public function directionOk(array $direction, array $limit, array $filters, ?int $maxStops): bool
    {
        $stops = $direction['stops'] ?? null;
        if ($maxStops !== null && $stops !== null && $stops > $maxStops) {
            return false;
        }

        foreach ((array) ($direction['layovers'] ?? []) as $layover) {
            $minutes = $layover['minutes'] ?? null;
            if ($minutes === null) {
                continue;
            }
            if ($filters['layover_min'] !== null && $minutes < $filters['layover_min']) {
                return false;
            }
            if ($filters['layover_max'] !== null && $minutes > $filters['layover_max']) {
                return false;
            }
        }

        if ($limit['max_minutes'] !== null && isset($direction['duration']) && $direction['duration'] > $limit['max_minutes']) {
            return false;
        }

        $legs = (array) ($direction['legs'] ?? []);
        if ($limit['times'] !== null && $legs && !empty($legs[0]['departure'])) {
            $hour = (int) substr((string) $legs[0]['departure'], 11, 2);
            if ($hour < $limit['times'][0] || $hour > $limit['times'][1]) {
                return false;
            }
        }

        $airlines = array_filter(array_column($legs, 'airline'), 'strlen');
        if ($filters['exclude_airlines'] && array_intersect($airlines, $filters['exclude_airlines'])) {
            return false;
        }
        // Include list without an alliance: every flight must be one of the chosen airlines (alliance members
        // aren't known here, so with an alliance the source's own filter is trusted).
        if ($filters['airlines'] && !$filters['alliances'] && $airlines && array_diff($airlines, $filters['airlines'])) {
            return false;
        }

        return true;
    }
}
