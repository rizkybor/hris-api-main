<?php

namespace App\Services\Social;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for the free parts of the Meta Graph API used by Konten
 * Sosial: token exchange, reading the Page/Instagram account and organic
 * publishing (Feed, carousel, Reels, Story). Nothing here touches ads or
 * WhatsApp (paid).
 */
class MetaGraphService
{
    private const BASE = 'https://graph.facebook.com';

    private const RUPLOAD = 'https://rupload.facebook.com/video-upload';

    public function url(string $path): string
    {
        return self::BASE.'/'.$this->version().'/'.ltrim($path, '/');
    }

    private function version(): string
    {
        return config('services.meta.graph_version', 'v27.0');
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->timeout(120)->connectTimeout(15);
    }

    // ---------------------------------------------------------------- account

    /** Short-lived user token (Graph API Explorer) -> long-lived (~60 days). */
    public function exchangeLongLivedToken(string $appId, string $appSecret, string $userToken): string
    {
        $data = $this->check($this->http()->get($this->url('oauth/access_token'), [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'fb_exchange_token' => $userToken,
        ]));

        return $data['access_token'] ?? throw new RuntimeException('Meta tidak mengembalikan token baru.');
    }

    /**
     * Pages the user manages, each with a Page token (non-expiring when it
     * comes from a long-lived user token) and the linked Instagram account.
     *
     * @return array<int, array{id: string, name: string, access_token: ?string, ig_user_id: ?string, ig_username: ?string}>
     */
    public function pages(string $userToken): array
    {
        $data = $this->check($this->http()->get($this->url('me/accounts'), [
            'fields' => 'id,name,access_token,instagram_business_account{id,username}',
            'limit' => 100,
            'access_token' => $userToken,
        ]));

        return collect($data['data'] ?? [])->map(fn ($page) => [
            'id' => (string) $page['id'],
            'name' => $page['name'] ?? '',
            'access_token' => $page['access_token'] ?? null,
            'ig_user_id' => isset($page['instagram_business_account']['id']) ? (string) $page['instagram_business_account']['id'] : null,
            'ig_username' => $page['instagram_business_account']['username'] ?? null,
        ])->values()->all();
    }

    /** Live account summary for the settings page ("Tes koneksi"). */
    public function accountSummary(string $pageId, string $pageToken, ?string $igUserId): array
    {
        $page = $this->check($this->http()->get($this->url($pageId), [
            'fields' => 'id,name,link,followers_count,fan_count',
            'access_token' => $pageToken,
        ]));

        $ig = $igUserId ? $this->check($this->http()->get($this->url($igUserId), [
            'fields' => 'id,username,followers_count,media_count',
            'access_token' => $pageToken,
        ])) : null;

        return [
            'page' => [
                'id' => (string) ($page['id'] ?? $pageId),
                'name' => $page['name'] ?? null,
                'link' => $page['link'] ?? null,
                'followers' => $page['followers_count'] ?? $page['fan_count'] ?? null,
            ],
            'instagram' => $ig ? [
                'id' => (string) ($ig['id'] ?? $igUserId),
                'username' => $ig['username'] ?? null,
                'followers' => $ig['followers_count'] ?? null,
                'media_count' => $ig['media_count'] ?? null,
            ] : null,
        ];
    }

    // -------------------------------------------------------------- instagram

    /**
     * Newest posts of the Instagram business account (needs instagram_basic,
     * which publishing already requires).
     *
     * @return array<int, array<string, mixed>>
     */
    public function igRecentMedia(string $igUserId, string $token, int $limit = 12): array
    {
        $data = $this->check($this->http()->timeout(20)->get($this->url("{$igUserId}/media"), [
            'fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp',
            'limit' => $limit,
            'access_token' => $token,
        ]));

        return $data['data'] ?? [];
    }

    /** Creates a media container (image, video, carousel, Reels or Story). */
    public function igCreateContainer(string $igUserId, string $token, array $params): string
    {
        $data = $this->check($this->http()->asForm()->post($this->url("{$igUserId}/media"), array_filter(
            $params + ['access_token' => $token],
            fn ($v) => $v !== null && $v !== ''
        )));

        return (string) ($data['id'] ?? throw new RuntimeException('Instagram tidak mengembalikan ID media.'));
    }

