<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['order_code', 'buyer_id', 'seller_id', 'service_id', 'total_price', 'escrow_amount', 'status', 'payment_status', 'escrow_status', 'deadline', 'escrow_released_at', 'notes', 'work_stage', 'started_at', 'revision_limit', 'revision_count', 'delivery_note', 'delivery_file', 'delivered_at', 'revision_note', 'revision_requested_at'])]
class Order extends Model
{
    protected $casts = [
        'total_price' => 'decimal:2',
        'escrow_amount' => 'decimal:2',
        'deadline' => 'datetime',
        'escrow_released_at' => 'datetime',
        'started_at' => 'datetime',
        'delivered_at' => 'datetime',
        'revision_requested_at' => 'datetime',
    ];

    public function buyer()
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function transactionHistories()
    {
        return $this->hasMany(TransactionHistory::class);
    }

    public function settlement()
    {
        return $this->hasOne(Settlement::class);
    }

    public function invoice()
    {
        return $this->hasOne(Invoice::class);
    }
}
