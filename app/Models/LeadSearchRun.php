<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadSearchRun extends Model
{
    public const ACTIVE_STATUSES = ['queued', 'running'];

    protected $fillable = [
        'status', 'queries', 'queries_total', 'queries_done', 'places_found', 'leads_new',
        'max_places_per_search', 'message', 'started_by', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'queries' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function starter()
    {
        return $this->belongsTo(User::class, 'started_by');
    }
}
