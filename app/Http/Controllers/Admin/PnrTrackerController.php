<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CardPayment;
use App\Models\DailySaleTicket;
use App\Models\DailySaleTicketPayment;
use App\Services\Pnr\AlertRunner;
use App\Services\Pnr\PnrRules;
use App\Services\Pnr\PnrTracker;
use App\Services\Pnr\TravelReminderSender;
use App\Services\Pnr\TtlParser;
use App\Traits\LogsActivity;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * PNR Tracker: reserved PNRs sorted by ticketing time limit; bookings are added and their status changed
 * in one or two clicks. Admins see every PNR, staff only the ones they added (same as the Daily Cash Book).
 * Each PNR is a row of the Daily Cash Book (daily_sale_tickets), so nothing is typed twice.
 */
class PnrTrackerController extends Controller
{
    use LogsActivity;

    private const TABS = ['open', 'ticketed', 'closed', 'all'];

    public function index(Request $request)
    {
        $tab = in_array($request->tab, self::TABS, true) ? $request->tab : 'open';
        // "✅ Ticketed this month" card: the Ticketed tab, only the tickets issued since the 1st (Madrid)
        $period = $tab === 'ticketed' && $request->period === 'month' ? 'month' : null;
        $search = trim((string) $request->q);
        $now = Carbon::now();
        $thresholds = PnrTracker::thresholds();
        $user = auth()->user();
        $monthStart = Carbon::now(PnrTracker::TIMEZONE)->startOfMonth();

        $query = DailySaleTicket::visibleTo($user)->with(['airline', 'user']);
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('pnr', 'like', '%' . $search . '%')
                  ->orWhere('pax_name', 'like', '%' . $search . '%')
                  ->orWhere('ticket_number', 'like', '%' . $search . '%');
            });
        }

        if ($tab === 'open') {
            // latest time limit on top; the same time limit: newest PNR first
            $tickets = $query->open()->orderByDesc('time_limit')->orderByDesc('id')->get();
        } elseif ($tab === 'ticketed') {
            // newest issued first; older bookings (before the tracker existed) have no ticketed date
            if ($period === 'month') {
                $query->ticketedSince($monthStart);
            } else {
                $query->whereIn('status', DailySaleTicket::TICKETED_STATUSES);
            }
            $tickets = $query->orderByRaw('ticketed_at IS NULL, ticketed_at DESC')->orderByDesc('date')->orderByDesc('id')
                ->paginate(50)->withQueryString();
        } elseif ($tab === 'closed') {
            $tickets = $query->whereIn('status', DailySaleTicket::CLOSED_STATUSES)
                ->orderByDesc('updated_at')->paginate(50)->withQueryString();
        } else {
            $tickets = $query->orderByDesc('id')->paginate(50)->withQueryString();
        }

        // Cards: always about all open PNRs this user can see, whatever the tab or search.
        $counts = array_fill_keys([PnrTracker::PASSED, PnrTracker::URGENT, PnrTracker::DUE, PnrTracker::UPCOMING, PnrTracker::ON_HOLD], 0);
        $openTotal = 0;
        foreach (DailySaleTicket::visibleTo($user)->open()->get(['id', 'status', 'time_limit']) as $ticket) {
            $level = PnrTracker::level($ticket, $now, $thresholds);
            $counts[$level === PnrTracker::LAST_CALL ? PnrTracker::URGENT : $level]++;
            $openTotal++;
        }
        $ticketedThisMonth = DailySaleTicket::visibleTo($user)->ticketedSince($monthStart)->count();
        $canSettings = $user->can('module.pnr_settings');

        return view('admin.pnr.index', [
            'tab'               => $tab,
            'period'            => $period,
            'monthName'         => $monthStart->format('F Y'),
            'search'            => $search,
            'tickets'           => $tickets,
            'now'               => $now,
            'thresholds'        => $thresholds,
            'counts'            => $counts,
            'openTotal'         => $openTotal,
            'ticketedThisMonth' => $ticketedThisMonth,
            'seesAll'           => \App\Support\Access::seesAllBookings($user), // everyone's PNRs + the Agent column
            'canSettings'       => $canSettings,
            // admins: warn when the server cron isn't running the alert check
            'alertCheck'        => $canSettings ? AlertRunner::status($now) : null,
            'seesFinance'       => $user->can('finance.view'),        // profit per booking
            'travel'            => TravelReminderSender::settings(),
        ] + PnrRules::lists()); // airlines, booking systems
    }

    /** Live preview under the time-limit field. */
    public function parseTtl(Request $request)
    {
        $ttl = TtlParser::parse($request->value);

        return response()->json($ttl ? [
            'ok'   => true,
            'text' => $ttl->format('D d M Y, H:i') . ' (Madrid)',
            'left' => PnrTracker::formatTimeLeft(($ttl->getTimestamp() - time()) / 60),
        ] : ['ok' => false]);
    }

    public function show(DailySaleTicket $ticket)
    {
        $this->ensureVisible($ticket);

        return response()->json([
            'id'             => $ticket->id,
            'pnr'            => $ticket->pnr,
            'pax_name'       => $ticket->pax_name,
            'ttl'            => $ticket->time_limit->format('d/m/Y H:i'),
            'airline_id'     => $ticket->airline_id,
            'system'         => $ticket->system,
            'route'          => $ticket->route,
            'travel_date'    => optional($ticket->travel_date)->format('Y-m-d'),
            'pax_count'      => $ticket->pax_count,
            'customer_phone' => $ticket->customer_phone,
            'sale_price'     => $ticket->sale_price,
            'issued_price'   => $ticket->issued_price,
            'remarks'        => $ticket->remarks,
            'balance'        => $ticket->balanceDue(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $received = (float) ($request->received ?? 0);
        $type = $received > 0 ? $request->input('payment_type', 'cash') : 'pending';
        $cardName = self::cardName($type, $request->card_name);

        $ticket = DB::transaction(function () use ($data, $received, $type, $cardName) {
            $ticket = DailySaleTicket::create($data + [
                'date'           => Carbon::now(PnrTracker::TIMEZONE)->toDateString(),
                'status'         => 'booked',
                'user_id'        => auth()->id(),
                'payment'        => $received,
                'pendings'       => (float) $data['sale_price'] - $received,
                'payment_method' => 'first', // payment stage, as in the Daily Cash Book
                'type'           => $type,
            ]);

            if ($received > 0) {
                DailySaleTicketPayment::create([
                    'daily_sale_ticket_id' => $ticket->id,
                    'amount'               => $received,
                    'payment_date'         => Carbon::now(PnrTracker::TIMEZONE)->toDateString(),
                    'payment_method'       => ucfirst($type),
                    'card_name'            => $cardName,
                    'remarks'              => 'Added in PNR Tracker',
                    'payment_stage'        => 'first',
                ]);
            }

            return $ticket;
        });

        $this->logActivity('pnr_add', 'PNR ' . $ticket->pnr . ' added (' . $ticket->pax_name . '), TTL ' . PnrTracker::formatTtl($ticket->time_limit));

        return $this->done('PNR ' . $ticket->pnr . ' added.');
    }

    public function update(Request $request, DailySaleTicket $ticket)
    {
        $this->ensureVisible($ticket);
        $data = $this->validated($request, $ticket);
        $oldSale = (float) $ticket->sale_price;
        $oldBalance = $ticket->balanceDue();

        $ticket->fill($data);
        if ((float) $ticket->sale_price !== $oldSale) {
            // keep "still to pay" in step with the new sale price
            $ticket->pendings = $oldBalance + ((float) $ticket->sale_price - $oldSale);
        }
        $ticket->save();

        $this->logActivity('pnr_edit', 'PNR ' . $ticket->pnr . ' edited');

        return $this->done('PNR ' . $ticket->pnr . ' saved.');
    }

    /** Ticketed / Cancelled / Expired / Void / Refunded / back to Reserved. */
    public function status(Request $request, DailySaleTicket $ticket)
    {
        $this->ensureVisible($ticket);
        $request->validate([
            'status'        => ['required', Rule::in(array_keys(DailySaleTicket::STATUSES))],
            'ticket_number' => 'nullable|string|max:255',
        ]);

        $old = $ticket->statusLabel();
        $ticket->status = $request->status;

        if (in_array($request->status, DailySaleTicket::TICKETED_STATUSES, true)) {
            $numbers = trim(preg_replace('/[\s,;]+/', ', ', (string) $request->ticket_number), ', ');
            if ($numbers !== '') {
                $ticket->ticket_number = $numbers;
            }
            if (!$ticket->ticketed_at || $request->status === 'reissue') {
                $ticket->ticketed_at = Carbon::now();
            }
        } elseif ($request->status === 'booked') {
            $ticket->ticketed_at = null; // back to Reserved: TTL alerts apply again
        }
        $ticket->save();

        $this->logActivity('status_change', 'PNR ' . $ticket->pnr . ' status changed from ' . $old . ' → ' . $ticket->statusLabel());

        return $this->done('PNR ' . $ticket->pnr . ' is now ' . $ticket->statusLabel() . '.');
    }

    public function ttl(Request $request, DailySaleTicket $ticket)
    {
        $this->ensureVisible($ticket);
        $request->validate(['ttl' => 'required|string|max:60']);
        $ttl = $this->parseOrFail($request->ttl);

        $old = PnrTracker::formatTtl($ticket->time_limit);
        $ticket->time_limit = $ttl;
        $ticket->save();

        $this->logActivity('pnr_ttl', 'PNR ' . $ticket->pnr . ' time limit changed from ' . $old . ' to ' . PnrTracker::formatTtl($ticket->time_limit));

        return $this->done('New time limit saved for ' . $ticket->pnr . '.');
    }

    public function payment(Request $request, DailySaleTicket $ticket)
    {
        $this->ensureVisible($ticket);
        $data = $request->validate([
            'amount'       => 'required|numeric|min:0.01',
            'payment_type' => 'required|in:cash,card,bank',
            'card_name'    => ['nullable', Rule::in(CardPayment::BANK_NAMES)],
            'note'         => 'nullable|string|max:500',
        ]);

        DB::transaction(function () use ($ticket, $data) {
            DailySaleTicketPayment::create([
                'daily_sale_ticket_id' => $ticket->id,
                'amount'               => $data['amount'],
                'payment_date'         => Carbon::now(PnrTracker::TIMEZONE)->toDateString(),
                'payment_method'       => ucfirst($data['payment_type']),
                'card_name'            => self::cardName($data['payment_type'], $data['card_name'] ?? null),
                'remarks'              => $data['note'] ?? 'Added in PNR Tracker',
                'payment_stage'        => 'remaining',
            ]);
            $ticket->pendings = $ticket->balanceDue() - (float) $data['amount'];
            $ticket->save();
        });

        $this->logActivity('payment_add', 'Payment ' . PnrTracker::money($data['amount']) . ' added to PNR ' . $ticket->pnr);

        return $this->done('Payment of ' . PnrTracker::money($data['amount']) . ' saved for ' . $ticket->pnr . '.');
    }

    private function validated(Request $request, ?DailySaleTicket $ticket = null): array
    {
        // Same rules as the Daily Cash Book form (App\Services\Pnr\PnrRules)
        $request->merge(['pnr' => PnrRules::normalizePnr($request->pnr)]);

        $data = $request->validate([
            'pnr'            => PnrRules::pnr($ticket, $request->pnr),
            'pax_name'       => 'required|string|max:255',
            'ttl'            => PnrRules::ttl(),
            'system'         => 'nullable|string|max:100',
            'sale_price'     => 'nullable|numeric|min:0',
            'issued_price'   => 'nullable|numeric|min:0',
            'received'       => 'nullable|numeric|min:0',
            'payment_type'   => 'nullable|in:cash,card,bank',
            'card_name'      => ['nullable', Rule::in(CardPayment::BANK_NAMES)],
            'remarks'        => 'nullable|string|max:2000',
        ] + PnrRules::trackingFields(!$ticket), PnrRules::messages()); // route + travel date required when adding

        $data['time_limit'] = $this->parseOrFail($data['ttl']);
        $data['system'] = $data['system'] ?? '';
        $data['sale_price'] = $data['sale_price'] ?? ($ticket ? $ticket->sale_price : 0);
        unset($data['ttl'], $data['received'], $data['payment_type'], $data['card_name']);

        // Issue price = what the ticket costs us (the Cash Book's "Issue Amount"); empty = 0.
        // Left unchanged when the form didn't send it.
        if (array_key_exists('issued_price', $data) || !$ticket) {
            $data['issued_price'] = (float) ($data['issued_price'] ?? 0);
        }

        return $data;
    }

    /** The card / bank account is only kept for card and bank payments. */
    private static function cardName(string $type, ?string $cardName): ?string
    {
        return in_array($type, ['card', 'bank'], true) && $cardName ? $cardName : null;
    }

    /** Staff can only open and change the PNRs they added (a colleague's PNR is "not found"). */
    private function ensureVisible(DailySaleTicket $ticket): void
    {
        abort_unless($ticket->isVisibleTo(auth()->user()), 404);
    }

    private function parseOrFail(string $value): Carbon
    {
        $ttl = TtlParser::parse($value);
        if (!$ttl) {
            throw ValidationException::withMessages(['ttl' => 'Could not read the time limit. Type it like 25/11/2026 17:00 or 25NOV 1700.']);
        }

        return $ttl;
    }

    private function done(string $message)
    {
        toastr()->success($message);

        return response()->json(['ok' => true, 'message' => $message]);
    }
}
