<?php

namespace App\Http\Requests\Admin;

use App\Models\FlightSearch;
use App\Services\FlightSearch\MultiCityBuilder;
use App\Services\FlightSearch\PairBuilder;
use App\Services\FlightSearch\SearchParams;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Cheapest Flight Finder search form. The same rules check a saved search again before "Run again"
 * (validateInput), because its dates may be in the past by then.
 *
 * Limits and defaults come from config/flight_search.php.
 */
class FlightSearchRequest extends FormRequest
{
    private const IATA = 'regex:/^[A-Z]{3}$/';
    private const AIRLINE = 'regex:/^[A-Z0-9]{2}$/';

    public function authorize()
    {
        return true; // the `access` middleware already checked the module permission
    }

    protected function prepareForValidation()
    {
        $this->replace(static::prepareInput($this->all()));
    }

    public function rules()
    {
        return static::ruleSet($this->all());
    }

    public function messages()
    {
        return static::messageSet();
    }

    public function attributes()
    {
        return static::attributeSet();
    }

    public function withValidator($validator)
    {
        $validator->after(function (Validator $validator) {
            static::crossCheck($validator, $this->all());
        });
    }

    /** The validated search, normalised: what flight_searches.params stores and the services read. */
    public function searchParams(): array
    {
        return static::normalize($this->all());
    }

