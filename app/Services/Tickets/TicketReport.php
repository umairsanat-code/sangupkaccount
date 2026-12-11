<?php

namespace App\Services\Tickets;

use App\Models\Agent;
use App\Services\Pnr\PnrTracker;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Tickets page: issued tickets with both prices, filtered by agent and by issue date (last 7 days, a month,
 * a week of the month 1–7 / 8–15 / 16–23 / 24–end, custom dates or all dates) plus the older filters, with the
 * totals: issue price (what we owe the agent), sale price and what we earned (sale − issue).
 *
 * Same rules as the agent statement (Agents page): issue date = the sale date (sales.sale_date, "Issue Date" in
 * the ticket form), issue price = tickets.purchase_price, the agent = tickets.agent_id, and refunded tickets are
 * left out unless the Status filter asks for them.
 */
class TicketReport
{
    public const PERIODS = ['last7', 'month', 'w1', 'w2', 'w3', 'w4', 'all', 'custom'];

    /** Weeks of a month (the last one runs to the month's end). */
    public const WEEKS = ['w1' => [1, 7], 'w2' => [8, 15], 'w3' => [16, 23], 'w4' => [24, 31]];

    public const STATUSES = [
        ''          => 'All but refunded',
        'booked'    => 'Booked',
        'checked'   => 'Checked In',
        'cancelled' => 'Cancelled',
        'voided'    => 'Voided',
        'refunded'  => 'Refunded',
        'all'       => 'All, refunded too',
    ];

    private const TICKET_STATUS = ['booked' => 'Booked', 'checked' => 'Checked In', 'cancelled' => 'Cancelled', 'voided' => 'VOIDED'];

    /** @var array the filters, cleaned (agent, period, month, from, to, status and the older filters) */
    public $filters;

    /** @var Carbon today (Madrid) */
    public $today;

    /** @var array key, from, to (Y-m-d or null), label, month (first day of the month the week buttons use) */
    public $period;

    /** @var string|null shown when the page opened on the latest 7 days with tickets instead of the last 7 days */
    public $note;

    /** @var Collection|null */
    private $rows;

    /** @var Collection|null */
    private $agentStats;

    /** @var Collection|null */
    private $agents;

    public function __construct(array $filters, Carbon $today)
    {
        $this->today = $today->copy()->startOfDay();
        $this->filters = self::clean($filters);
        $this->period = self::resolvePeriod(
            $this->filters['period'], $this->filters['month'], $this->filters['from'], $this->filters['to'], $this->today
        );
        $this->filters['period'] = $this->period['key'];
    }

    /**
     * From the page address. With no period chosen the page shows the last 7 days; when nothing was issued in
     * them, it shows the latest 7 days that have tickets.
     */
    public static function fromRequest(Request $request, ?Carbon $today = null): self
    {
        $report = new self($request->query(), $today ?: Carbon::now(PnrTracker::TIMEZONE));
        if (!$request->filled('period') && $report->period['key'] === 'last7' && $report->rows()->isEmpty()) {
            $latest = $report->query(true, false)->where('s.issue_date', '<=', $report->today->toDateString())->max('s.issue_date');
            if ($latest) {
                $to = Carbon::parse($latest);
                $fallback = new self([
                    'period' => 'custom', 'from' => $to->copy()->subDays(6)->toDateString(), 'to' => $to->toDateString(),
                ] + $report->filters, $report->today);
                $fallback->note = 'No tickets were issued in the last 7 days, so this shows the latest 7 days with tickets ('
                    . $fallback->period['label'] . ').';

                return $fallback;
            }
        }

        return $report;
    }

