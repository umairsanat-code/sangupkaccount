<?php

namespace App\Console\Commands;

use App\Models\Airline;
use App\Models\DailySaleTicket;
use App\Models\DailySaleTicketPayment;
use App\Models\User;
use App\Services\Pnr\PnrTracker;
use App\Services\Pnr\TtlParser;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * One-off move from the team's Google Sheet ("PNR Tracker" tab) into the PNR Tracker.
 *
 *   php artisan pnr:import-sheet "https://docs.google.com/spreadsheets/d/…/edit" --dry-run
 *   php artisan pnr:import-sheet "https://docs.google.com/spreadsheets/d/…/edit"          (Reserved PNRs only)
 *   php artisan pnr:import-sheet "https://docs.google.com/spreadsheets/d/…/edit" --all    (every row)
 *
 * A CSV file exported from the sheet works too. PNRs that already exist are skipped, so it is safe to run twice.
 */
class ImportPnrSheet extends Command
{
    protected $signature = 'pnr:import-sheet
        {source : Google Sheet link (shared "anyone with the link"), its ID, or a CSV file}
        {--gid= : Tab id from the sheet link (default: first tab)}
        {--all : Also import Ticketed / Cancelled / … rows (default: only Reserved)}
        {--dry-run : Show what would be imported without saving}';

    protected $description = 'Import PNRs from the old Google Sheet PNR Tracker';

    private const STATUS = [
        'reserved' => 'booked', 'ticketed' => 'issue', 'cancelled' => 'cancel', 'canceled' => 'cancel',
        'expired' => 'expired', 'void' => 'void', 'refunded' => 'refunded',
    ];
    private const PAYMENT = ['cash' => 'cash', 'bank transfer' => 'bank', 'bank' => 'bank', 'bizum' => 'bank', 'card' => 'card'];
    /** Airline names used in the sheet → IATA code (the Airlines list is named like "TK 235"). */
    private const AIRLINE_CODES = [
        'TURKISH' => 'TK', 'QATAR' => 'QR', 'EMIRATES' => 'EK', 'ETIHAD' => 'EY', 'SAUDIA' => 'SV', 'PIA' => 'PK',
        'PAKISTAN' => 'PK', 'GULF AIR' => 'GF', 'OMAN AIR' => 'WY', 'FLYDUBAI' => 'FZ', 'FLY DUBAI' => 'FZ',
        'ROYAL AIR MAROC' => 'AT', 'ETHIOPIAN' => 'ET', 'IBERIA' => 'IB', 'VUELING' => 'VY', 'AIR EUROPA' => 'UX',
        'LUFTHANSA' => 'LH', 'KLM' => 'KL', 'AIR FRANCE' => 'AF', 'BRITISH' => 'BA', 'AIR INDIA' => 'AI',
    ];

