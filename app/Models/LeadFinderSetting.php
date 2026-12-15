<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadFinderSetting extends Model
{
    protected $fillable = ['apify_token', 'apify_username', 'max_places_per_search', 'wa_template', 'email_subject', 'email_template', 'updated_by'];

    protected $casts = [
        'apify_token' => 'encrypted',
        'max_places_per_search' => 'integer',
    ];

    protected $hidden = ['apify_token'];

    /** The single settings row (created on first use). */
    public static function current(): self
    {
        return static::query()->first() ?? new static;
    }

    /** Token in use: backoffice setting first, then APIFY_TOKEN from .env. */
    public static function apifyToken(): ?string
    {
        return rescue(fn () => static::current()->apify_token, null, false) ?: config('services.apify.token');
    }

    public static function maxPlacesPerSearch(): int
    {
        return (int) (rescue(fn () => static::current()->max_places_per_search, null, false) ?: config('services.apify.max_places_per_search', 10));
    }
}
