<?php

use App\Models\SocialSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Storage::fake('local');
    Cache::flush();
    config(['services.meta.graph_version' => 'v27.0']);
});

function connectInstagram(): SocialSetting
{
    return SocialSetting::create([
        'page_id' => '111', 'page_name' => 'Jendela Cakra Digital', 'page_access_token' => 'PAGE_TOKEN',
        'ig_user_id' => '1784', 'ig_username' => 'jendelacakradigital', 'connected_at' => now(),
    ]);
}

function instagramMedia(): array
{
    return ['data' => [
        ['id' => '901', 'media_type' => 'IMAGE', 'caption' => "Go-live   sistem order\nbersama klien", 'media_url' => 'https://scontent.cdninstagram.com/901.jpg', 'permalink' => 'https://www.instagram.com/p/AAA/', 'timestamp' => '2026-12-10T03:00:00+0000'],
        ['id' => '902', 'media_type' => 'VIDEO', 'caption' => str_repeat('panjang ', 40), 'media_url' => 'https://scontent.cdninstagram.com/902.mp4', 'thumbnail_url' => 'https://scontent.cdninstagram.com/902-cover.jpg', 'permalink' => 'https://www.instagram.com/reel/BBB/', 'timestamp' => '2026-12-08T03:00:00+0000'],
        ['id' => '903', 'media_type' => 'CAROUSEL_ALBUM', 'media_url' => 'https://scontent.cdninstagram.com/903.jpg', 'permalink' => 'https://www.instagram.com/p/CCC/', 'timestamp' => '2026-12-05T03:00:00+0000'],
    ]];
}

it('returns no posts while Konten Sosial is not connected, without calling Meta', function () {
    $this->getJson('/api/v1/public/instagram/latest')
        ->assertOk()
        ->assertJson(['username' => null, 'profile_url' => null, 'posts' => []]);
});

it('lists the latest posts with OPUS image links and never exposes the token', function () {
    connectInstagram();
    Http::fake(['graph.facebook.com/v27.0/1784/media*' => Http::response(instagramMedia())]);

    $res = $this->getJson('/api/v1/public/instagram/latest')->assertOk();

    $res->assertJsonPath('username', 'jendelacakradigital')
        ->assertJsonPath('profile_url', 'https://www.instagram.com/jendelacakradigital/')
        ->assertJsonCount(3, 'posts')
        ->assertJsonPath('posts.0.caption', 'Go-live sistem order bersama klien')
        ->assertJsonPath('posts.0.image', route('public.instagram.image', ['id' => '901']))
        ->assertJsonPath('posts.1.type', 'video')
        ->assertJsonPath('posts.2.caption', '');
    expect(mb_strlen($res->json('posts.1.caption')))->toBeLessThanOrEqual(143);
    expect($res->getContent())->not->toContain('PAGE_TOKEN')->not->toContain('cdninstagram');
    expect($res->headers->get('Cache-Control'))->toContain('max-age=600');

    // Cached: a second visit does not call Meta again.
    $this->getJson('/api/v1/public/instagram/latest')->assertOk();
    Http::assertSentCount(1);
});

it('keeps serving the last good list when Meta fails', function () {
    connectInstagram();
    Http::fake(['graph.facebook.com/v27.0/1784/media*' => Http::sequence()
        ->push(instagramMedia())
        ->push(['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]], 400)]);

    $this->getJson('/api/v1/public/instagram/latest')->assertJsonCount(3, 'posts');

    Cache::forget('public:instagram:latest');
    $this->getJson('/api/v1/public/instagram/latest')->assertOk()->assertJsonCount(3, 'posts');
});

it('serves post images from OPUS, using the video cover, and rejects unknown ids', function () {
    connectInstagram();
    $jpeg = base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==');
    Http::fake([
        'graph.facebook.com/v27.0/1784/media*' => Http::response(instagramMedia()),
        'scontent.cdninstagram.com/902-cover.jpg' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $this->get('/api/v1/public/instagram/902/image')
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg');
    Storage::disk('local')->assertExists('instagram/902.jpg');

    // Second request is served from disk.
    $this->get('/api/v1/public/instagram/902/image')->assertOk();
    Http::assertSentCount(2);

    $this->get('/api/v1/public/instagram/999/image')->assertNotFound();
    $this->get('/api/v1/public/instagram/abc/image')->assertNotFound();
});

it('does not store non-image responses', function () {
    connectInstagram();
    Http::fake([
        'graph.facebook.com/v27.0/1784/media*' => Http::response(instagramMedia()),
        'scontent.cdninstagram.com/901.jpg' => Http::response('<html>blocked</html>', 200, ['Content-Type' => 'text/html']),
    ]);

    $this->get('/api/v1/public/instagram/901/image')->assertNotFound();
    Storage::disk('local')->assertMissing('instagram/901.jpg');
});