    public function handle(): int
    {
        try {
            $rows = $this->readRows((string) $this->argument('source'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return 1;
        }

        $dry = (bool) $this->option('dry-run');
        $report = [];
        $imported = 0;

        foreach ($rows as $row) {
            $pnr = strtoupper(preg_replace('/\s+/', '', $row['pnr'] ?? ''));
            if ($pnr === '') {
                continue;
            }
            $status = self::STATUS[strtolower(trim($row['status'] ?? ''))] ?? 'booked';
            if (!$this->option('all') && $status !== 'booked') {
                $report[] = [$pnr, $row['status'] ?? '', 'skipped (not Reserved – use --all)'];
                continue;
            }
            if (DailySaleTicket::where('pnr', $pnr)->exists()) {
                $report[] = [$pnr, $row['status'] ?? '', 'skipped (already in the app)'];
                continue;
            }

            $ttl = $this->dateTime($row['ticketing time limit'] ?? '');
            if (!$ttl) {
                $report[] = [$pnr, $row['status'] ?? '', 'skipped (time limit missing/unreadable)'];
                continue;
            }

            $notes = [];
            $airline = $this->airline($row['airline'] ?? '', $notes);
            $agent = $this->agent($row['agent'] ?? '', $notes);
            $total = $this->money($row['total fare'] ?? '');
            $received = $this->money($row['received'] ?? '');
            $methodRaw = trim($row['payment method'] ?? '');
            $type = $received > 0 ? (self::PAYMENT[strtolower($methodRaw)] ?? 'cash') : 'pending';
            $remarks = trim(implode(' · ', array_filter([trim($row['remarks'] ?? ''), implode(' · ', $notes)])));

            $data = [
                'date'           => optional($this->date($row['booking date'] ?? ''))->toDateString() ?: Carbon::now(PnrTracker::TIMEZONE)->toDateString(),
                'pnr'            => $pnr,
                'pax_name'       => trim($row['passenger name'] ?? ''),
                'pax_count'      => (int) ($row['pax'] ?? 0) ?: null,
                'airline_id'     => $airline,
                'system'         => trim($row['channel'] ?? ''),
                'route'          => trim($row['route'] ?? '') ?: null,
                'travel_date'    => optional($this->date($row['travel date'] ?? ''))->toDateString(),
                'time_limit'     => $ttl,
                'status'         => $status,
                'ticket_number'  => trim($row['ticket number(s)'] ?? '') ?: null,
                'ticketed_at'    => optional($this->dateTime($row['ticketed on'] ?? ''))->timezone('UTC'),
                'sale_price'     => $total,
                'issued_price'   => $this->money($row['net cost'] ?? ''),
                'payment'        => $received,
                'pendings'       => $total - $received,
                'payment_method' => 'first',
                'type'           => $type,
                'user_id'        => $agent,
                'customer_phone' => trim($row['customer phone'] ?? '') ?: null,
                'remarks'        => $remarks ?: null,
            ];

            if (!$dry) {
                DB::transaction(function () use ($data, $received, $methodRaw, $type) {
                    $ticket = DailySaleTicket::create($data);
                    if ($received > 0) {
                        DailySaleTicketPayment::create([
                            'daily_sale_ticket_id' => $ticket->id,
                            'amount'               => $received,
                            'payment_date'         => $data['date'],
                            'payment_method'       => $methodRaw ?: ucfirst($type),
                            'remarks'              => 'Imported from the Google Sheet',
                            'payment_stage'        => 'first',
                        ]);
                    }
                });
            }
            $imported++;
            $report[] = [$pnr, $row['status'] ?? '', ($dry ? 'would import' : 'imported') . ' · TTL ' . PnrTracker::formatTtl($ttl) . ($notes ? ' · ' . implode(', ', $notes) : '')];
        }

        $this->table(['PNR', 'Sheet status', 'Result'], $report);
        $this->info(($dry ? 'Dry run: ' . $imported . ' PNR(s) would be imported. Nothing was saved.' : $imported . ' PNR(s) imported.'));

        return 0;
    }

    /** @return array<int, array<string, string>> rows keyed by lower-case column name */
    private function readRows(string $source): array
    {
        if (is_file($source)) {
            $csv = file_get_contents($source);
        } else {
            if (!preg_match('~/spreadsheets/d/([A-Za-z0-9_-]+)~', $source, $m) && !preg_match('~^([A-Za-z0-9_-]{20,})$~', $source, $m)) {
                throw new \RuntimeException('Give a Google Sheet link, its ID or a CSV file.');
            }
            $gid = $this->option('gid') ?? (preg_match('~[#&?]gid=(\d+)~', $source, $g) ? $g[1] : '0');
            $response = Http::timeout(30)->get('https://docs.google.com/spreadsheets/d/' . $m[1] . '/export', ['format' => 'csv', 'gid' => $gid]);
            if (!$response->successful() || stripos($response->header('Content-Type'), 'csv') === false) {
                throw new \RuntimeException('Could not download the sheet (HTTP ' . $response->status() . '). Is it shared as "anyone with the link can view"?');
            }
            $csv = $response->body();
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $header = array_map(function ($h) {
            return strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h)));
        }, fgetcsv($stream) ?: []);
        if (!in_array('pnr', $header, true) || !in_array('ticketing time limit', $header, true)) {
            throw new \RuntimeException('This is not the PNR Tracker tab (no "PNR" / "Ticketing Time Limit" columns). Use --gid= with the right tab.');
        }

        $rows = [];
        while (($line = fgetcsv($stream)) !== false) {
            if (count($line) === 1 && trim((string) $line[0]) === '') {
                continue;
            }
            $rows[] = array_combine($header, array_pad(array_slice($line, 0, count($header)), count($header), ''));
        }
        fclose($stream);

        return $rows;
    }

    private function dateTime(string $value): ?Carbon
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            return Carbon::parse($value, PnrTracker::TIMEZONE);
        } catch (Throwable $e) {
            return TtlParser::parse($value);
        }
    }

    private function date(string $value): ?Carbon
    {
        $dateTime = $this->dateTime($value);

        return $dateTime ? $dateTime->startOfDay() : null;
    }

    private function money(string $value): float
    {
        return (float) str_replace([',', '€', ' '], '', $value);
    }

    private function airline(string $name, array &$notes): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $upper = strtoupper($name);
        $airline = Airline::where('name', $name)->orWhere('country', $name)->first();
        if (!$airline) {
            foreach (self::AIRLINE_CODES as $word => $code) {
                if (strpos($upper, $word) !== false) {
                    $airline = Airline::where('name', 'like', $code . ' %')->orWhere('name', $code)->first();
                    break;
                }
            }
        }
        if (!$airline) {
            $notes[] = 'Airline: ' . $name;
        }

        return optional($airline)->id;
    }

    private function agent(string $name, array &$notes): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $user = User::where('firstName', $name)
            ->orWhereRaw("CONCAT(firstName, ' ', COALESCE(lastName, '')) LIKE ?", [$name . '%'])
            ->first();
        if (!$user) {
            $notes[] = 'Agent: ' . $name;
        }

        return optional($user)->id;
    }
}
