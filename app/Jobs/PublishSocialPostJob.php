<?php

namespace App\Jobs;

use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Services\Social\SocialMediaStore;
use App\Services\Social\SocialPublisher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Publishes one Konten Sosial post to the Facebook Page and/or Instagram.
 *
 * Media from Google Drive are copied in first. While Instagram is still
 * processing a video the job re-queues itself (every POLL_SECONDS, up to
 * MAX_ROUNDS) instead of blocking a worker. Targets that failed in an
 * earlier round are not retried until someone presses "Kirim ulang".
 */
class PublishSocialPostJob implements ShouldQueue
{
    use Queueable;

    public const POLL_SECONDS = 15;

    public const MAX_ROUNDS = 80; // ~20 minutes of Instagram processing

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
        foreach ($targets as $target) {
            try {
                if ($publisher->run($post->refresh()->load('media'), $target, $setting) === SocialPublisher::WAITING) {
                    $waiting = true;
                }
            } catch (RuntimeException $e) {
                $errors[$target] = $e->getMessage();
            } catch (Throwable $e) {
                Log::error('Social post publish failed', ['post' => $post->id, 'target' => $target, 'error' => $e->getMessage()]);
                $errors[$target] = 'Terjadi kesalahan saat menghubungi Meta. Coba posting ulang.';
            }
        }

        $post->refresh();
        if ($waiting) {
            $progress = $post->progress ?? [];
            $progress['errors'] = $errors;
            $progress['rounds'] = ($progress['rounds'] ?? 0) + 1;

            if ($progress['rounds'] <= self::MAX_ROUNDS) {
                $post->forceFill(['progress' => $progress])->save();
                self::dispatch($post->id)->delay(now()->addSeconds(self::POLL_SECONDS));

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
        unset($progress['errors'], $progress['rounds'], $progress['started_at']);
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
