<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['chat_id', 'sender_id', 'type', 'message', 'offer_data'])]
class Message extends Model
{
    protected $table = 'chat_messages';

    protected function casts(): array
    {
        return [
            'offer_data' => 'array',
        ];
    }

    public function chat()
    {
        return $this->belongsTo(Chat::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
