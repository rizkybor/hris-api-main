<?php

namespace App\Jobs;

use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Services\Social\MetaRateLimitedException;
use App\Services\Social\SocialMediaStore;
use App\Services\Social\SocialPublisher;
use App\Support\QueueMode;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Publishes one Konten Sosial post to the Facebook Page and/or Instagram.
 *
 * Media from Google Drive are copied in first. While Instagram is still
 * processing a video the job re-queues itself (see pollDelay(), up to
 * MAX_ROUNDS) instead of blocking a worker; on Meta's hourly call limit it
 * pauses RATE_LIMIT_WAIT_SECONDS and carries on. Targets that failed in an
 * earlier round are not retried until someone presses "Kirim ulang".
 */
class PublishSocialPostJob implements ShouldQueue
{
    use Queueable;

    public const POLL_SECONDS = 15;

    /**
     * Status checks while Instagram processes a video: every 15 s for the
     * first 2 minutes, every 30 s up to 8 minutes, then every minute; 42
     * checks ≈ 30 minutes. Polling every 15 s throughout (240 calls/hour)
     * ran into Meta's ~200 calls/hour app limit.
     */
    public const MAX_ROUNDS = 42;

    /** On Meta's hourly call limit: wait this long, at most this often, then give up. */
    public const RATE_LIMIT_WAIT_SECONDS = 600;

    public const MAX_RATE_LIMIT_WAITS = 6;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $postId) {}

    public function handle(SocialPublisher $publisher, SocialMediaStore $store): void
    {
        $post = SocialPost::with('media')->find($this->postId);
        if (! $post || $post->status !== 'publishing') {
            return; // deleted, or already handled
        }

        $setting = SocialSetting::current();
        $progress = $post->progress ?? [];
        if (! isset($progress['started_at'])) {
            // For the progress bar's elapsed time (scheduled posts arrive here without it).
            $progress['started_at'] = now()->toIso8601String();
            $post->forceFill(['progress' => $progress])->save();
        }
        $errors = $progress['errors'] ?? [];
        $targets = array_values(array_diff($post->pendingTargets(), array_keys($errors)));

        try {
            if (! $setting->isConnected()) {
                throw new RuntimeException('Facebook Page belum terhubung. Buka Pengaturan Konten Sosial.');
            }
            foreach ($post->media as $media) {
                $store->ensureLocal($media);
            }
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Gagal menyiapkan media. Coba posting ulang.';
            if (! $e instanceof RuntimeException) {
                Log::error('Social media prepare failed', ['post' => $post->id, 'error' => $e->getMessage()]);
            }
            $this->finish($post, $errors + array_fill_keys($targets, $message));

            return;
        }

        $waiting = false;
        $limited = [];
        foreach ($targets as $target) {
            try {
                if ($publisher->run($post->refresh()->load('media'), $target, $setting) === SocialPublisher::WAITING) {
                    $waiting = true;
                }
            } catch (MetaRateLimitedException $e) {
                $limited[$target] = $e->getMessage();
            } catch (RuntimeException $e) {
                $errors[$target] = $e->getMessage();
            } catch (Throwable $e) {
                Log::error('Social post publish failed', ['post' => $post->id, 'target' => $target, 'error' => $e->getMessage()]);
                $errors[$target] = 'Terjadi kesalahan saat menghubungi Meta. Coba posting ulang.';
            }
        }

        $post->refresh();
        $progress = $post->progress ?? [];

        if (($limited || $waiting) && QueueMode::isSync()) {
            // A "delayed" re-queue would run right away, polling Meta back-to-back.
            Log::warning('Social publish needs a background queue, QUEUE_CONNECTION is sync', ['post' => $post->id]);
            $this->finish($post, $errors + array_fill_keys(array_diff($post->pendingTargets(), array_keys($errors)), QueueMode::SYNC_MESSAGE));

            return;
        }

        if ($limited) {
            $progress['rate_waits'] = ($progress['rate_waits'] ?? 0) + 1;
            if ($progress['rate_waits'] <= self::MAX_RATE_LIMIT_WAITS) {
                Log::warning('Meta API call limit reached, publish paused', ['post' => $post->id, 'targets' => array_keys($limited)]);
                $progress['errors'] = $errors;
                $progress['retry_at'] = now()->addSeconds(self::RATE_LIMIT_WAIT_SECONDS)->toIso8601String();
                $post->forceFill(['progress' => $progress])->save();
                self::dispatch($post->id)->delay(now()->addSeconds(self::RATE_LIMIT_WAIT_SECONDS));

                return;
            }
            $errors += $limited;
        }

        if ($waiting) {
            $progress['errors'] = $errors;
            $progress['rounds'] = ($progress['rounds'] ?? 0) + 1;
            unset($progress['retry_at']);

            if ($progress['rounds'] <= self::MAX_ROUNDS) {
                $post->forceFill(['progress' => $progress])->save();
                self::dispatch($post->id)->delay(now()->addSeconds(self::pollDelay($progress['rounds'])));

                return;
            }
            $metaStatus = $progress['ig']['status'] ?? null;
            Log::warning('Instagram video still processing after max rounds', ['post' => $post->id, 'meta_status' => $metaStatus]);
            $errors += array_fill_keys(
                array_diff($post->pendingTargets(), array_keys($errors)),
                'Instagram terlalu lama memproses video'.($metaStatus ? " (status Meta: {$metaStatus})" : '').'. Coba kirim ulang.'
            );
        }

        $this->finish($post, $errors);
    }

    /** Seconds before status check number $round + 1 (see MAX_ROUNDS). */
    public static function pollDelay(int $round): int
    {
        return match (true) {
            $round < 8 => self::POLL_SECONDS,
            $round < 20 => 30,
            default => 60,
        };
    }

    public function failed(?Throwable $e): void
    {
        $post = SocialPost::find($this->postId);
        if ($post && $post->status === 'publishing') {
            $errors = ($post->progress['errors'] ?? []) + array_fill_keys($post->pendingTargets(), 'Proses posting terhenti (timeout). Coba kirim ulang.');
            $this->finish($post, $errors);
        }
    }

    private function finish(SocialPost $post, array $errors): void
    {
        $sent = count($post->targets()) - count($post->pendingTargets());
        $progress = $post->progress ?? [];
        unset($progress['errors'], $progress['rounds'], $progress['started_at'], $progress['rate_waits'], $progress['retry_at']);
        if (isset($progress['ig'])) {
            unset($progress['ig']['status']);
        }

        $post->forceFill([
            'status' => match (true) {
                $post->pendingTargets() === [] => 'published',
                $sent > 0 => 'partial',
                default => 'failed',
            },
            'errors' => $errors ?: null,
            'progress' => $progress ?: null,
            'published_at' => $sent > 0 ? ($post->published_at ?? now()) : null,
        ])->save();
    }
}
