<?php

namespace App\Support;

use App\Models\User;

/**
 * Role-based access (Spatie laravel-permission): three roles and one permission per module or extra right.
 *
 *  - SuperAdmin: everything, always (Gate::before in AppServiceProvider); only role that edits the permissions.
 *  - Admin / Staff: what is ticked for them on the "Roles & permissions" page (role_has_permissions).
 *  - Bookings (Daily Cash Book + PNR Tracker) are a fixed rule, not a tick box: Staff see only the entries they
 *    added themselves, Admin and SuperAdmin see everyone's (seesAllBookings).
 *
 * Every page behind the `access` middleware is matched to a permission by its URL (PATHS).
 */
class Access
{
    public const SUPER_ADMIN = 'SuperAdmin';
    public const ADMIN = 'Admin';
    public const STAFF = 'Staff';

    /** Role name => label, most powerful first. */
    public const ROLES = [
        self::SUPER_ADMIN => 'Super Admin',
        self::ADMIN       => 'Admin',
        self::STAFF       => 'Staff',
    ];

    /** One permission per menu module. */
    public const MODULES = [
        'module.dashboard'         => 'Dashboard',
        'module.members'           => 'Members (add members, assign roles)',
        'module.queries'           => 'Query (Task)',
        'module.customers'         => 'Customers',
        'module.tickets'           => 'Tickets',
        'module.pnr_tracker'       => 'PNR Tracker',
        'module.pnr_settings'      => 'PNR alert settings',
        'module.cash_book'         => 'Daily Cash Book',
        'module.ticket_rebranding' => 'Ticket Rebranding',
        'module.flight_finder'     => 'Cheapest Flight Finder',
        'module.flight_finder_settings' => 'Flight Finder settings (SerpApi keys)',
        'module.visa_umrah'        => 'Visa & Umrah',
        'module.expenses'          => 'Expenses',
        'module.card_payments'     => 'Card Payments',
        'module.airlines'          => 'Airlines',
        'module.agents'            => 'Agents',
        'module.vendors'           => 'Vendors',
        'module.messages'          => 'Messages',
        'module.activity_log'      => 'Activity Log',
    ];

    /** Rights inside the modules. */
    public const EXTRAS = [
        'records.edit'      => 'Edit customers, tickets, expenses, airlines, agents and vendors',
        'records.delete'    => 'Delete customers, tickets, expenses, airlines, agents and vendors',
        'payments.clear'    => 'Clear remaining payments (Daily Cash Book)',
        'finance.view'      => 'See profit, today’s reservations and vendor balances (Dashboard, PNR Tracker)',
    ];

    /** What Staff can do to start with (the SuperAdmin can change it). Admin starts with everything. */
    public const STAFF_DEFAULTS = [
        'module.queries',
        'module.pnr_tracker',
        'module.cash_book',
        'module.ticket_rebranding',
        'module.flight_finder',
    ];

