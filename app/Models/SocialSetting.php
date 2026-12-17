<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The Facebook Page + Instagram business account OPUS posts to (single row).
 * The Page token comes from a long-lived user token, so it does not expire
 * unless the password changes or the app is removed from the Page.
 */
class SocialSetting extends Model
{
    protected $fillable = [
        'meta_app_id', 'meta_app_secret', 'page_id', 'page_name', 'page_access_token',
        'ig_user_id', 'ig_username', 'connected_at', 'google_api_key', 'updated_by',
    ];

    protected $casts = [
        'meta_app_secret' => 'encrypted',
        'page_access_token' => 'encrypted',
        'google_api_key' => 'encrypted',
        'connected_at' => 'datetime',
    ];

    protected $hidden = ['meta_app_secret', 'page_access_token', 'google_api_key'];

    public static function current(): self
    {
        return static::query()->first() ?? new static;
    }

    /** App ID in use: backoffice setting first, then META_APP_ID from .env. */
    public function appId(): ?string
    {
        return $this->meta_app_id ?: config('services.meta.app_id');
    }

    public function appSecret(): ?string
    {
        return rescue(fn () => $this->meta_app_secret, null, false) ?: config('services.meta.app_secret');
    }

    public function pageToken(): ?string
    {
        return rescue(fn () => $this->page_access_token, null, false);
    }

    /** Google API key (Drive + Sheets, read-only public files): backoffice first, then GOOGLE_API_KEY. */
    public function googleApiKey(): ?string
    {
        return rescue(fn () => $this->google_api_key, null, false) ?: config('services.google_drive.api_key');
    }

    public function isConnected(): bool
    {
        return filled($this->page_id) && filled($this->pageToken());
    }
}
