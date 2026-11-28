<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['user_id', 'nik', 'bio', 'documents', 'status'])]
class SellerApplication extends Model
{
    protected function casts(): array
    {
        return [
            'documents' => 'array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
