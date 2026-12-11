<?php

namespace App\Services\Pnr;

use App\Models\Airline;
use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use Illuminate\Validation\Rule;

/**
 * Rules and dropdown lists shared by the two places where a booking is created or edited:
 * the PNR Tracker pop-up and the Daily Cash Book form. Both save the same daily_sale_tickets row.
 */
class PnrRules
{
    public static function normalizePnr(?string $pnr): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $pnr));
    }

    /**
     * PNR: 5–20 letters/digits, and the same PNR can't be open twice (a cancelled/expired one may be booked again).
     * When an existing booking is saved with its PNR unchanged, the format isn't re-checked (old data).
     */
    public static function pnr(?DailySaleTicket $ticket = null, ?string $newPnr = null): array
    {
        $rules = [
            'required', 'max:20',
            Rule::unique('daily_sale_tickets', 'pnr')
                ->ignore(optional($ticket)->id)
                ->where(function ($q) {
                    $q->whereNotIn('status', DailySaleTicket::CLOSED_STATUSES);
                }),
        ];
        if (!$ticket || self::normalizePnr($newPnr) !== self::normalizePnr($ticket->pnr)) {
            $rules[] = 'regex:/^[A-Z0-9]{5,20}$/';
        }

        return $rules;
    }

    public static function messages(): array
    {
        return [
            'pnr.regex'            => 'The PNR must be 5 to 20 letters or digits.',
            'pnr.unique'           => 'This PNR is already open in the PNR Tracker (it may have been added by a colleague).',
            'route.required'       => 'Add the route (e.g. BCN ISB).',
            'travel_date.required' => 'Add the travel date: the PNR reminders are based on it.',
        ];
    }

    /**
     * The PNR-tracking fields (both forms). A new booking must have its route and travel date, because the
     * travel-date reminders are based on them. Editing an older booking that has neither still saves.
     */
    public static function trackingFields(bool $creating = false): array
    {
        $required = $creating ? 'required' : 'nullable';

        return [
            'airline_id'     => 'nullable|exists:airlines,id',
            'route'          => $required . '|string|max:100',
            'travel_date'    => $required . '|date',
            'pax_count'      => 'nullable|integer|min:1|max:99',
            'customer_phone' => 'nullable|string|max:60',
        ];
    }

    /** Validation rule for a typed time limit (25/11/2026 17:00, 25NOV 1700, 2026-11-25T17:00 …). */
    public static function ttl(): array
    {
        return ['required', 'string', 'max:60', function ($attribute, $value, $fail) {
            if (!TtlParser::parse($value)) {
                $fail('Could not read the time limit. Type it like 25/11/2026 17:00 or 25NOV 1700.');
            }
        }];
    }

    /** Dropdown lists for the forms. */
    public static function lists(): array
    {
        return [
            'airlines' => Airline::orderBy('name')->get(['id', 'name', 'country']),
            'systems'  => self::bookingSystems(),
        ];
    }

    /** Booking systems / channels (edited in PNR alert settings). */
    public static function bookingSystems(): array
    {
        return preg_split('/\r?\n/', trim((string) AppSetting::get('pnr.booking_systems', '')), -1, PREG_SPLIT_NO_EMPTY);
    }
}
