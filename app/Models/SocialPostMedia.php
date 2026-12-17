<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * One image/video of a post, in order. Media picked from Google Drive keep
 * the Drive file id and are copied to OPUS storage before publishing
 * (Instagram fetches them from a public OPUS URL).
 */
class SocialPostMedia extends Model
{
    protected $table = 'social_post_media';

    protected $fillable = [
        'social_post_id', 'position', 'role', 'type', 'name', 'mime', 'size',
        'width', 'height', 'duration_ms', 'drive_file_id', 'path',
    ];

    protected $casts = [
        'position' => 'integer',
        'size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'duration_ms' => 'integer',
    ];

    public function post(): BelongsTo
    {
        return $this->belongsTo(SocialPost::class, 'social_post_id');
    }

    public function isLocal(): bool
    {
        return filled($this->path);
    }

    public function url(): ?string
    {
        return $this->path ? Storage::disk(SocialPost::IMAGE_DISK)->url($this->path) : null;
    }

    public function localPath(): ?string
    {
        return $this->path ? Storage::disk(SocialPost::IMAGE_DISK)->path($this->path) : null;
    }

    /** Preview for the backoffice: the local copy, else Drive's thumbnail (public files). */
    public function previewUrl(): ?string
    {
        if ($this->path && $this->type === 'image') {
            return $this->url();
        }

        return $this->drive_file_id ? 'https://drive.google.com/thumbnail?id='.urlencode($this->drive_file_id).'&sz=w600' : null;
    }

    public function ratio(): ?float
    {
        return $this->width && $this->height ? $this->width / $this->height : null;
    }

    public function deleteFile(): void
    {
        if ($this->path) {
            Storage::disk(SocialPost::IMAGE_DISK)->delete($this->path);
        }
    }
}
