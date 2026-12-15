<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadCategory extends Model
{
    protected $fillable = ['keyword', 'label', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];
}
