<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One contact moment with a lead or a client (call, WhatsApp, email,
 * meeting or a plain note), optionally with the next follow-up date.
 * Exactly one of lead_id / client_id is set.
 */
class CrmActivity extends Model
{
    public const TYPES = ['call', 'whatsapp', 'email', 'meeting', 'note'];

    /** Follow-up "today" and reminders follow office time. */
    public const TIMEZONE = 'Asia/Jakarta';

    protected $fillable = [
        'lead_id',
        'client_id',
        'type',
        'occurred_at',
        'notes',
        'follow_up_at',
        'follow_up_note',
        'follow_up_done_at',
        'follow_up_notified_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'follow_up_at' => 'datetime',
            'follow_up_done_at' => 'datetime',
            'follow_up_notified_at' => 'datetime',
        ];
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Follow-ups still waiting to be done. */
    public function scopeOpenFollowUp(Builder $query): Builder
    {
        return $query->whereNotNull('follow_up_at')->whereNull('follow_up_done_at');
    }
}
