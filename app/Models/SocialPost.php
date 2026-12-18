<?php

namespace App\Models;

use App\Jobs\PublishSocialPostJob;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A content-calendar entry for the Facebook Page and/or Instagram, as Feed
 * (one image/video or a carousel), Reels, or Story.
 *
 * draft -> scheduled -> publishing -> published | partial | failed, or
 * cancelled. "partial" = one target went out, the other failed; publishing
 * again only retries the target without an id, so nothing goes out twice.
 * A published post without ids was posted by hand (e.g. imported from the
 * old content-calendar sheet).
 */
class SocialPost extends Model
{
    public const TARGETS = ['facebook', 'instagram'];

    public const FORMATS = ['feed', 'reels', 'story'];

    public const STATUSES = ['draft', 'scheduled', 'publishing', 'published', 'partial', 'failed', 'cancelled'];

    /** Statuses whose content can still be changed. */
    public const EDITABLE = ['draft', 'scheduled', 'failed', 'cancelled'];

    public const IMAGE_DISK = 'public';

    protected $fillable = [
        'format', 'title', 'notes', 'caption', 'link', 'targets', 'drive_folder_url', 'share_to_feed',
        'cover_offset_ms', 'status', 'scheduled_at', 'published_at', 'fb_post_id', 'fb_permalink',
        'ig_media_id', 'ig_permalink', 'progress', 'errors', 'source', 'import_key', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'targets' => 'array',
        'progress' => 'array',
        'errors' => 'array',
        'share_to_feed' => 'boolean',
        'cover_offset_ms' => 'integer',
        'scheduled_at' => 'datetime',
        'published_at' => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function media(): HasMany
    {
        return $this->hasMany(SocialPostMedia::class)->orderBy('position')->orderBy('id');
    }

    /** Media posted as slides/frames/the video (the Reels cover excluded). */
    public function items()
    {
        return $this->media->where('role', 'item')->values();
    }

    public function cover(): ?SocialPostMedia
    {
        return $this->media->firstWhere('role', 'cover');
    }

    public function targets(): array
    {
        return array_values(array_intersect(self::TARGETS, $this->targets ?? []));
    }

    /** Targets still waiting to be posted (no id from Meta yet). */
    public function pendingTargets(): array
    {
        return array_values(array_filter($this->targets(), fn ($t) => $t === 'facebook' ? ! $this->fb_post_id : ! $this->ig_media_id));
    }

    /**
     * While publishing: where each target stands, for the progress bar.
     * state: done | failed | preparing (copying media from Drive) |
     * processing (Instagram is processing the video) | sending.
     */
    public function publishProgress(): ?array
    {
        if ($this->status !== 'publishing') {
            return null;
        }

        $progress = $this->progress ?? [];
        $errors = $progress['errors'] ?? [];
        $preparing = $this->relationLoaded('media') && $this->media->contains(fn ($m) => ! $m->isLocal());
        $igProcessing = collect($progress['ig']['units'] ?? [])->contains(fn ($u) => ! $u['media'] && ($u['container'] || $u['children']));

        return [
            'started_at' => $progress['started_at'] ?? null,
            'rounds' => (int) ($progress['rounds'] ?? 0),
            'max_rounds' => PublishSocialPostJob::MAX_ROUNDS,
            'meta_status' => $progress['ig']['status'] ?? null,
            'retry_at' => $progress['retry_at'] ?? null, // paused on Meta's hourly call limit
            'steps' => array_map(fn ($target) => [
                'target' => $target,
                'state' => match (true) {
                    ! in_array($target, $this->pendingTargets(), true) => 'done',
                    isset($errors[$target]) => 'failed',
                    $preparing => 'preparing',
                    $target === 'instagram' && $igProcessing => 'processing',
                    default => 'sending',
                },
            ], $this->targets()),
        ];
    }

    /** Instagram video still to send: Meta processes it for minutes, polled from the queue. */
    public function needsBackgroundQueue(): bool
    {
        return in_array('instagram', $this->pendingTargets(), true) && $this->items()->contains('type', 'video');
    }

    public function hasSentSomething(): bool
    {
        return filled($this->fb_post_id) || filled($this->ig_media_id);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE, true) && ! $this->hasSentSomething();
    }
}
