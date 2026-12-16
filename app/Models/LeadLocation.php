<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadLocation extends Model
{
    protected $fillable = ['name', 'niche', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];
}
