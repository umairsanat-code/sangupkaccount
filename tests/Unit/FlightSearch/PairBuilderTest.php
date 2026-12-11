<?php

namespace Tests\Unit\FlightSearch;

use App\Services\FlightSearch\PairBuilder;
use PHPUnit\Framework\TestCase;

/** Round-trip date pairs: several outbound and return dates, stay limits, grouping by trip length, date sweeps. */
class PairBuilderTest extends TestCase
{
    private function keys(array $pairs): array
    {
        return array_map(function ($pair) {
            return $pair['out'] . '>' . $pair['ret'] . ':' . $pair['stay'];
        }, $pairs);
    }

    public function test_every_outbound_date_is_paired_with_every_return_date_on_or_after_it(): void
    {
        $pairs = (new PairBuilder())->pairs(
            ['2027-03-16', '2027-03-10', '2027-03-10'],  // unsorted, with a duplicate
            ['2027-03-15', '2027-03-17', '2027-03-16']
        );

        $this->assertSame([
            '2027-03-10>2027-03-15:5',
            '2027-03-10>2027-03-16:6',
            '2027-03-10>2027-03-17:7',
            '2027-03-16>2027-03-16:0',   // same-day return is a valid pair
            '2027-03-16>2027-03-17:1',
        ], $this->keys($pairs));         // 16 → 15 is not: the return is before the outbound date
    }

    public function test_stay_limits_drop_too_short_and_too_long_trips(): void
    {
        $builder = new PairBuilder();
        $out = ['2027-03-01', '2027-03-02', '2027-03-03'];
        $ret = ['2027-03-06', '2027-03-08', '2027-03-12'];

        $this->assertSame(['2027-03-01>2027-03-06:5', '2027-03-01>2027-03-08:7', '2027-03-02>2027-03-08:6', '2027-03-03>2027-03-08:5'],
            $this->keys($builder->pairs($out, $ret, 5, 7)));
        $this->assertCount(9, $builder->pairs($out, $ret));                       // no limits: 3 × 3
        $this->assertCount(3, $builder->pairs($out, $ret, 9));                    // min only: 1→12, 2→12, 3→12
        $this->assertCount(2, $builder->pairs($out, $ret, null, 4));              // max only: 2→6, 3→6
        $this->assertSame([], $builder->pairs($out, $ret, 20, 30));
    }

    public function test_pairs_are_grouped_by_trip_length_so_each_length_is_one_date_search(): void
    {
        $builder = new PairBuilder();
        $pairs = $builder->pairs(['2027-03-01', '2027-03-02', '2027-03-03'], ['2027-03-08', '2027-03-09']);

        $this->assertSame([
            5 => ['2027-03-03'],
            6 => ['2027-03-02', '2027-03-03'],
            7 => ['2027-03-01', '2027-03-02'],
            8 => ['2027-03-01'],
        ], $builder->groupByStay($pairs));
    }

    public function test_sweeps_cover_only_the_chosen_dates(): void
    {
        $builder = new PairBuilder();
        $sweeps = $builder->sweeps(['2027-03-30', '2027-03-01', '2027-03-02', '2027-03-04', '2027-03-10', '2027-03-11'], 2, 45);

        $this->assertSame([
            ['from' => '2027-03-01', 'to' => '2027-03-04', 'dates' => ['2027-03-01', '2027-03-02', '2027-03-04']],  // 1-day hole: same call
            ['from' => '2027-03-10', 'to' => '2027-03-11', 'dates' => ['2027-03-10', '2027-03-11']],                // 5-day hole: new call
            ['from' => '2027-03-30', 'to' => '2027-03-30', 'dates' => ['2027-03-30']],
        ], $sweeps);

        // a long run is split at the span limit
        $run = [];
        for ($d = 1; $d <= 10; $d++) {
            $run[] = sprintf('2027-04-%02d', $d);
        }
        $this->assertSame([4, 4, 2], array_map(function ($sweep) {
            return count($sweep['dates']);
        }, $builder->sweeps($run, 2, 4)));
    }

    public function test_dates_helpers(): void
    {
        // sorted, duplicates and blanks removed; malformed values stay so that validation can name them
        $this->assertSame(['2027-01-02', '2027-01-10', 'nonsense'], PairBuilder::sortedDates(['2027-01-10', 'nonsense', '', '2027-01-02', '2027-01-10']));
        $this->assertSame(31, PairBuilder::daysBetween('2027-03-01', '2027-04-01'));   // across the summer-time change
        $this->assertSame('2027-03-01', PairBuilder::addDays('2027-02-28', 1));
        $this->assertSame(6, (new PairBuilder())->countSearches(3, 2));                   // pairs × airport combinations
    }
}
