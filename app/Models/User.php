<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Support\Str;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'role',
        'status',
        'avatar',
        'phone',
        'bio',
        'seller_verified_at',
        'buyer_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at'    => 'datetime',
            'email_otp_expires_at' => 'datetime',
            'seller_verified_at'   => 'datetime',
            'buyer_verified_at'    => 'datetime',
            'password'             => 'hashed',
        ];
    }

    public function getUsernameAttribute($value): string
    {
        if ($value) return $value;
        if (!empty($this->attributes['name'])) return Str::slug($this->attributes['name'], '_');
        return Str::before($this->attributes['email'] ?? '', '@');
    }

    public function services()
    {
        return $this->hasMany(Service::class, 'seller_id');
    }

    public function orders()
    {
        return $this->hasMany(Order::class, 'buyer_id');
    }

    public function sellerOrders()
    {
        return $this->hasMany(Order::class, 'seller_id');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    public function sellerBalance()
    {
        return $this->hasOne(SellerBalance::class);
    }

    public function transactions()
    {
        return $this->hasMany(TransactionHistory::class);
    }

    public function sellerVerification()
    {
        return $this->hasOne(SellerVerification::class);
    }

    public function buyerVerification()
    {
        return $this->hasOne(BuyerVerification::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class, 'buyer_id');
    }

    public function bankAccounts()
    {
        return $this->hasMany(SellerBankAccount::class, 'seller_id');
    }

    public function settlements()
    {
        return $this->hasMany(Settlement::class, 'seller_id');
    }

}

