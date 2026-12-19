<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadFinderSetting extends Model
{
    protected $fillable = [
        'apify_token', 'apify_username', 'max_places_per_search',
        'serper_api_key', 'serper_usage_count',
        'wa_template', 'email_subject', 'email_template', 'updated_by',
        'priority_website', 'priority_contact',
        'follow_up_cadence', 'weekly_targets',
    ];

    /** Priority rule options: website any|without|with, contact any|phone|email. */
    public const PRIORITY_WEBSITE = ['any', 'without', 'with'];

    public const PRIORITY_CONTACT = ['any', 'phone', 'email'];

    protected $casts = [
        'apify_token' => 'encrypted',
        'max_places_per_search' => 'integer',
        'serper_api_key' => 'encrypted',
        'serper_usage_count' => 'integer',
        'follow_up_cadence' => 'array',
        'weekly_targets' => 'array',
    ];

    protected $hidden = ['apify_token', 'serper_api_key'];

    /**
     * Which leads count as priority (Leads report, default list order).
     *
     * @return array{website: string, contact: string}
     */
    public static function priorityRule(): array
    {
        $setting = rescue(fn () => static::current(), null, false);
        $website = $setting?->priority_website;
        $contact = $setting?->priority_contact;

        return [
            'website' => in_array($website, self::PRIORITY_WEBSITE, true) ? $website : 'any',
            'contact' => in_array($contact, self::PRIORITY_CONTACT, true) ? $contact : 'any',
        ];
    }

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

    /** Serper key in use: backoffice setting first, then SERPER_API_KEY from .env. */
    public static function serperApiKey(): ?string
    {
        return rescue(fn () => static::current()->serper_api_key, null, false) ?: config('services.serper.api_key');
    }

    /** Lifetime query count spent against Serper's one-time free quota. */
    public static function serperUsageCount(): int
    {
        return (int) rescue(fn () => static::current()->serper_usage_count, 0, false);
    }
}
