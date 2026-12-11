<?php

namespace Tests\Unit\FlightSearch;

use App\Services\FlightSearch\Scorer;
use Tests\TestCase;

/** "Cheapest" = lowest price. "Best" = price + €25 per stop + €5 per hour slower than the fastest option. */
class ScorerTest extends TestCase
{
    private function sampleOptions(): array
    {
        return [
            'cheap-but-long' => ['price' => 300.0, 'stops' => 2, 'duration' => 600],  // 10 h
            'nonstop'        => ['price' => 320.0, 'stops' => 0, 'duration' => 360],  //  6 h (fastest)
            'one-stop'       => ['price' => 310.0, 'stops' => 1, 'duration' => 480],  //  8 h
            'no-details'     => ['price' => 290.0, 'stops' => null, 'duration' => null],
        ];
    }

    public function test_scores_use_the_stop_and_extra_hour_weights(): void
    {
        $scored = (new Scorer(25, 5))->score($this->sampleOptions());

        $this->assertSame(370.0, $scored['cheap-but-long']['score']);  // 300 + 2 × 25 + 4 h × 5
        $this->assertSame(4.0, $scored['cheap-but-long']['extra_hours']);
        $this->assertSame(320.0, $scored['nonstop']['score']);
        $this->assertSame(345.0, $scored['one-stop']['score']);        // 310 + 25 + 2 h × 5
        $this->assertNull($scored['no-details']['score']);              // can't be compared
    }

    public function test_cheapest_and_best_can_be_different_options(): void
    {
        $scorer = new Scorer(25, 5);
        $scored = $scorer->score($this->sampleOptions());

        $this->assertSame(290.0, $scorer->cheapest($scored)['price']);
        $this->assertSame(320.0, $scorer->best($scored)['price']);     // the non-stop wins on score

        unset($scored['no-details']);
        $this->assertSame(300.0, $scorer->cheapest($scored)['price']);
    }

    public function test_a_price_tie_goes_to_the_better_score(): void
    {
        $scorer = new Scorer(25, 5);
        $scored = $scorer->score([
            ['price' => 200.0, 'stops' => 1, 'duration' => 300, 'id' => 'a'],
            ['price' => 200.0, 'stops' => 0, 'duration' => 240, 'id' => 'b'],
        ]);

        $this->assertSame('b', $scorer->cheapest($scored)['id']);
        $this->assertNull($scorer->best([]));
        $this->assertNull($scorer->cheapest([]));
    }

    public function test_weights_come_from_the_config(): void
    {
        config(['flight_search.scoring.per_stop' => 0, 'flight_search.scoring.per_extra_hour' => 0]);
        $scorer = new Scorer();

        $this->assertSame(300.0, $scorer->best($scorer->score(array_slice($this->sampleOptions(), 0, 3)))['price']); // price only
    }
}
