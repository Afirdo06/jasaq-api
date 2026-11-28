<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'icon', 'status'];

    public function services()
    {
        return $this->hasMany(Service::class);
    }
}
