<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['order_id', 'seller_id', 'buyer_id', 'invoice_number', 'amount', 'due_date', 'status', 'issued_at', 'paid_at'])]
class Invoice extends Model
{
    protected $casts = [
        'amount' => 'decimal:2',
        'due_date' => 'datetime',
        'issued_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function buyer()
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }
}
