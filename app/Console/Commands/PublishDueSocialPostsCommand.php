<?php

namespace App\Console\Commands;

use App\Jobs\PublishSocialPostJob;
use App\Models\SocialPost;
use Illuminate\Console\Command;

/** Queues Konten Sosial posts whose scheduled time has come (runs every minute). */
class PublishDueSocialPostsCommand extends Command
{
    protected $signature = 'social:publish-due';

    protected $description = 'Queue scheduled social posts (Facebook/Instagram) that are due';

    public function handle(): int
    {
        $ids = SocialPost::where('status', 'scheduled')->where('scheduled_at', '<=', now())->pluck('id');

        $queued = 0;
        foreach ($ids as $id) {
            // Claim it first, so two overlapping runs never queue the same post.
            if (SocialPost::whereKey($id)->where('status', 'scheduled')->update(['status' => 'publishing'])) {
                PublishSocialPostJob::dispatch($id);
                $queued++;
            }
        }

        $this->info("Queued {$queued} social post(s).");

        return self::SUCCESS;
    }
}