    /** Only known filters, in a safe form. */
    private static function clean(array $input): array
    {
        $text = function ($key) use ($input) {
            return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        };
        $id = function ($key) use ($input) {
            return ctype_digit((string) ($input[$key] ?? '')) ? (int) $input[$key] : null;
        };
        $date = function ($key) use ($text) {
            return self::parseDate($text($key)) ? $text($key) : null;
        };

        return [
            'agent'          => $id('agent'),
            'period'         => in_array($text('period'), self::PERIODS, true) ? $text('period') : null,
            'month'          => self::parseMonth($text('month')) ? $text('month') : null,
            'from'           => $date('from'),
            'to'             => $date('to'),
            'status'         => array_key_exists($text('status'), self::STATUSES) ? $text('status') : '',
            'departure_city' => mb_substr($text('departure_city'), 0, 100),
            'flight_from'    => $date('flight_from'),
            'flight_to'      => $date('flight_to'),
            'airline_id'     => $id('airline_id'),
            'ticket_number'  => mb_substr($text('ticket_number'), 0, 100),
        ];
    }

    /**
     * The issue-date range of a period. Custom dates (from / to) win over the period buttons; the week buttons
     * and "Whole month" use $month (YYYY-MM, default: this month).
     */
    public static function resolvePeriod(?string $key, ?string $month, ?string $from, ?string $to, Carbon $today): array
    {
        $today = $today->copy()->startOfDay();
        $fromDate = self::parseDate($from);
        $toDate = self::parseDate($to);
        if ($fromDate || $toDate) {
            $key = 'custom';
        } elseif (!in_array($key, self::PERIODS, true) || $key === 'custom') {
            $key = 'last7';
        }

        $monthStart = self::parseMonth($month)
            ?: ($key === 'custom' ? ($toDate ?: $fromDate)->copy()->startOfMonth() : $today->copy()->startOfMonth());
        $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();
        $day = function (Carbon $d) { return $d->format('j M Y'); };

        switch ($key) {
            case 'last7':
                $start = $today->copy()->subDays(6);
                $range = [$start, $today, 'Last 7 days (' . $start->format('j M') . ' – ' . $day($today) . ')'];
                break;
            case 'month':
                $range = [$monthStart, $monthEnd, $monthStart->format('F Y')];
                break;
            case 'all':
                $range = [null, null, 'All dates'];
                break;
            case 'custom':
                if ($fromDate && $toDate && $fromDate->gt($toDate)) {
                    [$fromDate, $toDate] = [$toDate, $fromDate];
                }
                $label = $fromDate && $toDate
                    ? ($fromDate->eq($toDate) ? $day($fromDate) : $fromDate->format('j M') . ' – ' . $day($toDate))
                    : ($fromDate ? 'From ' . $day($fromDate) : 'Until ' . $day($toDate));
                $range = [$fromDate, $toDate, $label];
                break;
            default: // w1 … w4
                [$first, $last] = self::WEEKS[$key];
                $start = $monthStart->copy()->day($first);
                $end = $monthStart->copy()->day(min($last, $monthEnd->day));
                if ($key === 'w4') {
                    $end = $monthEnd->copy();
                }
                $range = [$start, $end, $first . '–' . $end->day . ' ' . $monthStart->format('M Y')];
        }

        return [
            'key'   => $key,
            'from'  => $range[0] ? $range[0]->toDateString() : null,
            'to'    => $range[1] ? $range[1]->toDateString() : null,
            'label' => $range[2],
            'month' => $monthStart,
        ];
    }