    /**
     * Validate a saved search again (Run again) with the same rules.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public static function validateInput(array $input): array
    {
        $data = static::prepareInput($input);
        $validator = ValidatorFactory::make($data, static::ruleSet($data), static::messageSet(), static::attributeSet());
        $validator->after(function (Validator $validator) use ($data) {
            static::crossCheck($validator, $data);
        });
        $validator->validate();

        return static::normalize($data);
    }

    /** Trim and upper-case the codes, turn lists into arrays, keep only the fields of the chosen trip type. */
    public static function prepareInput(array $in): array
    {
        $defaults = config('flight_search.defaults');
        $int = function ($value) {
            if ($value === null || $value === '') {
                return null;
            }

            return is_numeric($value) ? (int) $value : $value;
        };
        $valueOr = function (string $key, $default) use ($in, $int) {
            return array_key_exists($key, $in) ? $int($in[$key]) : $default;
        };

        $tripType = $in['trip_type'] ?? $defaults['trip_type'];
        $data = [
            'trip_type'        => $tripType,
            'cabin'            => $in['cabin'] ?? $defaults['cabin'],
            'stops'            => $in['stops'] ?? $defaults['stops'],
            'currency'         => strtoupper(trim((string) ($in['currency'] ?? config('flight_search.currency')))),
            'adults'           => $valueOr('adults', $defaults['adults']),
            'children'         => $valueOr('children', 0) ?? 0,
            'infants_lap'      => $valueOr('infants_lap', 0) ?? 0,
            'infants_seat'     => $valueOr('infants_seat', 0) ?? 0,
            'include_airlines' => self::codes($in['include_airlines'] ?? []),
            'exclude_airlines' => self::codes($in['exclude_airlines'] ?? []),
            'alliances'        => array_values(array_unique(array_filter(array_map('strval', (array) ($in['alliances'] ?? [])), 'strlen'))),
            'layover_min'      => $valueOr('layover_min', $defaults['layover_min']),
            'layover_max'      => $valueOr('layover_max', $defaults['layover_max']),
        ];

        if ($tripType === 'multi_city') {
            $legs = [];
            foreach (array_values(array_filter((array) ($in['legs'] ?? []), 'is_array')) as $leg) {
                $legs[] = [
                    'origin'      => self::code($leg['origin'] ?? null),
                    'destination' => self::code($leg['destination'] ?? null),
                    'dates'       => self::dates($leg['dates'] ?? []),
                    'time_from'   => $int($leg['time_from'] ?? null),
                    'time_to'     => $int($leg['time_to'] ?? null),
                    'max_hours'   => $int($leg['max_hours'] ?? null),
                ];
            }
            $data['legs'] = $legs;
            $data['leg_min_gap'] = $valueOr('leg_min_gap', $defaults['leg_min_gap']) ?? 0;
            $data['leg_max_gap'] = $valueOr('leg_max_gap', $defaults['leg_max_gap']) ?? config('flight_search.limits.max_gap_days');

            return $data;
        }

        $nearby = filter_var($in['nearby'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $data += [
            'origin'            => self::code($in['origin'] ?? null),
            'destination'       => self::code($in['destination'] ?? null),
            'nearby'            => $nearby,
            'origin_extra'      => $nearby ? self::codes($in['origin_extra'] ?? []) : [],
            'destination_extra' => $nearby ? self::codes($in['destination_extra'] ?? []) : [],
            'outbound_dates'    => self::dates($in['outbound_dates'] ?? []),
            'out_time_from'     => $int($in['out_time_from'] ?? null),
            'out_time_to'       => $int($in['out_time_to'] ?? null),
            'out_max_hours'     => $int($in['out_max_hours'] ?? null),
        ];
        if ($tripType === 'round_trip') {
            $data += [
                'return_dates'  => self::dates($in['return_dates'] ?? []),
                'min_stay'      => $int($in['min_stay'] ?? null),
                'max_stay'      => $int($in['max_stay'] ?? null),
                'ret_time_from' => $int($in['ret_time_from'] ?? null),
                'ret_time_to'   => $int($in['ret_time_to'] ?? null),
                'ret_max_hours' => $int($in['ret_max_hours'] ?? null),
            ];
        }

        return $data;
    }

    public static function ruleSet(array $data): array
    {
        $limits = config('flight_search.limits');
        $date = ['required', 'date_format:Y-m-d', 'after_or_equal:today'];
        $hour = ['nullable', 'integer', 'between:0,23'];
        $hours = ['nullable', 'integer', 'between:1,99'];

        $rules = [
            'trip_type'          => ['required', Rule::in(array_keys(FlightSearch::TRIP_TYPES))],
            'cabin'              => ['required', Rule::in(array_keys(config('flight_search.cabins')))],
            'stops'              => ['required', Rule::in(array_keys(config('flight_search.stops_options')))],
            'currency'           => ['required', Rule::in(config('flight_search.currencies'))],
            'adults'             => ['required', 'integer', 'between:1,' . $limits['max_passengers']],
            'children'           => ['integer', 'between:0,' . ($limits['max_passengers'] - 1)],
            'infants_lap'        => ['integer', 'between:0,' . ($limits['max_passengers'] - 1)],
            'infants_seat'       => ['integer', 'between:0,' . ($limits['max_passengers'] - 1)],
            'include_airlines'   => ['array', 'max:10'],
            'include_airlines.*' => [self::AIRLINE],
            'exclude_airlines'   => ['array', 'max:10'],
            'exclude_airlines.*' => [self::AIRLINE],
            'alliances'          => ['array'],
            'alliances.*'        => [Rule::in(array_keys(config('flight_search.alliances')))],
            'layover_min'        => ['nullable', 'integer', 'between:0,1440'],
            'layover_max'        => ['nullable', 'integer', 'between:1,2880'],
        ];

        if (($data['trip_type'] ?? null) === 'multi_city') {
            return $rules + [
                'legs'               => ['required', 'array', 'min:' . $limits['min_legs'], 'max:' . $limits['max_legs']],
                'legs.*.origin'      => ['required', self::IATA],
                'legs.*.destination' => ['required', self::IATA],
                'legs.*.dates'       => ['required', 'array', 'min:1', 'max:' . $limits['max_leg_dates']],
                'legs.*.dates.*'     => $date,
                'legs.*.time_from'   => $hour,
                'legs.*.time_to'     => $hour,
                'legs.*.max_hours'   => $hours,
                'leg_min_gap'        => ['nullable', 'integer', 'between:0,' . $limits['max_gap_days']],
                'leg_max_gap'        => ['nullable', 'integer', 'between:0,' . $limits['max_gap_days']],
            ];
        }

        $rules += [
            'origin'              => ['required', self::IATA],
            'destination'         => ['required', self::IATA, 'different:origin'],
            'nearby'              => ['boolean'],
            'origin_extra'        => ['array', 'max:' . $limits['max_nearby']],
            'origin_extra.*'      => [self::IATA, 'distinct'],
            'destination_extra'   => ['array', 'max:' . $limits['max_nearby']],
            'destination_extra.*' => [self::IATA, 'distinct'],
            'outbound_dates'      => ['required', 'array', 'min:1', 'max:' . $limits['max_dates']],
            'outbound_dates.*'    => $date,
            'out_time_from'       => $hour,
            'out_time_to'         => $hour,
            'out_max_hours'       => $hours,
        ];
        if (($data['trip_type'] ?? null) === 'round_trip') {
            $rules += [
                'return_dates'   => ['required', 'array', 'min:1', 'max:' . $limits['max_dates']],
                'return_dates.*' => $date,
                'min_stay'       => ['nullable', 'integer', 'between:0,' . $limits['max_stay_days']],
                'max_stay'       => ['nullable', 'integer', 'between:0,' . $limits['max_stay_days']],
                'ret_time_from'  => $hour,
                'ret_time_to'    => $hour,
                'ret_max_hours'  => $hours,
            ];
        }

        return $rules;
    }

    public static function messageSet(): array
    {
        return [
            'regex'                   => 'The :attribute must be a 3-letter IATA airport code.',
            'include_airlines.*.regex' => 'Airline codes are 2 letters/digits (e.g. IB, U2): ":input" is not one.',
            'exclude_airlines.*.regex' => 'Airline codes are 2 letters/digits (e.g. IB, U2): ":input" is not one.',
            'after_or_equal'          => 'The :attribute (:input) is in the past: pick today or a later date.',
            'date_format'             => 'The :attribute must be a date (YYYY-MM-DD).',
            'destination.different'   => 'The origin and destination must be different airports.',
            'outbound_dates.required' => 'Pick at least one outbound date.',
            'return_dates.required'   => 'Pick at least one return date.',
            'outbound_dates.max'      => 'Pick at most :max outbound dates.',
            'return_dates.max'        => 'Pick at most :max return dates.',
            'legs.*.dates.required'   => 'Pick at least one date for every leg.',
            'legs.*.dates.max'        => 'Pick at most :max dates per leg.',
            'legs.min'                => 'A multi-city trip has at least :min legs.',
            'legs.max'                => 'A multi-city trip has at most :max legs.',
            'origin_extra.max'        => 'Add at most :max nearby airports per side.',
            'destination_extra.max'   => 'Add at most :max nearby airports per side.',
        ];
    }

    public static function attributeSet(): array
    {
        return [
            'origin'              => 'origin airport',
            'destination'         => 'destination airport',
            'origin_extra.*'      => 'nearby origin airport',
            'destination_extra.*' => 'nearby destination airport',
            'outbound_dates.*'    => 'outbound date',
            'return_dates.*'      => 'return date',
            'legs.*.origin'       => 'leg origin airport',
            'legs.*.destination'  => 'leg destination airport',
            'legs.*.dates.*'      => 'leg date',
            'legs.*.max_hours'    => 'leg maximum travel time',
            'infants_lap'         => 'infants on lap',
            'infants_seat'        => 'infants in seat',
            'min_stay'            => 'minimum stay',
            'max_stay'            => 'maximum stay',
            'leg_min_gap'         => 'minimum days between legs',
            'leg_max_gap'         => 'maximum days between legs',
            'out_max_hours'       => 'outbound maximum travel time',
            'ret_max_hours'       => 'return maximum travel time',
        ];
    }

    /** Rules across fields: passengers, airline filters, ranges, leg order and the 200 cap. */
    public static function crossCheck(Validator $validator, array $data): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return; // fix the field errors first; the checks below need valid values
        }
        $errors = $validator->errors();
        $limits = config('flight_search.limits');
        $cap = (int) $limits['max_searches'];

        $total = $data['adults'] + $data['children'] + $data['infants_lap'] + $data['infants_seat'];
        if ($total < 1 || $total > $limits['max_passengers']) {
            $errors->add('adults', "Passengers in total must be 1 to {$limits['max_passengers']} (now {$total}).");
        }
        if ($data['infants_lap'] > $data['adults']) {
            $errors->add('infants_lap', 'Each infant on a lap needs an adult: at most ' . $data['adults'] . ' infant(s) on lap.');
        }
        if (($data['include_airlines'] || $data['alliances']) && $data['exclude_airlines']) {
            $errors->add('exclude_airlines', 'Use either airlines to include (or an alliance) or airlines to exclude, not both.');
        }
        if (array_intersect($data['include_airlines'], $data['exclude_airlines'])) {
            $errors->add('exclude_airlines', 'An airline can’t be included and excluded at the same time.');
        }
        if ($data['layover_min'] !== null && $data['layover_max'] !== null && $data['layover_min'] > $data['layover_max']) {
            $errors->add('layover_max', 'The longest layover must be at least the shortest layover.');
        }

        if ($data['trip_type'] === 'multi_city') {
            self::checkMultiCity($errors, $data, $cap);

            return;
        }

        foreach (['out' => 'outbound', 'ret' => 'return'] as $prefix => $label) {
            $from = $data[$prefix . '_time_from'] ?? null;
            $to = $data[$prefix . '_time_to'] ?? null;
            if ($from !== null && $to !== null && $from > $to) {
                $errors->add($prefix . '_time_to', "The {$label} departure window must end after it starts.");
            }
        }

        $origins = array_merge([$data['origin']], $data['origin_extra']);
        $destinations = array_merge([$data['destination']], $data['destination_extra']);
        if (in_array($data['origin'], $data['origin_extra'], true) || in_array($data['destination'], $data['destination_extra'], true)) {
            $errors->add('origin_extra', 'A nearby airport repeats the main airport of the same side.');
        }
        if (array_intersect($origins, $destinations)) {
            $errors->add('destination_extra', 'The same airport can’t be on both the origin and the destination side.');
        }
        $params = new SearchParams(static::normalize($data));
        $combinations = count($params->airportCombinations());
        $builder = new PairBuilder();

        if ($data['trip_type'] === 'round_trip') {
            if ($data['min_stay'] !== null && $data['max_stay'] !== null && $data['min_stay'] > $data['max_stay']) {
                $errors->add('max_stay', 'The maximum stay must be at least the minimum stay.');

                return;
            }
            $pairs = count($builder->pairs($data['outbound_dates'], $data['return_dates'], $data['min_stay'], $data['max_stay']));
            if ($pairs === 0) {
                $errors->add('return_dates', 'No outbound/return pair fits: every return date is before the outbound dates or outside the stay limits.');

                return;
            }
            $searches = $builder->countSearches($pairs, $combinations);
            if ($searches > $cap) {
                $errors->add('outbound_dates', "This search has {$pairs} date pairs × {$combinations} airport combination(s) = {$searches} searches; the limit is {$cap}. Remove some dates, set a min/max stay or fewer nearby airports.");
            }

            return;
        }

        $searches = $builder->countSearches(count($data['outbound_dates']), $combinations);
        if ($searches > $cap) {
            $errors->add('outbound_dates', 'This search has ' . count($data['outbound_dates']) . " dates × {$combinations} airport combination(s) = {$searches} searches; the limit is {$cap}. Remove some dates or nearby airports.");
        }
    }

