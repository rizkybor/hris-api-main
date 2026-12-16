<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Lead extends Model
{
    use LogsActivity, SoftDeletes;

    /** Follow-up pipeline, in order. */
    public const STATUSES = ['new', 'contacted', 'interested', 'not_interested', 'deal'];

    public function getActivitylogOptions(): LogOptions
    {
        // Only sales-edited fields: scraper refreshes (rating, review count,
        // last_seen_at...) would otherwise flood the activity log every run.
        return LogOptions::defaults()->logOnly(['status', 'notes', 'client_id', 'email'])->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('Lead');
    }

    protected $fillable = [
        'place_id', 'name', 'category', 'location', 'address', 'phone', 'email', 'email_source', 'email_checked_at', 'website', 'has_website',
        'rating', 'review_count', 'business_status', 'maps_url', 'status', 'notes', 'client_id',
        'first_seen_at', 'last_seen_at', 'website_detected_at',
    ];

    protected $casts = [
        'has_website' => 'boolean',
        'rating' => 'float',
        'review_count' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'website_detected_at' => 'datetime',
        'email_checked_at' => 'datetime',
        'status_changed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Stamp every follow-up status change (single edit, bulk edit, convert).
        static::saving(function (Lead $lead) {
            if ($lead->exists ? $lead->isDirty('status') : ($lead->status && $lead->status !== 'new')) {
                $lead->status_changed_at = now();
            }
        });
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    /** Indonesian mobile number (08xx / +628xx) as wa.me digits, else null (landlines can't WhatsApp). */
    public function getWhatsappNumberAttribute(): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $this->phone);
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return str_starts_with($digits, '628') ? $digits : null;
    }

    public function scopeSearch($query, $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('name', 'like', '%'.$search.'%')
                ->orWhere('phone', 'like', '%'.$search.'%')
                ->orWhere('email', 'like', '%'.$search.'%')
                ->orWhere('address', 'like', '%'.$search.'%')
                ->orWhere('notes', 'like', '%'.$search.'%');
        });
    }
}
