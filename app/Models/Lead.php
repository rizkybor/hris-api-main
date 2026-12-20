<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Lead extends Model
{
    use LogsActivity, SoftDeletes;

    /** Follow-up pipeline, in order; "not_interested" is the way out at any stage. */
    public const STATUSES = ['new', 'contacted', 'interested', 'qualified', 'proposal', 'deal', 'not_interested'];

    /**
     * Funnel stages and the column holding the date a lead first reached
     * each one. Reaching a stage also stamps the ones before it.
     */
    public const FUNNEL = [
        'contacted' => 'contacted_at',
        'interested' => 'interested_at',
        'qualified' => 'qualified_at',
        'proposal' => 'proposal_at',
        'deal' => 'won_at',
    ];

    /**
     * Where leads come from. A suggestion list, not a rule: any short text
     * is accepted (e.g. the name of an event).
     */
    public const SOURCES = ['google_maps', 'google_search', 'import', 'referral', 'website', 'instagram', 'whatsapp', 'event', 'other'];

    /** Why a lead was lost (status "not_interested"); free text accepted too. */
    public const LOST_REASONS = ['no_need', 'budget', 'has_vendor', 'timing', 'no_response', 'not_decision_maker', 'other'];

    /** What makes a lead "Berkualitas" (checklist, a guide rather than a gate). */
    public const QUALIFICATION = ['need', 'decision_maker', 'budget', 'timeline'];

    public function getActivitylogOptions(): LogOptions
    {
        // Only sales-edited fields: scraper refreshes (rating, review count,
        // last_seen_at...) would otherwise flood the activity log every run.
        return LogOptions::defaults()->logOnly(['status', 'notes', 'client_id', 'email', 'contact_name', 'source', 'lost_reason'])->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('Lead');
    }

    protected $fillable = [
        'place_id', 'name', 'category', 'location', 'address', 'phone', 'email', 'email_source', 'email_checked_at', 'website', 'has_website',
        'contact_name', 'contact_role', 'contact_phone', 'contact_email', 'contact_linkedin',
        'rating', 'review_count', 'business_status', 'maps_url', 'status', 'notes', 'qualification', 'client_id',
        'source', 'lost_reason', 'lost_note',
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
        'qualification' => 'array',
        'contacted_at' => 'datetime',
        'interested_at' => 'datetime',
        'qualified_at' => 'datetime',
        'proposal_at' => 'datetime',
        'won_at' => 'datetime',
        'lost_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Stamp every follow-up status change (single edit, bulk edit, convert).
        static::saving(function (Lead $lead) {
            if ($lead->exists ? $lead->isDirty('status') : ($lead->status && $lead->status !== 'new')) {
                $lead->status_changed_at = now();
                $lead->stampFunnel();
            }
            // Lost since when; a lead that comes back drops its lost reason.
            if ($lead->status === 'not_interested') {
                $lead->lost_at ??= now();
            } elseif ($lead->lost_at || $lead->lost_reason || $lead->lost_note) {
                $lead->lost_at = $lead->lost_reason = $lead->lost_note = null;
            }
        });
    }

    /** Dates the stage reached now and any earlier ones not reached before. */
    public function stampFunnel(): void
    {
        $reached = $this->status === 'not_interested' ? 'contacted' : $this->status;
        $stages = array_keys(self::FUNNEL);
        $upTo = array_search($reached, $stages, true);
        if ($upTo === false) {
            return;
        }
        foreach (array_slice(self::FUNNEL, 0, $upTo + 1) as $column) {
            $this->{$column} ??= now();
        }
    }

    /**
     * The lead with this phone or email (business or contact person), to
     * avoid a second lead for someone already in the list. Phones match on
     * their last 9 digits, whatever the formatting.
     */
    public static function findByContact(?string $phone, ?string $email): ?self
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        $tail = strlen($digits) >= 9 ? substr($digits, -9) : null;
        $email = filled($email) ? mb_strtolower(trim($email)) : null;
        if (! $tail && ! $email) {
            return null;
        }
        $clean = fn (string $column) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, ' ', ''), '-', ''), '+', ''), '.', ''), '(', ''), ')', '')";

        return self::query()
            ->where(function ($q) use ($tail, $email, $clean) {
                if ($email) {
                    $q->orWhereRaw('LOWER(email) = ?', [$email])->orWhereRaw('LOWER(contact_email) = ?', [$email]);
                }
                if ($tail) {
                    $q->orWhereRaw($clean('phone').' LIKE ?', ['%'.$tail])->orWhereRaw($clean('contact_phone').' LIKE ?', ['%'.$tail]);
                }
            })
            ->orderBy('id')
            ->first();
    }

    /** Source guessed from the place id: Serper = Google search, "manual-" = typed in the import template. */
    public static function sourceForPlaceId(?string $placeId): string
    {
        return match (true) {
            str_starts_with((string) $placeId, 'serper:') => 'google_search',
            str_starts_with((string) $placeId, 'manual-') => 'import',
            str_starts_with((string) $placeId, 'inbound-') => 'website',
            str_starts_with((string) $placeId, 'added-') => 'other',
            default => 'google_maps',
        };
    }

    /** Ticked checklist items, e.g. 3 of 4. */
    public function qualificationScore(): int
    {
        return count(array_filter(array_intersect_key($this->qualification ?? [], array_flip(self::QUALIFICATION))));
    }

    public function activities()
    {
        return $this->hasMany(CrmActivity::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    /** Indonesian mobile number (08xx / +628xx) as wa.me digits, else null (landlines can't WhatsApp). */
    public function getWhatsappNumberAttribute(): ?string
    {
        return self::waDigits($this->phone);
    }

    /** The decision maker's own WhatsApp, when their number is a mobile one. */
    public function getContactWhatsappAttribute(): ?string
    {
        return self::waDigits($this->contact_phone);
    }

    private static function waDigits(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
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
                ->orWhere('contact_name', 'like', '%'.$search.'%')
                ->orWhere('address', 'like', '%'.$search.'%')
                ->orWhere('notes', 'like', '%'.$search.'%');
        });
    }
}