    private static function checkMultiCity($errors, array $data, int $cap): void
    {
        $legs = $data['legs'];
        foreach ($legs as $i => $leg) {
            $n = $i + 1;
            if ($leg['origin'] === $leg['destination']) {
                $errors->add("legs.{$i}.destination", "Leg {$n}: origin and destination must be different airports.");
            }
            if ($leg['time_from'] !== null && $leg['time_to'] !== null && $leg['time_from'] > $leg['time_to']) {
                $errors->add("legs.{$i}.time_to", "Leg {$n}: the departure window must end after it starts.");
            }
            if ($i > 0 && $legs[$i - 1]['dates']) {
                $first = min($legs[$i - 1]['dates']);
                foreach ($leg['dates'] as $date) {
                    if ($date < $first) {
                        $errors->add("legs.{$i}.dates", "Leg {$n}: " . self::show($date) . " is before the first date of leg {$i} (" . self::show($first) . '). Each leg must be on or after the previous one.');
                        break;
                    }
                }
            }
        }
        if ($data['leg_min_gap'] > $data['leg_max_gap']) {
            $errors->add('leg_max_gap', 'The maximum days between legs must be at least the minimum.');
        }
        if ($errors->isNotEmpty()) {
            return;
        }

        $count = (new MultiCityBuilder())->count(array_column($legs, 'dates'), $data['leg_min_gap'], $data['leg_max_gap']);
        if ($count === 0) {
            $errors->add('legs', "No date combination keeps the legs in order with {$data['leg_min_gap']}–{$data['leg_max_gap']} days between legs. Change the dates or the days between legs.");
        } elseif ($count > $cap) {
            $errors->add('legs', "This search has {$count} date combinations; the limit is {$cap}. Remove some dates or narrow the days between legs.");
        }
    }

