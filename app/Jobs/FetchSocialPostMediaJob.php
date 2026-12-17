<?php

namespace App\Jobs;

use App\Models\SocialPost;
use App\Services\Social\SocialMediaStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Copies a scheduled post's Google Drive files into OPUS ahead of time, so a
 * Drive file moved/deleted later doesn't break the scheduled post. Failures
 * are only logged: publishing tries again and reports the error.
 */
class FetchSocialPostMediaJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $postId) {}

    public function handle(SocialMediaStore $store): void
    {
        $post = SocialPost::with('media')->find($this->postId);
        if (! $post || ! in_array($post->status, ['scheduled', 'draft'], true)) {
            return;
        }

        foreach ($post->media as $media) {
            try {
                $store->ensureLocal($media);
            } catch (Throwable $e) {
                Log::warning('Social media prefetch failed', ['post' => $post->id, 'media' => $media->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
