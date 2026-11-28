<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BuyerVerification extends Model
{
    protected $fillable = [
        'user_id',
        'full_name',
        'identity_number',
        'phone',
        'address',
        'identity_document',
        'selfie_with_id',
        'status',
        'rejection_reason',
        'buyer_verified_at',
    ];

    protected $casts = [
        'buyer_verified_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