    /**
     * First URL segment(s) => permission needed. The longest match wins.
     * '*' = every logged-in user; null = SuperAdmin only. Paths not listed here are SuperAdmin only too
     * (old marketplace screens, maintenance links).
     */
    public const PATHS = [
        ''                          => 'module.dashboard',
        'home'                      => 'module.dashboard',
        'profit-and-loss-data'      => 'module.dashboard',

        'members'                   => 'module.members',
        'users'                     => 'module.members',      // users/{id}/pending-tickets (Members → Pending)
        'users/buyers'              => null,
        'users/sellers'             => null,
        'roles'                     => null,                  // Roles & permissions
        'reset-pwd'                 => '*',                   // change my own password
        'update-reset-pwd'          => '*',

        'inquiries'                 => 'module.queries',

        'teams'                     => 'module.customers',
        'getImage'                  => 'module.customers',
        'clients'                   => 'module.customers',
        'client-update'             => 'module.customers',
        'send-sms'                  => 'module.customers',
        'load-previous-chats'       => 'module.customers',

        'tickets'                   => 'module.tickets',
        'tickets-detail'            => 'module.tickets',
        'invoice'                   => 'module.tickets',
        'process-refund'            => 'module.tickets',
        'payment-clear'             => 'payments.clear',
        'payment-clear-tickets'     => 'payments.clear',

        'pnr-tracker'               => 'module.pnr_tracker',
        'pnr-tracker/settings'      => 'module.pnr_settings',

        'daily_report'              => 'module.cash_book',
        'daily-report'              => 'module.cash_book',
        'ticket'                    => 'module.cash_book',    // ticket/details, payment-history, payment/store
        'with-ticket'               => 'module.cash_book',

        'ticket-rebranding'         => 'module.ticket_rebranding',
        'flight-finder'             => 'module.flight_finder',
        'flight-finder/settings'    => 'module.flight_finder_settings',
        'visa-umrah'                => 'module.visa_umrah',
        'expenses'                  => 'module.expenses',
        'card-payments'             => 'module.card_payments',
        'airlines'                  => 'module.airlines',
        'agents'                    => 'module.agents',
        'vendors'                   => 'module.vendors',
        'get-total-purchase-amount' => 'module.vendors',

        'import_messsage'           => 'module.messages',
        'messages'                  => 'module.messages',
        'unread-messages'           => 'module.messages',
        'mark-as-read'              => 'module.messages',
        'mark-all-read'             => 'module.messages',

        'activity-log'              => 'module.activity_log',
    ];

    /** Where a user lands after login: the first of these they can open. */
    private const HOME_PAGES = [
        'module.dashboard'         => '/home',
        'module.cash_book'         => '/daily_report',
        'module.pnr_tracker'       => '/pnr-tracker',
        'module.queries'           => '/inquiries',
        'module.ticket_rebranding' => '/ticket-rebranding',
        'module.flight_finder'     => '/flight-finder',
        'module.members'           => '/members',
    ];

    /** @return array<string, string> permission => label */
    public static function permissions(): array
    {
        return self::MODULES + self::EXTRAS;
    }

    public static function label(?string $permission): string
    {
        if ($permission === null) {
            return 'this page';
        }

        return self::permissions()[$permission] ?? $permission;
    }

    /** The permission a URL path needs ('*' = any logged-in user, null = SuperAdmin only). */
    public static function permissionForPath(string $path): ?string
    {
        $segments = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));
        for ($length = min(2, count($segments)); $length >= 0; $length--) {
            $prefix = implode('/', array_slice($segments, 0, $length));
            if (array_key_exists($prefix, self::PATHS)) {
                // '' (the home page) only matches the home page itself
                if ($prefix === '' && $segments) {
                    return null;
                }

                return self::PATHS[$prefix];
            }
        }

        return null;
    }

    public static function allows(User $user, ?string $permission): bool
    {
        if ($permission === '*') {
            return true;
        }
        if ($permission === null) {
            return $user->hasRole(self::SUPER_ADMIN);
        }

        return $user->can($permission);
    }

    /** The first page this user can open, or null when their role has no modules at all. */
    public static function homeUrl(User $user): ?string
    {
        foreach (self::HOME_PAGES as $permission => $url) {
            if ($user->can($permission)) {
                return $url;
            }
        }

        return null;
    }

    public static function roleOf(User $user): ?string
    {
        foreach (array_keys(self::ROLES) as $role) {
            if ($user->hasRole($role)) {
                return $role;
            }
        }

        return null;
    }

    /**
     * Daily Cash Book + PNR Tracker entries (fixed rule): Admin and SuperAdmin see the entries of every member,
     * Staff only the ones they added themselves.
     */
    public static function seesAllBookings(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole([self::SUPER_ADMIN, self::ADMIN]);
    }

    public static function isSuperAdmin(?User $user): bool
    {
        return $user !== null && $user->hasRole(self::SUPER_ADMIN);
    }

    /** Roles this user may give to members: an Admin can't create SuperAdmins. */
    public static function assignableRoles(User $actor): array
    {
        return self::isSuperAdmin($actor)
            ? array_keys(self::ROLES)
            : [self::ADMIN, self::STAFF];
    }
}
