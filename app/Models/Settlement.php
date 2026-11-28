<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['order_id', 'seller_id', 'bank_account_id', 'amount', 'platform_fee', 'net_amount', 'status', 'transfer_reference', 'failure_reason', 'transferred_at', 'failed_at'])]
class Settlement extends Model
{
    protected $casts = [
        'amount' => 'decimal:2',
        'platform_fee' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'transferred_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function bankAccount()
    {
        return $this->belongsTo(SellerBankAccount::class, 'bank_account_id');
    }
}