    /** The full parameter set with every key, as stored with the search. */
    public static function normalize(array $data): array
    {
        $params = [
            'trip_type'        => $data['trip_type'],
            'origin'           => null,
            'destination'      => null,
            'nearby'           => false,
            'origin_extra'     => [],
            'destination_extra' => [],
            'outbound_dates'   => [],
            'return_dates'     => [],
            'min_stay'         => null,
            'max_stay'         => null,
            'legs'             => [],
            'leg_min_gap'      => null,
            'leg_max_gap'      => null,
            'adults'           => (int) $data['adults'],
            'children'         => (int) ($data['children'] ?? 0),
            'infants_lap'      => (int) ($data['infants_lap'] ?? 0),
            'infants_seat'     => (int) ($data['infants_seat'] ?? 0),
            'cabin'            => $data['cabin'],
            'stops'            => $data['stops'],
            'currency'         => $data['currency'],
            'include_airlines' => array_values($data['include_airlines'] ?? []),
            'exclude_airlines' => array_values($data['exclude_airlines'] ?? []),
            'alliances'        => array_values($data['alliances'] ?? []),
            'layover_min'      => $data['layover_min'] ?? null,
            'layover_max'      => $data['layover_max'] ?? null,
            'out_time_from'    => null,
            'out_time_to'      => null,
            'ret_time_from'    => null,
            'ret_time_to'      => null,
            'out_max_hours'    => null,
            'ret_max_hours'    => null,
        ];

        foreach (array_keys($params) as $key) {
            if (array_key_exists($key, $data) && !in_array($key, ['adults', 'children', 'infants_lap', 'infants_seat'], true)) {
                $params[$key] = $data[$key];
            }
        }
        $params['nearby'] = (bool) $params['nearby'] && ($params['origin_extra'] || $params['destination_extra']);

        return $params;
    }

    private static function code($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = strtoupper(trim((string) $value));

        return $value === '' ? null : $value;
    }

    /** "IB, ba  U2" or ['IB', 'BA'] → ['IB', 'BA', 'U2'] */
    private static function codes($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,;]+/', $value);
        }
        $codes = [];
        foreach ((array) $value as $item) {
            $code = self::code($item);
            if ($code !== null) {
                $codes[] = $code;
            }
        }

        return array_values(array_unique($codes));
    }

    /** List or comma-separated string of dates → unique, sorted. */
    private static function dates($value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        return PairBuilder::sortedDates(array_map(function ($date) {
            return is_scalar($date) ? trim((string) $date) : '';
        }, (array) $value));
    }

    private static function show(string $date): string
    {
        return Carbon::createFromFormat('!Y-m-d', $date)->format('d M Y');
    }
}
