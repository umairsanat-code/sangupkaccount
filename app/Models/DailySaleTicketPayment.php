<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DailySaleTicketPayment extends Model
{
    use HasFactory;
    protected $fillable = [
        'daily_sale_ticket_id',
        'amount',
        'payment_date',
        'payment_method',
        'card_name',      // card / bank account for card and bank payments (CardPayment::BANK_NAMES)
        'remarks',
        'payment_stage',  // first, second, remaining (was silently dropped before it was listed here)
    ];

    public function ticket()
    {
        return $this->belongsTo(DailySaleTicket::class);
    }
}
