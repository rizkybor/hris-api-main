<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadCategory extends Model
{
    /** 'sme' = Google Maps leads, 'b2b' = niche leads via Serper (distributor, supplier, dst). */
    protected $fillable = ['keyword', 'label', 'niche', 'is_active', 'wa_template', 'email_subject', 'email_template'];

    protected $casts = ['is_active' => 'boolean'];
}
