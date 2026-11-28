<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Attributes\Fillable;

#[Fillable(['service_id', 'url', 'is_cover'])]
class ServiceImage extends Model
{
    public function service()
    {
        return $this->belongsTo(Service::class);
    }
}
