<?php

namespace App\Services\Social;

use App\Models\SocialPost;
use App\Models\SocialPostMedia;
use App\Models\SocialSetting;
use RuntimeException;

/**
 * Publishes one post to one target, resumably. Instagram processes video
 * asynchronously, so each call moves as far as it can and answers
 * "waiting" while a container is still IN_PROGRESS; the job calls again a
 * bit later. Every container / published id is saved in $post->progress
 * right away, so nothing is created or posted twice.
 */
class SocialPublisher
{
    public const DONE = 'done';

    public const WAITING = 'waiting';

    public function __construct(private MetaGraphService $meta) {}

    public function run(SocialPost $post, string $target, SocialSetting $setting): string
    {
        return $target === 'instagram' ? $this->instagram($post, $setting) : $this->facebook($post, $setting);
    }

    // -------------------------------------------------------------- instagram

    private function instagram(SocialPost $post, SocialSetting $setting): string
    {
        if (! $setting->ig_user_id) {
            throw new RuntimeException('Akun Instagram belum tersambung ke Facebook Page.');
        }
        $ig = $setting->ig_user_id;
        $token = $setting->pageToken();
        $units = $this->igUnits($post);
        $state = $post->progress['ig']['units'] ?? [];

        foreach ($units as $i => $unit) {
            $s = $state[$i] ?? ['container' => null, 'children' => null, 'media' => null];
            if ($s['media']) {
                continue;
            }

            try {
                if ($unit['children'] !== null) {
                    if ($s['children'] === null) {
                        $s['children'] = array_map(fn ($params) => $this->meta->igCreateContainer($ig, $token, $params), $unit['children']);
                        $this->saveIgState($post, $state, $i, $s);
                    }
                    foreach ($s['children'] as $k => $childId) {
                        if (($unit['children'][$k]['media_type'] ?? null) === 'VIDEO') {
                            $child = $this->meta->igContainer($childId, $token);
                            if ($child['code'] !== 'FINISHED') {
                                $this->saveIgWait($post, $child['status']);

                                return self::WAITING;
                            }
                        }
                    }
                    $unit['params']['children'] = implode(',', $s['children']);
                }

                if (! $s['container']) {
                    $s['container'] = $this->meta->igCreateContainer($ig, $token, $unit['params']);
                    $this->saveIgState($post, $state, $i, $s);
                }

                $container = $this->meta->igContainer($s['container'], $token);
                if ($container['code'] === 'IN_PROGRESS') {
                    $this->saveIgWait($post, $container['status']);

                    return self::WAITING;
                }

                $s['media'] = $this->meta->igPublish($ig, $token, $s['container']);
                $this->saveIgState($post, $state, $i, $s);
            } catch (MetaRateLimitedException $e) {
                throw $e; // temporary: keep the containers, the job tries again later
            } catch (RuntimeException $e) {
                // Start this unit from scratch on the next attempt (containers expire).
                $this->saveIgState($post, $state, $i, ['container' => null, 'children' => null, 'media' => null]);
                throw $e;
            }
        }

        $first = $post->progress['ig']['units'][0]['media'] ?? null;
        $post->forceFill([
            'ig_media_id' => $first,
            'ig_permalink' => $first ? $this->meta->permalink($first, $token, 'permalink') : null,
        ])->save();

        return self::DONE;
    }