    /** IN_PROGRESS | FINISHED | ERROR | EXPIRED | PUBLISHED */
    public function igContainerStatus(string $containerId, string $token): string
    {
        return $this->igContainer($containerId, $token)['code'];
    }

    /**
     * The container's status code plus Meta's own status text (e.g. "In
     * Progress: Media is still being processed."), kept so a stuck video
     * can be explained.
     *
     * @return array{code: string, status: ?string}
     */
    public function igContainer(string $containerId, string $token): array
    {
        $data = $this->check($this->http()->get($this->url($containerId), [
            'fields' => 'status_code,status',
            'access_token' => $token,
        ]));

        $code = $data['status_code'] ?? 'FINISHED';
        if (in_array($code, ['ERROR', 'EXPIRED'], true)) {
            throw new RuntimeException($code === 'EXPIRED'
                ? 'Media Instagram kedaluwarsa sebelum diposting. Kirim ulang.'
                : 'Instagram gagal memproses media'.(! empty($data['status']) ? ' ('.$data['status'].')' : '').'. Cek format: gambar JPG, video MP4/MOV (H.264, AAC).');
        }

        return ['code' => $code, 'status' => $data['status'] ?? null];
    }

    public function igPublish(string $igUserId, string $token, string $containerId): string
    {
        $data = $this->check($this->http()->asForm()->post($this->url("{$igUserId}/media_publish"), [
            'creation_id' => $containerId,
            'access_token' => $token,
        ]));

        return (string) ($data['id'] ?? throw new RuntimeException('Instagram tidak mengembalikan ID posting.'));
    }

    // --------------------------------------------------------------- facebook

    /**
     * Uploads one photo. Published = a normal photo post; unpublished = to
     * attach to an album post or a Story.
     *
     * @return array{id: string, post_id: ?string}
     */
    public function fbPhoto(string $pageId, string $token, string $localFile, ?string $caption, bool $published): array
    {
        $data = $this->check($this->http()
            ->attach('source', file_get_contents($localFile), basename($localFile))
            ->post($this->url("{$pageId}/photos"), array_filter([
                'caption' => $published ? $caption : null,
                'published' => $published ? 'true' : 'false',
                'access_token' => $token,
            ], fn ($v) => $v !== null && $v !== '')));

        return ['id' => (string) ($data['id'] ?? ''), 'post_id' => isset($data['post_id']) ? (string) $data['post_id'] : null];
    }

    /** Text/link post, or an album post made of unpublished photo ids. */
    public function fbFeed(string $pageId, string $token, ?string $message, ?string $link, array $photoIds = []): string
    {
        $params = array_filter(['message' => $message, 'link' => $photoIds ? null : $link, 'access_token' => $token]);
        foreach (array_values($photoIds) as $i => $id) {
            $params["attached_media[{$i}]"] = json_encode(['media_fbid' => $id]);
        }

        $data = $this->check($this->http()->asForm()->post($this->url("{$pageId}/feed"), $params));

        return (string) ($data['id'] ?? throw new RuntimeException('Facebook tidak mengembalikan ID posting.'));
    }

    /** Regular Page video from a public URL. */
    public function fbVideo(string $pageId, string $token, string $fileUrl, ?string $description): string
    {
        $data = $this->check($this->http()->timeout(300)->asForm()->post($this->url("{$pageId}/videos"), array_filter([
            'file_url' => $fileUrl,
            'description' => $description,
            'access_token' => $token,
        ])));

        return (string) ($data['id'] ?? throw new RuntimeException('Facebook tidak mengembalikan ID video.'));
    }

    /** Facebook Reels: start, upload from a public URL, publish. */
    public function fbReel(string $pageId, string $token, string $fileUrl, ?string $description): string
    {
        $videoId = $this->fbStartVideo("{$pageId}/video_reels", $token);
        $this->rupload($videoId, $token, $fileUrl);

        $this->check($this->http()->asForm()->post($this->url("{$pageId}/video_reels"), array_filter([
            'upload_phase' => 'finish',
            'video_id' => $videoId,
            'video_state' => 'PUBLISHED',
            'description' => $description,
            'access_token' => $token,
        ])));

        return $videoId;
    }

    public function fbPhotoStory(string $pageId, string $token, string $photoId): string
    {
        $data = $this->check($this->http()->asForm()->post($this->url("{$pageId}/photo_stories"), [
            'photo_id' => $photoId,
            'access_token' => $token,
        ]));

        return (string) ($data['post_id'] ?? $photoId);
    }

