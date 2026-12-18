<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SocialPostResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'format' => $this->format,
            'title' => $this->title,
            'notes' => $this->notes,
            'caption' => $this->caption,
            'link' => $this->link,
            'targets' => $this->targets(),
            'drive_folder_url' => $this->drive_folder_url,
            'share_to_feed' => $this->share_to_feed,
            'cover_offset_ms' => $this->cover_offset_ms,
            'status' => $this->status,
            'scheduled_at' => $this->scheduled_at,
            'published_at' => $this->published_at,
            'fb_post_id' => $this->fb_post_id,
            'fb_permalink' => $this->fb_permalink,
            'ig_media_id' => $this->ig_media_id,
            'ig_permalink' => $this->ig_permalink,
            'errors' => $this->errors,
            'publish_progress' => $this->publishProgress(),
            'source' => $this->source,
            'editable' => $this->isEditable(),
            'media' => $this->whenLoaded('media', fn () => $this->media->map(fn ($m) => [
                'id' => $m->id,
                'role' => $m->role,
                'type' => $m->type,
                'name' => $m->name,
                'width' => $m->width,
                'height' => $m->height,
                'duration_ms' => $m->duration_ms,
                'size' => $m->size,
                'from_drive' => (bool) $m->drive_file_id,
                'local' => $m->isLocal(),
                'url' => $m->url(),
                'preview_url' => $m->previewUrl(),
            ])->values()),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name] : null),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
