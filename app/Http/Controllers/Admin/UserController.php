<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Profit;
use App\Models\Sale;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Members: every member with their role (SuperAdmin, Admin, Staff). Whoever has the Members permission can add
 * members, change their role, edit, ban and delete them, with these limits:
 *  - only a SuperAdmin can change, ban or delete a SuperAdmin, or make someone SuperAdmin;
 *  - nobody changes their own role or bans / deletes themselves;
 *  - the last active SuperAdmin always stays;
 *  - a member who has bookings or other records can't be deleted (ban them instead, so their records keep a name).
 */
class UserController extends Controller
{
    use LogsActivity;

    /** Tables that point to a member: delete is refused while any of these has rows for them. */
    private const RECORDS = [
        'daily_sale_tickets'  => 'user_id',
        'inquiries'           => 'user_id',
        'card_payments'       => 'user_id',
        'visa_umrah_bookings' => 'created_by',
        'agencies'            => 'created_by',
    ];

    public function index()
    {
        $actor = auth()->user();
        $rank = array_flip(array_keys(Access::ROLES));

        $users = User::with('roles')->whereIn('status', ['Active', 'Banned'])->get()
            ->sortBy(function ($user) use ($rank) {
                return sprintf('%d %s', $rank[Access::roleOf($user)] ?? 9, strtolower($user->firstName . ' ' . $user->lastName));
            })->values();

        // Sales / earning / tickets per member (old Tickets module, matched by author name)
        $users = $users->map(function ($user) {
            $authorName = $user->firstName . ' ' . $user->lastName;
            $tickets = Ticket::where('author_name', $authorName)->get();

            $totalSales = 0;
            $totalProfit = 0;
            foreach ($tickets as $ticket) {
                $salesSum = Sale::where('ticket_id', $ticket->id)->sum('sale_price');
                $profitSum = Profit::whereHas('sale', function ($query) use ($ticket) {
                    $query->where('ticket_id', $ticket->id);
                })->sum('profit_amount');

                $totalSales += $salesSum;
                $totalProfit += $profitSum;
            }

            $user->total_tickets = $tickets->count();
            $user->total_sales = $totalSales;
            $user->total_profit = $totalProfit;
            $user->role_name = Access::roleOf($user);

            return $user;
        });

        return view('admin.users.buyers.buyer', [
            'users'      => $users,
            'actor'      => $actor,
            'roleLabels' => Access::ROLES,
            'assignable' => Access::assignableRoles($actor),
            'isSuper'    => Access::isSuperAdmin($actor),
        ]);
    }

