<?php

namespace Tests\Unit\FlightSearch;

use App\Services\FlightSearch\MultiCityBuilder;
use App\Services\FlightSearch\SearchTooLargeException;
use PHPUnit\Framework\TestCase;

/** Multi-city date combinations: legs in order, days between legs, the 200 cap, ranking by the sum of leg prices. */
class MultiCityBuilderTest extends TestCase
{
    public function test_combinations_keep_the_legs_in_order_within_the_day_gaps(): void
    {
        $builder = new MultiCityBuilder();
        $legs = [
            ['2027-05-05', '2027-05-01'],
            ['2027-05-03', '2027-05-06', '2027-05-20'],
        ];

        // 1 to 10 days between the legs
        $this->assertSame([
            ['2027-05-01', '2027-05-03'],
            ['2027-05-01', '2027-05-06'],
            ['2027-05-05', '2027-05-06'],
        ], $builder->combinations($legs, 1, 10));
        // 05 → 03 goes backwards; 01 → 20 and 05 → 20 are more than 10 days apart

        // same day allowed with a minimum of 0; a minimum of 3 drops 01→03 and 05→06
        $this->assertContains(['2027-05-06', '2027-05-06'], $builder->combinations([['2027-05-06'], ['2027-05-06']], 0, 30));
        $this->assertSame([['2027-05-01', '2027-05-06']], $builder->combinations($legs, 3, 10));
    }

    public function test_three_legs_and_the_count_matches_the_list(): void
    {
        $builder = new MultiCityBuilder();
        $legs = [
            ['2027-06-01', '2027-06-02', '2027-06-03'],
            ['2027-06-03', '2027-06-05', '2027-06-08'],
            ['2027-06-05', '2027-06-09', '2027-06-30'],
        ];
        $combinations = $builder->combinations($legs, 0, 7);

        $this->assertCount($builder->count($legs, 0, 7), $combinations);
        foreach ($combinations as $combination) {
            $this->assertCount(3, $combination);
            $this->assertTrue($combination[0] <= $combination[1] && $combination[1] <= $combination[2], implode(' ', $combination));
        }
        $this->assertNotContains(['2027-06-03', '2027-06-08', '2027-06-30'], $combinations); // 22 days > 7
        $this->assertSame(0, $builder->count([['2027-06-10'], ['2027-06-01']], 0, 30));         // leg 2 before leg 1
        $this->assertSame(0, $builder->count([['2027-06-10'], []], 0, 30));
    }

    public function test_more_than_200_combinations_is_refused(): void
    {
        $leg1 = $leg2 = [];
        for ($d = 1; $d <= 15; $d++) {
            $leg1[] = sprintf('2027-07-%02d', $d);
        }
        for ($d = 16; $d <= 29; $d++) {
            $leg2[] = sprintf('2027-07-%02d', $d);
        }
        $builder = new MultiCityBuilder();
        $this->assertSame(210, $builder->count([$leg1, $leg2], 0, 30));

        try {
            $builder->combinations([$leg1, $leg2], 0, 30, 200);
            $this->fail('A search of 210 combinations should be refused.');
        } catch (SearchTooLargeException $e) {
            $this->assertSame(210, $e->count);
            $this->assertSame(200, $e->cap);
        }

        $this->assertCount(196, $builder->combinations([array_slice($leg1, 0, 14), $leg2], 0, 30, 200)); // 14 × 14 fits
    }

    public function test_ranking_by_the_sum_of_leg_prices_puts_missing_prices_last(): void
    {
        $ranked = (new MultiCityBuilder())->rank(
            [['2027-05-01', '2027-05-06'], ['2027-05-02', '2027-05-06'], ['2027-05-01', '2027-05-09']],
            [
                ['2027-05-01' => 120.0, '2027-05-02' => 80.0],
                ['2027-05-06' => 100.0],                        // no price for 09
            ]
        );

        $this->assertSame([180.0, 220.0, null], array_column($ranked, 'total'));
        $this->assertSame(['2027-05-02', '2027-05-06'], $ranked[0]['dates']);
        $this->assertSame([80.0, 100.0], $ranked[0]['prices']);
        $this->assertSame([120.0, null], $ranked[2]['prices']);
    }
}
