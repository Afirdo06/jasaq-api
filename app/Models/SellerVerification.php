<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SellerVerification extends Model
{
    protected $fillable = [
        'user_id',
        'full_name',
        'identity_number',
        'phone',
        'address',
        'bank_name',
        'bank_account_number',
        'bank_passbook',
        'portfolio_link',
        'identity_document',
        'selfie_with_id',
        'status',
        'rejection_reason',
        'seller_verified_at',
    ];

    protected $casts = [
        'seller_verified_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
