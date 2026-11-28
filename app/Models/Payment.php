<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['order_id', 'midtrans_order_id', 'payment_type', 'transaction_id', 'gross_amount', 'transaction_status', 'escrow_status', 'payment_time', 'escrow_released_at', 'payout_status', 'payout_transferred_at', 'payload'])]
class Payment extends Model
{
    protected $casts = [
        'gross_amount' => 'decimal:2',
        'payload' => 'array',
        'payment_time' => 'datetime',
        'escrow_released_at' => 'datetime',
        'payout_transferred_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
