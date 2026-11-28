<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['seller_id', 'bank_name', 'account_number', 'account_holder_name', 'account_type', 'is_primary', 'is_verified', 'verified_at'])]
class SellerBankAccount extends Model
{
    protected $casts = [
        'is_primary' => 'boolean',
        'is_verified' => 'boolean',
        'verified_at' => 'datetime',
    ];

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function settlements()
    {
        return $this->hasMany(Settlement::class, 'bank_account_id');
    }
}
