<?php

namespace Tests\Unit\Pnr;

use App\Services\Pnr\TtlParser;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class TtlParserTest extends TestCase
{
    private function parse(string $input, string $now = '2026-11-24 10:00'): ?string
    {
        $ttl = TtlParser::parse($input, Carbon::parse($now, 'Europe/Madrid'));

        return $ttl ? $ttl->format('Y-m-d H:i') : null;
    }

    /** @dataProvider formats */
    public function test_reads_the_formats_staff_type(string $input, ?string $expected): void
    {
        $this->assertSame($expected, $this->parse($input), "input: $input");
    }

    public function formats(): array
    {
        return [
            'day/month/year time'      => ['25/11/2026 17:00', '2026-11-25 17:00'],
            'no year'                  => ['25/11 17:00', '2026-11-25 17:00'],
            'short year, compact time' => ['25-11-26 1700', '2026-11-25 17:00'],
            'dots'                     => ['25.11.2026 17.00', '2026-11-25 17:00'],
            'date picker value'        => ['2026-11-25T17:00', '2026-11-25 17:00'],
            'ISO with seconds'         => ['2026-11-25 17:00:00', '2026-11-25 17:00'],
            'GDS'                      => ['25NOV 1700', '2026-11-25 17:00'],
            'GDS lower case'           => ['25nov 17:00', '2026-11-25 17:00'],
            'GDS with year'            => ['25NOV26/1700', '2026-11-25 17:00'],
            'Amadeus TK element'       => ['TKTL25NOV/1700', '2026-11-25 17:00'],
            'time first'               => ['1700/25NOV', '2026-11-25 17:00'],
            'sheet style'              => ['Sat 21 Nov 2026 14:01', '2026-11-21 14:01'],
            'words and 4-digit year'   => ['25 NOV 2026 17:00', '2026-11-25 17:00'],
            '3-digit time'             => ['25NOV 900', '2026-11-25 09:00'],
            'date only = end of day'   => ['25/11/2026', '2026-11-25 23:59'],
            'GDS date only'            => ['25NOV', '2026-11-25 23:59'],
            'January typed in Nov'     => ['05JAN 1200', '2027-01-05 12:00'],
            'month/day (US) rejected'  => ['11/25/2026 17:00', null],
            'bad hour rejected'        => ['25/11/2026 25:00', null],
            'nonsense rejected'        => ['tomorrow', null],
            'empty'                    => ['', null],
        ];
    }

    public function test_result_is_in_madrid_time(): void
    {
        $ttl = TtlParser::parse('25/11/2026 17:00', Carbon::parse('2026-11-24 10:00', 'Europe/Madrid'));

        $this->assertSame('Europe/Madrid', $ttl->getTimezone()->getName());
        $this->assertSame('2026-11-25 16:00', $ttl->copy()->timezone('UTC')->format('Y-m-d H:i'));
    }
}