    public function store(Request $request)
    {
        $actor = $request->user();
        $data = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name'  => 'required|string|max:255',
            'email'      => 'required|email|max:255|unique:users,email',
            'password'   => 'required|string|min:6|confirmed',
            'role'       => ['required', Rule::in(Access::assignableRoles($actor))],
        ], [
            'role.in' => 'Only a Super Admin can make someone Super Admin.',
        ]);

        $user = User::create([
            'firstName' => $data['first_name'],
            'lastName'  => $data['last_name'],
            'email'     => $data['email'],
            'password'  => bcrypt($data['password']),
        ]);
        $user->syncRoles([$data['role']]);

        $this->logActivity('member_add', 'Member ' . $this->nameOf($user) . ' added as ' . Access::ROLES[$data['role']]);

        return response()->json(['message' => $this->nameOf($user) . ' added as ' . Access::ROLES[$data['role']] . '.']);
    }

    /** Data for the edit pop-up (never the password hash). */
    public function edit($id)
    {
        $user = User::findOrFail($id);
        $this->ensureCanManage($user);

        return response()->json([
            'id'        => $user->id,
            'firstName' => $user->firstName,
            'lastName'  => $user->lastName,
            'email'     => $user->email,
            'role'      => Access::roleOf($user),
        ]);
    }

    public function update(Request $request, $id)
    {
        $actor = $request->user();
        $user = User::findOrFail($id);
        $this->ensureCanManage($user);

        $data = $request->validate([
            'firstName' => 'required|string|max:255',
            'lastName'  => 'required|string|max:255',
            'email'     => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password'  => 'nullable|string|min:6|confirmed',
            'role'      => ['nullable', Rule::in(Access::assignableRoles($actor))],
        ], [
            'role.in' => 'Only a Super Admin can make someone Super Admin.',
        ]);

        $newRole = $data['role'] ?? null;
        $oldRole = Access::roleOf($user);
        if ($newRole && $newRole !== $oldRole) {
            if ($user->is($actor)) {
                return $this->refuse('You can’t change your own role. Ask another admin.');
            }
            if ($oldRole === Access::SUPER_ADMIN && $this->isLastSuperAdmin($user)) {
                return $this->refuse('This is the only Super Admin. Make someone else Super Admin first.');
            }
        }

        $user->firstName = $data['firstName'];
        $user->lastName = $data['lastName'];
        $user->email = $data['email'];
        if (!empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }
        $user->save();

        $changes = 'details updated';
        if ($newRole && $newRole !== $oldRole) {
            $user->syncRoles([$newRole]);
            $changes = 'role changed from ' . (Access::ROLES[$oldRole] ?? 'none') . ' to ' . Access::ROLES[$newRole];
        }
        $this->logActivity('member_edit', 'Member ' . $this->nameOf($user) . ': ' . $changes);

        return response()->json(['message' => $this->nameOf($user) . ': ' . $changes . '.']);
    }

    /** Ban / activate. A banned member can't sign in and is signed out at once. */
    public function toggleStatus($id)
    {
        $user = User::findOrFail($id);
        $this->ensureCanManage($user);

        $banning = $user->status === 'Active';
        if ($banning && $user->is(auth()->user())) {
            return $this->refuse('You can’t ban yourself.');
        }
        if ($banning && $user->hasRole(Access::SUPER_ADMIN) && $this->isLastSuperAdmin($user)) {
            return $this->refuse('This is the only Super Admin, so it can’t be banned.');
        }

        $user->status = $banning ? 'Banned' : 'Active';
        $user->save();
        $this->logActivity('member_status', 'Member ' . $this->nameOf($user) . ' ' . ($banning ? 'banned' : 'activated'));

        return response()->json(['message' => $this->nameOf($user) . ' is now ' . ($banning ? 'banned' : 'active') . '.']);
    }

    public function destroy($id)
    {
        $user = User::findOrFail($id);
        $this->ensureCanManage($user);

        if ($user->is(auth()->user())) {
            return $this->refuse('You can’t delete yourself.');
        }
        if ($user->hasRole(Access::SUPER_ADMIN) && $this->isLastSuperAdmin($user)) {
            return $this->refuse('This is the only Super Admin, so it can’t be deleted.');
        }
        $records = $this->recordsOf($user);
        if ($records > 0) {
            return $this->refuse($this->nameOf($user) . ' has ' . $records . ' ' . ($records === 1 ? 'booking or record' : 'bookings or records')
                . ' in the app, so they can’t be deleted (their records would lose their name). Ban them instead.');
        }

        $name = $this->nameOf($user);
        DB::transaction(function () use ($user) {
            $user->syncRoles([]);
            $user->syncPermissions([]);
            $user->delete();
        });
        $this->logActivity('member_delete', 'Member ' . $name . ' deleted');

        return response()->json(['message' => $name . ' was deleted.']);
    }

    public function getPendingTickets(Request $request, $userId)
    {
        $user = User::findOrFail($userId);
        $authorName = $user->firstName . ' ' . $user->lastName;

        $tickets = Ticket::with('customer')
            ->where('author_name', $authorName)
            ->whereHas('sales', function ($query) {
                $query->where('pending_amount', '>', 0);
            })
            ->with(['sales' => function ($query) {
                $query->where('pending_amount', '>', 0);
            }])
            ->latest()
            ->get();

        // Total pending
        $totalPendingAmount = $tickets->flatMap->sales->sum('pending_amount');

        // Format response
        $response = [];
        foreach ($tickets as $ticket) {
            foreach ($ticket->sales as $sale) {
                $response[] = [
                    'customer'       => $ticket->customer->name ?? 'N/A',
                    'ticket_number'  => $ticket->ticket_number,
                    'issue_price'    => $ticket->purchase_price,
                    'sale_price'     => $sale->sale_price,
                    'paid'           => $sale->total_amount_paid,
                    'pending'        => $sale->pending_amount,
                    'sale_date'      => $ticket->pnr,
                    'profit'         => $sale->sale_price - $ticket->purchase_price,
                ];
            }
        }

        // If request is AJAX → return JSON
        if ($request->ajax()) {
            return datatables()->of($response)->make(true);
        }

        // Else return Blade
        return view('admin.users.buyers.pending', [
            'userId' => $userId,
            'totalPendingAmount' => $totalPendingAmount,
        ]);
    }

    /** Only a SuperAdmin may change a SuperAdmin. */
    private function ensureCanManage(User $user): void
    {
        abort_if(
            $user->hasRole(Access::SUPER_ADMIN) && !Access::isSuperAdmin(auth()->user()),
            403,
            'Only a Super Admin can change, ban or delete a Super Admin.'
        );
    }

    private function isLastSuperAdmin(User $user): bool
    {
        return !User::role(Access::SUPER_ADMIN)->where('status', 'Active')->where('id', '!=', $user->id)->exists();
    }

    private function recordsOf(User $user): int
    {
        $count = 0;
        foreach (self::RECORDS as $table => $column) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                $count += DB::table($table)->where($column, $user->id)->count();
            }
        }

        return $count;
    }

    private function nameOf(User $user): string
    {
        return trim($user->firstName . ' ' . $user->lastName);
    }

    private function refuse(string $message)
    {
        return response()->json(['message' => $message], 422);
    }
}
