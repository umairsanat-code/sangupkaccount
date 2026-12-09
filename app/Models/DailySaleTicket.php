<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

/**
 * One booking / PNR. Used by the Daily Cash Book and by the PNR Tracker.
 * time_limit = ticketing time limit (TTL): stored in UTC, read in Europe/Madrid time.
 */
class DailySaleTicket extends Model
{
    use HasFactory;

    /** Status values stored in the database => what staff see. */
    public const STATUSES = [
        'booked'   => 'Reserved',
        'issue'    => 'Ticketed',
        'reissue'  => 'Reissued',
        'cancel'   => 'Cancelled',
        'expired'  => 'Expired',
        'void'     => 'Void',
        'refunded' => 'Refunded',
    ];
    public const OPEN_STATUSES = ['booked'];
    public const TICKETED_STATUSES = ['issue', 'reissue'];
    public const CLOSED_STATUSES = ['cancel', 'expired', 'void', 'refunded'];

    protected $fillable = [
        'date', 'pnr', 'system', 'issued_price', 'time_limit', 'pax_name',
        'payment', 'payment_method', 'pendings', 'sale_price', 'remarks','ticket_number','user_id','type','status',
        'airline_id', 'route', 'travel_date', 'pax_count', 'customer_phone', 'ticketed_at',
    ];
    protected $casts = [
        'time_limit' => 'datetime', // <-- ensures Carbon instance
        'date' => 'date',
        'travel_date' => 'date',
        'ticketed_at' => 'datetime',
    ];

    public function getTimeLimitAttribute($value)
    {
        return Carbon::parse($value)->timezone('Europe/Madrid'); // always show in Spain time
    }

    public function setTimeLimitAttribute($value)
    {
        $this->attributes['time_limit'] = Carbon::parse($value, 'Europe/Madrid')->timezone('UTC');
        // always save in UTC
    }

    public function payments()
    {
        return $this->hasMany(DailySaleTicketPayment::class);
    }

    public function airline()
    {
        return $this->belongsTo(Airline::class);
    }

    /** Staff member who added the booking. */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function alertLogs()
    {
        return $this->hasMany(PnrAlertLog::class);
    }

    public function scopeOpen($query)
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    /**
     * Ticketed (or reissued) from $since on, e.g. "Ticketed this month" in the PNR Tracker. Bookings issued before
     * the "ticketed on" date existed (2026-12) don't have one: their booking date counts instead.
     */
    public function scopeTicketedSince($query, Carbon $since)
    {
        $madrid = $since->copy()->timezone('Europe/Madrid');

        return $query->whereIn('status', self::TICKETED_STATUSES)->where(function ($q) use ($madrid) {
            $q->where('ticketed_at', '>=', $madrid->copy()->timezone('UTC'))
              ->orWhere(function ($q) use ($madrid) {
                  $q->whereNull('ticketed_at')->where('date', '>=', $madrid->toDateString());
              });
        });
    }

    /**
     * Daily Cash Book + PNR Tracker (fixed rule): Admin and SuperAdmin see every member's entries, Staff only
     * the ones they added themselves (App\Support\Access::seesAllBookings).
     */
    public function scopeVisibleTo($query, User $user)
    {
        return \App\Support\Access::seesAllBookings($user) ? $query : $query->where('user_id', $user->id);
    }

    public function isVisibleTo(User $user): bool
    {
        return \App\Support\Access::seesAllBookings($user) || (int) $this->user_id === (int) $user->id;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /** Amount the customer still owes. */
    public function balanceDue(): float
    {
        if ($this->pendings !== null) {
            return (float) $this->pendings;
        }

        return max(0, (float) $this->sale_price - (float) $this->payment);
    }
}
