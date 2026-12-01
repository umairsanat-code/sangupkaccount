<?php

namespace Tests\Unit\Pnr;

use App\Services\Pnr\PnrTracker;
use PHPUnit\Framework\TestCase;

class PnrLevelTest extends TestCase
{
    private const HOURS = [PnrTracker::LAST_CALL => 1, PnrTracker::URGENT => 6, PnrTracker::DUE => 24, PnrTracker::UPCOMING => 48];

    /** @dataProvider levels */
    public function test_level_from_time_left(string $status, ?float $minutes, string $expected): void
    {
        $this->assertSame($expected, PnrTracker::levelFor($status, $minutes, self::HOURS));
    }

    public function levels(): array
    {
        return [
            'passed'               => ['booked', -5, PnrTracker::PASSED],
            'exactly at the TTL'   => ['booked', 0, PnrTracker::PASSED],
            'last call (1h)'       => ['booked', 60, PnrTracker::LAST_CALL],
            'urgent just after 1h' => ['booked', 61, PnrTracker::URGENT],
            'urgent edge (6h)'     => ['booked', 360, PnrTracker::URGENT],
            'due just after 6h'    => ['booked', 361, PnrTracker::DUE],
            'due edge (24h)'       => ['booked', 1440, PnrTracker::DUE],
            'upcoming (48h)'       => ['booked', 2880, PnrTracker::UPCOMING],
            'on hold beyond 48h'   => ['booked', 2881, PnrTracker::ON_HOLD],
            'ticketed never alerts'=> ['issue', -100, PnrTracker::TICKETED],
            'reissued = ticketed'  => ['reissue', 30, PnrTracker::TICKETED],
            'cancelled = closed'   => ['cancel', 30, PnrTracker::CLOSED],
            'expired = closed'     => ['expired', -30, PnrTracker::CLOSED],
        ];
    }

    public function test_last_call_can_be_switched_off(): void
    {
        $hours = [PnrTracker::LAST_CALL => 0] + self::HOURS;

        $this->assertSame(PnrTracker::URGENT, PnrTracker::levelFor('booked', 30, $hours));
    }

    public function test_time_left_text(): void
    {
        $this->assertSame('2d 4h', PnrTracker::formatTimeLeft(2 * 1440 + 4 * 60 + 10));
        $this->assertSame('5h 10m', PnrTracker::formatTimeLeft(310.6));
        $this->assertSame('45m', PnrTracker::formatTimeLeft(45));
        $this->assertSame('passed 2h 5m ago', PnrTracker::formatTimeLeft(-125));
        $this->assertSame('passed 232d ago', PnrTracker::formatTimeLeft(-232 * 1440 - 700));
        $this->assertSame('9d', PnrTracker::formatTimeLeft(9 * 1440 + 300));
        $this->assertSame('', PnrTracker::formatTimeLeft(null));
    }

    public function test_money(): void
    {
        $this->assertSame('€3,885', PnrTracker::money(3885));
        $this->assertSame('€295.50', PnrTracker::money('295.5'));
    }
}
