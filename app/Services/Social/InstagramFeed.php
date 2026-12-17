<?php

namespace App\Services\Social;

use App\Models\SocialSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Latest Instagram posts for the company website, read with the Page token
 * that Konten Sosial already stores. The list is cached for an hour; when
 * Meta fails the last good list is served instead. Images are copied to
 * local storage and served by OPUS, because Instagram CDN URLs expire and
 * are often blocked when embedded on other sites.
 */
class InstagramFeed
{
    public const LIMIT = 6;

    private const CACHE_KEY = 'public:instagram:latest';

    private const STALE_KEY = 'public:instagram:latest:stale';

    private const DIR = 'instagram';

    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

    public function __construct(private MetaGraphService $meta) {}

    /**
     * @return array{username: ?string, posts: array<int, array{id: string, caption: string, permalink: ?string, timestamp: ?string, type: string, source: ?string}>}
     */
    public function latest(): array
    {
        return Cache::remember(self::CACHE_KEY, now()->addHour(), function () {
            try {
                $feed = $this->fetch();
            } catch (Throwable $e) {
                Log::warning('Instagram feed for the website failed: '.$e->getMessage());

                return Cache::get(self::STALE_KEY, ['username' => null, 'posts' => []]);
            }

            Cache::forever(self::STALE_KEY, $feed);

            return $feed;
        });
    }

    /** Rebuild on the next request (after connecting or disconnecting Meta). */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** Absolute path of a cached post image, downloading it on first use; null when unknown. */
    public function imagePath(string $id): ?string
    {
        $post = collect($this->latest()['posts'])->firstWhere('id', $id);
        if (! $post || ! $post['source']) {
            return null;
        }

        $disk = Storage::disk('local');
        $file = self::DIR."/{$id}.jpg";

        if (! $disk->exists($file)) {
            $response = rescue(fn () => Http::timeout(20)->get($post['source']), null, false);
            $body = $response?->successful() ? $response->body() : null;

            if (! $body || strlen($body) > self::MAX_IMAGE_BYTES || ! str_starts_with((string) $response->header('Content-Type'), 'image/')) {
                return null;
            }

            $disk->put($file, $body);
        }

        return $disk->path($file);
    }

    private function fetch(): array
    {
        $setting = SocialSetting::current();
        if (! $setting->isConnected() || ! $setting->ig_user_id) {
            return ['username' => null, 'posts' => []];
        }

        $posts = collect($this->meta->igRecentMedia($setting->ig_user_id, $setting->pageToken(), self::LIMIT * 2))
            ->filter(fn ($m) => in_array($m['media_type'] ?? '', ['IMAGE', 'CAROUSEL_ALBUM', 'VIDEO'], true))
            ->map(fn ($m) => [
                'id' => (string) $m['id'],
                'caption' => Str::limit(trim(preg_replace('/\s+/', ' ', (string) ($m['caption'] ?? ''))), 140),
                'permalink' => $m['permalink'] ?? null,
                'timestamp' => $m['timestamp'] ?? null,
                'type' => strtolower($m['media_type']),
                // Videos show their cover image.
                'source' => ($m['media_type'] === 'VIDEO' ? ($m['thumbnail_url'] ?? null) : ($m['media_url'] ?? null)),
            ])
            ->filter(fn ($p) => preg_match('/^\d+$/', $p['id']) && $p['source'])
            ->take(self::LIMIT)
            ->values()
            ->all();

        $this->pruneImages(array_column($posts, 'id'));

        return ['username' => $setting->ig_username, 'posts' => $posts];
    }

    /** Drop cached images of posts that left the list. */
    private function pruneImages(array $keepIds): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::DIR) as $file) {
            if (! in_array(pathinfo($file, PATHINFO_FILENAME), $keepIds, true)) {
                $disk->delete($file);
            }
        }
    }
}