    /**
     * What to publish on Instagram: one unit per published media (a Story
     * per frame; one for Feed/Reels), each with its container parameters.
     */
    private function igUnits(SocialPost $post): array
    {
        $items = $post->items();
        $caption = $post->caption;

        if ($post->format === 'story') {
            return $items->map(fn (SocialPostMedia $m) => ['children' => null, 'params' => array_merge(
                ['media_type' => 'STORIES'],
                $m->type === 'video' ? ['video_url' => $m->url()] : ['image_url' => $m->url()],
            )])->all();
        }

        if ($post->format === 'reels' || ($items->count() === 1 && $items[0]->type === 'video')) {
            $video = $items->firstWhere('type', 'video') ?? throw new RuntimeException('Reels membutuhkan 1 video.');
            $cover = $post->cover();

            return [['children' => null, 'params' => [
                'media_type' => 'REELS',
                'video_url' => $video->url(),
                'caption' => $caption,
                'share_to_feed' => $post->share_to_feed ? 'true' : 'false',
                'cover_url' => $cover?->url(),
                'thumb_offset' => $cover ? null : $post->cover_offset_ms,
            ]]];
        }

        if ($items->count() === 1) {
            return [['children' => null, 'params' => ['image_url' => $items[0]->url(), 'caption' => $caption]]];
        }
        if ($items->isEmpty()) {
            throw new RuntimeException('Instagram wajib memakai gambar atau video.');
        }

        return [[
            'children' => $items->map(fn (SocialPostMedia $m) => $m->type === 'video'
                ? ['media_type' => 'VIDEO', 'video_url' => $m->url(), 'is_carousel_item' => 'true']
                : ['image_url' => $m->url(), 'is_carousel_item' => 'true'])->all(),
            'params' => ['media_type' => 'CAROUSEL', 'caption' => $caption],
        ]];
    }

    /** Meta's latest "still processing" text, shown while waiting and in the timeout error. */
    private function saveIgWait(SocialPost $post, ?string $status): void
    {
        $progress = $post->progress ?? [];
        $progress['ig']['status'] = $status;
        $post->forceFill(['progress' => $progress])->save();
    }

    private function saveIgState(SocialPost $post, array &$state, int $i, array $s): void
    {
        $state[$i] = $s;
        $progress = $post->progress ?? [];
        $progress['ig']['units'] = $state;
        $post->forceFill(['progress' => $progress])->save();
    }

    // --------------------------------------------------------------- facebook

    private function facebook(SocialPost $post, SocialSetting $setting): string
    {
        $page = $setting->page_id;
        $token = $setting->pageToken();
        $items = $post->items();
        $caption = $post->caption;
        $captionWithLink = trim(($caption ?? '').($post->link ? "\n\n{$post->link}" : '')) ?: null;

        if ($post->format === 'story') {
            $done = $post->progress['fb']['stories'] ?? [];
            foreach ($items as $i => $m) {
                if (isset($done[$i])) {
                    continue;
                }
                $done[$i] = $m->type === 'video'
                    ? $this->meta->fbVideoStory($page, $token, $m->url())
                    : $this->meta->fbPhotoStory($page, $token, $this->meta->fbPhoto($page, $token, $m->localPath(), null, false)['id']);
                $progress = $post->progress ?? [];
                $progress['fb']['stories'] = $done;
                $post->forceFill(['progress' => $progress])->save();
            }
            $post->forceFill(['fb_post_id' => (string) reset($done), 'fb_permalink' => null])->save();

            return self::DONE;
        }

        if ($post->format === 'reels') {
            $video = $items->firstWhere('type', 'video') ?? throw new RuntimeException('Reels membutuhkan 1 video.');
            $id = $this->meta->fbReel($page, $token, $video->url(), $captionWithLink);
            $post->forceFill(['fb_post_id' => $id, 'fb_permalink' => $this->meta->permalink($id, $token)])->save();

            return self::DONE;
        }

        if ($items->isEmpty()) {
            $id = $this->meta->fbFeed($page, $token, $caption, $post->link);
        } elseif ($items->count() === 1 && $items[0]->type === 'video') {
            $id = $this->meta->fbVideo($page, $token, $items[0]->url(), $captionWithLink);
        } elseif ($items->count() === 1) {
            $photo = $this->meta->fbPhoto($page, $token, $items[0]->localPath(), $captionWithLink, true);
            $id = $photo['post_id'] ?: $photo['id'];
        } else {
            if ($items->contains('type', 'video')) {
                throw new RuntimeException('Album Facebook hanya bisa berisi foto. Hapus video atau hilangkan centang Facebook.');
            }
            $photoIds = $items->map(fn (SocialPostMedia $m) => $this->meta->fbPhoto($page, $token, $m->localPath(), null, false)['id'])->all();
            $id = $this->meta->fbFeed($page, $token, $captionWithLink, null, $photoIds);
        }

        if ($id === '') {
            throw new RuntimeException('Facebook tidak mengembalikan ID posting.');
        }
        $post->forceFill(['fb_post_id' => $id, 'fb_permalink' => $this->meta->permalink($id, $token)])->save();

        return self::DONE;
    }
}