    public function fbVideoStory(string $pageId, string $token, string $fileUrl): string
    {
        $videoId = $this->fbStartVideo("{$pageId}/video_stories", $token);
        $this->rupload($videoId, $token, $fileUrl);

        $data = $this->check($this->http()->asForm()->post($this->url("{$pageId}/video_stories"), [
            'upload_phase' => 'finish',
            'video_id' => $videoId,
            'access_token' => $token,
        ]));

        return (string) ($data['post_id'] ?? $videoId);
    }

    private function fbStartVideo(string $edge, string $token): string
    {
        $data = $this->check($this->http()->asForm()->post($this->url($edge), [
            'upload_phase' => 'start',
            'access_token' => $token,
        ]));

        return (string) ($data['video_id'] ?? throw new RuntimeException('Facebook tidak mengembalikan ID video.'));
    }

    /** Hosted-file upload: Facebook pulls the video from our public URL. */
    private function rupload(string $videoId, string $token, string $fileUrl): void
    {
        $response = Http::timeout(300)->withHeaders([
            'Authorization' => 'OAuth '.$token,
            'file_url' => $fileUrl,
        ])->post(self::RUPLOAD.'/'.$this->version().'/'.$videoId);

        if (! $response->successful() || $response->json('success') === false) {
            $error = $response->json('error') ?? ['message' => $response->json('debug_info.message') ?? 'Upload video ke Facebook gagal.'];
            throw new RuntimeException(self::friendlyError(is_array($error) ? $error : ['message' => (string) $error], $response->status()));
        }
    }

    // ------------------------------------------------------------------ common

    /** Best effort: a missing permalink must not fail a post that went out. */
    public function permalink(string $id, string $token, string $field = 'permalink_url'): ?string
    {
        return rescue(function () use ($id, $token, $field) {
            $response = $this->http()->get($this->url($id), ['fields' => $field, 'access_token' => $token]);
            $link = $response->successful() ? ($response->json($field) ?: null) : null;

            return $link && str_starts_with($link, '/') ? 'https://www.facebook.com'.$link : $link;
        }, null, false);
    }

    /** Successful JSON body, or a RuntimeException with a message for the backoffice. */
    private function check(Response $response): array
    {
        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $error = $response->json('error') ?? [];
        if (self::isRateLimit($error)) {
            throw new MetaRateLimitedException(self::friendlyError($error, $response->status()));
        }

        throw new RuntimeException(self::friendlyError($error, $response->status()));
    }

    /** Meta's per-hour API call limits (app, user, page, policy), not the 100-posts-a-day limit. */
    public static function isRateLimit(array $error): bool
    {
        return in_array((int) ($error['code'] ?? 0), [4, 17, 32, 613], true);
    }

    public static function friendlyError(array $error, int $status = 400): string
    {
        $code = (int) ($error['code'] ?? 0);
        $subcode = (int) ($error['error_subcode'] ?? 0);
        $detail = $error['error_user_msg'] ?? $error['message'] ?? "HTTP {$status}";

        $hint = match (true) {
            $code === 190 => 'Token Meta tidak berlaku/kedaluwarsa. Hubungkan ulang di Pengaturan Konten Sosial.',
            $code === 10 || ($code >= 200 && $code < 300) => 'Izin aplikasi Meta kurang. Pastikan izin pages_manage_posts / instagram_content_publish sudah dicentang saat membuat token.',
            self::isRateLimit($error) => 'Batas jumlah permintaan API Meta per jam tercapai. Tunggu ±1 jam, lalu kirim ulang.',
            $subcode === 2207042 => 'Batas posting Instagram tercapai (maks. 100 posting per 24 jam). Coba lagi besok.',
            $code === 9004 || in_array($subcode, [2207052, 2207026], true) => 'Instagram/Facebook tidak bisa mengambil media. File harus bisa diakses publik dari internet (server OPUS online) dan formatnya didukung.',
            $code === 100 && str_contains(strtolower($detail), 'aspect ratio') => 'Rasio gambar tidak didukung Instagram (Feed: antara 4:5 dan 1,91:1).',
            default => null,
        };

        return $hint ? "{$hint} (Meta: {$detail})" : "Meta: {$detail}";
    }
}
