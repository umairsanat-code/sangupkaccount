<?php

namespace Tests\Unit\FlightSearch;

use App\Services\FlightSearch\OptionFilter;
use App\Services\FlightSearch\SearchParams;
use Tests\Support\FlightSearchFakes;
use Tests\TestCase;

/** Phase B options are checked against every filter once more: stops, layovers, times, travel time, airlines. */
class OptionFilterTest extends TestCase
{
    use FlightSearchFakes;

    private function option(string $name, array ...$directions): array
    {
        return ['name' => $name, 'price' => 100, 'directions' => $directions];
    }

    private function names(array $options): array
    {
        return array_column($options, 'name');
    }

    public function test_options_breaking_a_filter_are_dropped(): void
    {
        $out = '2027-03-10';
        $ret = '2027-03-17';
        $params = new SearchParams($this->searchParams([
            'outbound_dates' => [$out], 'return_dates' => [$ret],
            'stops' => 'max1', 'layover_min' => 60, 'layover_max' => 240,
            'out_time_from' => 6, 'out_time_to' => 12, 'ret_max_hours' => 5,
            'exclude_airlines' => ['FR'],
        ]));

        $options = [
            $this->option('ok', $this->direction('MAD', 'LHR', $out, 1, 90), $this->direction('LHR', 'MAD', $ret, 0)),
            $this->option('two-stops', $this->direction('MAD', 'LHR', $out, 2, 90), $this->direction('LHR', 'MAD', $ret, 0)),
            $this->option('short-layover', $this->direction('MAD', 'LHR', $out, 1, 45), $this->direction('LHR', 'MAD', $ret, 0)),
            $this->option('long-layover', $this->direction('MAD', 'LHR', $out, 1, 300), $this->direction('LHR', 'MAD', $ret, 0)),
            $this->option('leaves-late', $this->direction('MAD', 'LHR', $out, 0, 90, 'IB', 18), $this->direction('LHR', 'MAD', $ret, 0)),
            $this->option('return-too-long', $this->direction('MAD', 'LHR', $out, 0), $this->direction('LHR', 'MAD', $ret, 1, 120)), // 6 h > 5 h
            $this->option('excluded-airline', $this->direction('MAD', 'LHR', $out, 0, 90, 'FR'), $this->direction('LHR', 'MAD', $ret, 0)),
        ];

        $this->assertSame(['ok'], $this->names((new OptionFilter())->apply($options, $params)));
    }

    public function test_include_list_and_alliances(): void
    {
        $date = '2027-03-10';
        $options = [
            $this->option('iberia', $this->direction('MAD', 'LHR', $date, 0, 90, 'IB')),
            $this->option('vueling', $this->direction('MAD', 'LHR', $date, 0, 90, 'VY')),
        ];
        $only = new SearchParams($this->searchParams(['trip_type' => 'one_way', 'outbound_dates' => [$date], 'include_airlines' => ['IB', 'BA']]));
        $this->assertSame(['iberia'], $this->names((new OptionFilter())->apply($options, $only)));

        // with an alliance the members aren't known here: the source's own filter is trusted
        $alliance = new SearchParams($this->searchParams(['trip_type' => 'one_way', 'outbound_dates' => [$date], 'include_airlines' => ['IB'], 'alliances' => ['ONEWORLD']]));
        $this->assertSame(['iberia', 'vueling'], $this->names((new OptionFilter())->apply($options, $alliance)));
    }

    public function test_multi_city_limits_are_per_leg(): void
    {
        $params = new SearchParams($this->searchParams([
            'trip_type' => 'multi_city',
            'legs' => [
                ['origin' => 'MAD', 'destination' => 'DXB', 'dates' => ['2027-03-10'], 'time_from' => null, 'time_to' => null, 'max_hours' => null],
                ['origin' => 'DXB', 'destination' => 'ISB', 'dates' => ['2027-03-15'], 'time_from' => 0, 'time_to' => 8, 'max_hours' => 3],
            ],
        ]));
        $options = [
            $this->option('ok', $this->direction('MAD', 'DXB', '2027-03-10', 1), $this->direction('DXB', 'ISB', '2027-03-15', 0, 90, 'EK', 2)),
            $this->option('leg2-too-late', $this->direction('MAD', 'DXB', '2027-03-10', 1), $this->direction('DXB', 'ISB', '2027-03-15', 0, 90, 'EK', 9)),
            $this->option('leg2-too-long', $this->direction('MAD', 'DXB', '2027-03-10', 1), $this->direction('DXB', 'ISB', '2027-03-15', 1, 90, 'EK', 2)),
        ];

        $this->assertSame(['ok'], $this->names((new OptionFilter())->apply($options, $params)));
    }
}