    private static function parseDate(?string $value): ?Carbon
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::createFromFormat('!Y-m-d', $value);
    }

    private static function parseMonth(?string $value): ?Carbon
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})$/', $value, $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            return null;
        }

        return Carbon::createFromFormat('!Y-m-d', $value . '-01');
    }

    /**
     * Tickets with their sale (one per ticket; summed if there are more), filtered.
     * $withAgent = false for the agent buttons, $withPeriod = false to look beyond the chosen dates.
     */
    public function query(bool $withAgent = true, bool $withPeriod = true): Builder
    {
        $sales = DB::table('sales')
            ->selectRaw('ticket_id, SUM(sale_price) AS sale_price, MAX(sale_date) AS issue_date')
            ->groupBy('ticket_id');
        $like = function ($value) {
            return '%' . addcslashes($value, '%_\\') . '%';
        };
        $f = $this->filters;

        $query = DB::table('tickets')
            ->leftJoinSub($sales, 's', 's.ticket_id', '=', 'tickets.id')
            ->leftJoin('agents', 'agents.id', '=', 'tickets.agent_id')
            ->leftJoin('airlines', 'airlines.id', '=', 'tickets.airline_id')
            ->leftJoin('customers', 'customers.id', '=', 'tickets.customer_id');

        if ($withAgent && $f['agent'] !== null) {
            $f['agent'] === 0
                ? $query->whereNull('agents.id')            // "No agent": none on the ticket, or one that no longer exists
                : $query->where('tickets.agent_id', $f['agent']);
        }
        if ($withPeriod && $this->period['from']) {
            $query->where('s.issue_date', '>=', $this->period['from']);
        }
        if ($withPeriod && $this->period['to']) {
            $query->where('s.issue_date', '<=', $this->period['to']);
        }

        if ($f['status'] === 'refunded') {
            $query->where('tickets.refund_status', 'Refunded');
        } elseif ($f['status'] !== 'all') {
            $query->where('tickets.refund_status', '<>', 'Refunded');
            if (isset(self::TICKET_STATUS[$f['status']])) {
                $query->where('tickets.status', self::TICKET_STATUS[$f['status']]);
            }
        }

        // the older filters
        if ($f['departure_city'] !== '') {
            $query->where('tickets.departure_city', 'like', $like($f['departure_city']));
        }
        if ($f['flight_from']) {
            $query->where('tickets.flight_date', '>=', $f['flight_from']);
        }
        if ($f['flight_to']) {
            $query->where('tickets.flight_date', '<=', $f['flight_to']);
        }
        if ($f['airline_id']) {
            $query->where('tickets.airline_id', $f['airline_id']);
        }
        if ($f['ticket_number'] !== '') {
            $query->where('tickets.ticket_number', 'like', $like($f['ticket_number']));
        }

        return $query;
    }

    /** The tickets, latest issue date first. */
    public function rows(): Collection
    {
        if ($this->rows === null) {
            $this->rows = $this->query()
                ->select([
                    'tickets.id', 'tickets.ticket_number', 'tickets.pnr', 'tickets.customer_id', 'tickets.customer_name',
                    'tickets.flight_date', 'tickets.departure_city', 'tickets.destination_city', 'tickets.status',
                    'tickets.refund_status', 'tickets.purchase_price', 'tickets.agent_id', 's.sale_price', 's.issue_date',
                    'agents.name as agent_name', 'airlines.name as airline_name', 'customers.name as customer_full_name',
                ])
                ->orderByDesc('s.issue_date')->orderByDesc('tickets.id')
                ->get()
                ->map(function ($row) {
                    $row->purchase_price = (float) $row->purchase_price;
                    $row->sale_price = $row->sale_price === null ? null : (float) $row->sale_price;
                    $row->earned = $row->sale_price === null ? null : $row->sale_price - $row->purchase_price;
                    $row->passenger = trim((string) $row->customer_name) !== '' ? $row->customer_name : $row->customer_full_name;
                    $row->status_label = $row->refund_status === 'Refunded' ? 'Refunded' : ($row->status === 'VOIDED' ? 'Voided' : $row->status);

                    return $row;
                });
        }

        return $this->rows;
    }

    /** Number of tickets, issue price (owed to the agent), sale price and earned, over all the shown tickets. */
    public function totals(): array
    {
        $rows = $this->rows();
        $issue = (float) $rows->sum('purchase_price');
        $sale = (float) $rows->sum('sale_price');

        return ['count' => $rows->count(), 'issue' => $issue, 'sale' => $sale, 'earned' => $sale - $issue];
    }

    /** Per agent: tickets and issue price total under the current filters, whatever agent is chosen. */
    private function agentStats(): Collection
    {
        if ($this->agentStats === null) {
            $this->agentStats = $this->query(false)
                ->groupBy('tickets.agent_id')
                ->selectRaw('tickets.agent_id, COUNT(*) AS tickets, SUM(tickets.purchase_price) AS issue')
                ->get()->keyBy('agent_id');
        }

        return $this->agentStats;
    }

    /** The "All agents" button: every ticket under the current filters. */
    public function allAgents(): object
    {
        $stats = $this->agentStats();

        return (object) ['tickets' => (int) $stats->sum('tickets'), 'issue' => (float) $stats->sum('issue')];
    }

    /** Every agent with its tickets and issue price total under the current filters (whatever agent is chosen). */
    public function agents(): Collection
    {
        if ($this->agents !== null) {
            return $this->agents;
        }
        $stats = $this->agentStats();

        return $this->agents = Agent::orderBy('name')->get(['id', 'name'])->map(function ($agent) use ($stats) {
            $row = $stats->get($agent->id);

            return (object) [
                'id' => $agent->id, 'name' => $agent->name,
                'tickets' => $row ? (int) $row->tickets : 0, 'issue' => $row ? (float) $row->issue : 0.0,
            ];
        });
    }

    /**
     * Tickets saved without an agent (or with one that was deleted), for the "No agent" button: they count under
     * "All agents" but under no agent. Null when there are none (and "No agent" is not the chosen filter).
     */
    public function noAgent(): ?object
    {
        $ids = $this->agents()->pluck('id')->all();
        $rows = $this->agentStats()->reject(function ($row) use ($ids) {
            return in_array((int) $row->agent_id, $ids, true);
        });
        $tickets = (int) $rows->sum('tickets');

        return $tickets || $this->filters['agent'] === 0
            ? (object) ['tickets' => $tickets, 'issue' => (float) $rows->sum('issue')]
            : null;
    }

    /** The chosen agent's name: "All agents", "No agent" or the agent. */
    public function agentName(): string
    {
        $id = $this->filters['agent'];
        if ($id === null) {
            return 'All agents';
        }
        if ($id === 0) {
            return 'No agent';
        }
        $agent = $this->agents()->firstWhere('id', $id);

        return $agent ? $agent->name : 'Unknown agent';
    }

    /** The period buttons for the chosen month: key => label. */
    public function periodButtons(): array
    {
        $month = $this->period['month'];
        $buttons = ['last7' => 'Last 7 days', 'month' => 'Whole ' . $month->format('M')];
        foreach (self::WEEKS as $key => [$first, $last]) {
            $buttons[$key] = $first . '–' . ($key === 'w4' ? $month->copy()->endOfMonth()->day : $last);
        }

        return $buttons + ['all' => 'All dates'];
    }

    /** This page's address with some filters changed (null removes one). */
    public function url(array $changes = []): string
    {
        $params = array_merge($this->filters, $changes);
        if (($params['period'] ?? null) !== 'custom') {
            unset($params['from'], $params['to']); // the period buttons replace custom dates
        }

        return route('tickets.index', array_filter($params, function ($value) {
            return $value !== null && $value !== '';
        }));
    }

    /** The address for another month (keeps the week button when one is chosen). */
    public function monthUrl(Carbon $month): string
    {
        $key = in_array($this->period['key'], ['month', 'w1', 'w2', 'w3', 'w4'], true) ? $this->period['key'] : 'month';

        return $this->url(['period' => $key, 'month' => $month->format('Y-m')]);
    }

    /** True when one of the filters under "More filters" is set. */
    public function hasMoreFilters(): bool
    {
        $f = $this->filters;

        return $this->period['key'] === 'custom' || $f['status'] !== '' || $f['departure_city'] !== '' || $f['flight_from']
            || $f['flight_to'] || $f['airline_id'] || $f['ticket_number'] !== '';
    }

    public static function money($value): string
    {
        return ($value < 0 ? '−' : '') . '€' . number_format(abs((float) $value), 2);
    }
}
