<?php

use App\Jobs\FetchSocialPostMediaJob;
use App\Jobs\PublishSocialPostJob;
use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Models\User;
use App\Services\Social\MetaGraphService;
use App\Services\Social\SocialMediaStore;
use App\Services\Social\SocialPublisher;
use App\Support\QueueMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const SOCIAL_PERMISSIONS = ['social-menu', 'social-list', 'social-create', 'social-edit', 'social-delete', 'social-publish', 'social-setting'];
const DRIVE_FOLDER = 'https://drive.google.com/drive/folders/1xKZTQRnUDb8XoF5PaGNEaANOcO0sqwKL?usp=drive_link';

beforeEach(function () {
    Http::preventStrayRequests();
    Storage::fake('public');
    config(['services.meta.graph_version' => 'v27.0', 'services.google_drive.api_key' => null]);

    $role = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'sanctum']);
    foreach (SOCIAL_PERMISSIONS as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'sanctum']);
    }
    $role->givePermissionTo(SOCIAL_PERMISSIONS);
    $this->user = User::factory()->create();
    $this->user->assignRole('manager');
    Sanctum::actingAs($this->user);
});

function connectSocial(array $extra = []): SocialSetting
{
    return SocialSetting::create($extra + [
        'meta_app_id' => '1234567890123456', 'meta_app_secret' => 'secret-secret-secret',
        'page_id' => '111', 'page_name' => 'Jendela Cakra Digital', 'page_access_token' => 'PAGE_TOKEN',
        'ig_user_id' => '1784', 'ig_username' => 'jendelacakradigital', 'connected_at' => now(),
        'google_api_key' => 'AIza-test-key-0123456789',
    ]);
}

function jpeg(int $w = 1080, int $h = 1080): string
{
    $img = imagecreatetruecolor($w, $h);
    ob_start();
    imagejpeg($img);

    return ob_get_clean();
}

/** Drive folder with files named out of order and a non-media file. */
function fakeDriveFolder(?array $files = null): void
{
    $files ??= [
        ['id' => 'IMG10', 'name' => '10.jpg', 'mimeType' => 'image/jpeg', 'size' => '100', 'imageMediaMetadata' => ['width' => 1080, 'height' => 1350]],
        ['id' => 'IMG2', 'name' => '2.jpg', 'mimeType' => 'image/jpeg', 'size' => '100', 'imageMediaMetadata' => ['width' => 1080, 'height' => 1350]],
        ['id' => 'IMG1', 'name' => '1.png', 'mimeType' => 'image/png', 'size' => '100', 'imageMediaMetadata' => ['width' => 1080, 'height' => 1350]],
        ['id' => 'NOTE', 'name' => 'alt-text.txt', 'mimeType' => 'text/plain'],
    ];
    Http::fake([
        'www.googleapis.com/drive/v3/files?*' => Http::response(['files' => $files]),
        'www.googleapis.com/drive/v3/files/*' => Http::response(jpeg(1080, 1350)),
    ]);
}

function runPublishJob(int $postId): void
{
    (new PublishSocialPostJob($postId))->handle(app(SocialPublisher::class), app(SocialMediaStore::class));
}

// ------------------------------------------------------------------ settings

it('connects a page by exchanging the token and never returns tokens', function () {
    Http::fake([
        'graph.facebook.com/v27.0/oauth/access_token*' => Http::response(['access_token' => 'LONG_USER']),
        'graph.facebook.com/v27.0/me/accounts*' => Http::response(['data' => [[
            'id' => '111', 'name' => 'Jendela Cakra Digital', 'access_token' => 'PAGE_TOKEN',
            'instagram_business_account' => ['id' => '1784', 'username' => 'jendelacakradigital'],
        ]]]),
    ]);

    $res = $this->postJson('/api/v1/social/settings/connect', [
        'meta_app_id' => '1234567890123456', 'meta_app_secret' => 'abcdefabcdefabcdef12', 'user_token' => str_repeat('E', 40),
    ])->assertOk()
        ->assertJsonPath('data.connected', true)
        ->assertJsonPath('data.ig_username', 'jendelacakradigital');

    expect($res->getContent())->not->toContain('PAGE_TOKEN')->not->toContain('LONG_USER')->not->toContain('abcdefabcdef');
    expect(SocialSetting::current()->pageToken())->toBe('PAGE_TOKEN');
    expect(DB::table('social_settings')->value('page_access_token'))->not->toBe('PAGE_TOKEN');
});

it('asks to choose when the token manages several pages', function () {
    Http::fake([
        '*/oauth/access_token*' => Http::response(['access_token' => 'LONG_USER']),
        '*/me/accounts*' => Http::response(['data' => [
            ['id' => '111', 'name' => 'Jendela Cakra Digital', 'access_token' => 'A'],
            ['id' => '222', 'name' => 'Smartbox', 'access_token' => 'B'],
        ]]),
    ]);
    $payload = ['meta_app_id' => '1234567890123456', 'meta_app_secret' => 'abcdefabcdefabcdef12', 'user_token' => str_repeat('E', 40)];

    $this->postJson('/api/v1/social/settings/connect', $payload)->assertStatus(422)->assertJsonCount(2, 'data.pages');
    $this->postJson('/api/v1/social/settings/connect', $payload + ['page_id' => '222'])->assertOk()->assertJsonPath('data.page_name', 'Smartbox');
});

it('saves the google api key after google accepts it, without returning it', function () {
    Http::fake(['www.googleapis.com/drive/v3/about*' => Http::sequence()
        ->push(['error' => ['message' => 'Login Required']], 401)
        ->push(['error' => ['message' => 'Google Drive API has not been used in project 1 before or it is disabled.']], 403)]);
    $res = $this->putJson('/api/v1/social/settings/google', ['google_api_key' => 'AIzaSyA-1234567890abcdefgh'])
        ->assertOk()->assertJsonPath('data.google_configured', true)->assertJsonPath('data.google_key_hint', '••••efgh');
    expect($res->getContent())->not->toContain('AIzaSyA-1234567890');

    $this->putJson('/api/v1/social/settings/google', ['google_api_key' => 'AIzaSyB-1234567890abcdefgh'])
        ->assertStatus(422)->assertJsonValidationErrors('google_api_key');
});

// --------------------------------------------------------------- drive media

it('lists a drive folder in natural order with media only', function () {
    connectSocial();
    fakeDriveFolder();

    $this->postJson('/api/v1/social/drive/folder', ['url' => DRIVE_FOLDER])->assertOk()
        ->assertJsonPath('data.folder_id', '1xKZTQRnUDb8XoF5PaGNEaANOcO0sqwKL')
        ->assertJsonCount(3, 'data.files')
        ->assertJsonPath('data.files.0.name', '1.png')
        ->assertJsonPath('data.files.1.name', '2.jpg')
        ->assertJsonPath('data.files.2.name', '10.jpg');
});

it('explains when the drive folder is not shared', function () {
    connectSocial();
    Http::fake(['www.googleapis.com/drive/v3/files*' => Http::response(['error' => ['message' => 'File not found']], 404)]);

    $this->postJson('/api/v1/social/drive/folder', ['url' => DRIVE_FOLDER])->assertStatus(422)
        ->assertJsonPath('errors.url.0', fn ($m) => str_contains($m, 'Siapa saja yang memiliki link'));
});

it('publishes an instagram carousel from drive and a facebook album', function () {
    connectSocial();
    fakeDriveFolder();
    $n = 0;
    Http::fake([
        '*/v27.0/1784/media_publish' => Http::response(['id' => 'IGPOST']),
        '*/v27.0/1784/media' => function () use (&$n) {
            $n++;

            return Http::response(['id' => "C{$n}"]);
        },
        '*/v27.0/C*' => Http::response(['status_code' => 'FINISHED']),
        '*/v27.0/IGPOST*' => Http::response(['permalink' => 'https://instagram.com/p/x']),
        '*/v27.0/111/photos' => Http::sequence()->push(['id' => 'P1'])->push(['id' => 'P2'])->push(['id' => 'P3']),
        '*/v27.0/111/feed' => Http::response(['id' => '111_9']),
        '*/v27.0/111_9*' => Http::response(['permalink_url' => 'https://facebook.com/9']),
    ]);

    $media = collect(['IMG1', 'IMG2', 'IMG10'])->map(fn ($id) => ['kind' => 'drive', 'drive_file_id' => $id])->all();
    $this->postJson('/api/v1/social/posts', [
        'format' => 'feed', 'title' => 'F3 · Cara kami bekerja', 'caption' => 'Halo', 'targets' => ['instagram', 'facebook'],
        'drive_folder_url' => DRIVE_FOLDER, 'media' => $media, 'action' => 'publish',
    ])->assertCreated();

    $post = SocialPost::with('media')->first();
    expect($post->status)->toBe('published')
        ->and($post->ig_media_id)->toBe('IGPOST')
        ->and($post->fb_post_id)->toBe('111_9')
        ->and($post->media->pluck('name')->all())->toBe(['1.png', '2.jpg', '10.jpg'])
        ->and($post->media->every(fn ($m) => $m->isLocal() && str_ends_with($m->path, '.jpg')))->toBeTrue();

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/1784/media') && ($r['media_type'] ?? null) === 'CAROUSEL' && $r['children'] === 'C1,C2,C3');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/111/feed') && str_contains(urldecode($r->body()), 'attached_media'));
});

it('waits for instagram to process a reel and publishes with the cover', function () {
    config(['queue.default' => 'database']); // a real background worker (the sync guard is tested separately)
    Queue::fake();
    connectSocial();
    fakeDriveFolder([
        ['id' => 'VID', 'name' => 'reel.mp4', 'mimeType' => 'video/mp4', 'size' => '2048', 'videoMediaMetadata' => ['width' => 1080, 'height' => 1920, 'durationMillis' => 36500]],
        ['id' => 'COV', 'name' => 'cover.png', 'mimeType' => 'image/png', 'size' => '100', 'imageMediaMetadata' => ['width' => 1080, 'height' => 1920]],
    ]);
    Http::fake([
        '*/v27.0/1784/media_publish' => Http::response(['id' => 'REEL1']),
        '*/v27.0/1784/media' => Http::response(['id' => 'RC']),
        '*/v27.0/RC*' => Http::sequence()->push(['status_code' => 'IN_PROGRESS'])->push(['status_code' => 'FINISHED']),
        '*/v27.0/REEL1*' => Http::response(['permalink' => 'https://instagram.com/reel/1']),
    ]);

    $preview = $this->postJson('/api/v1/social/drive/folder', ['url' => DRIVE_FOLDER])->json('data.files');
    expect(collect($preview)->firstWhere('id', 'COV')['is_cover'])->toBeTrue();

    $this->postJson('/api/v1/social/posts', [
        'format' => 'reels', 'caption' => 'Lambat itu bisa diukur', 'targets' => ['instagram'], 'drive_folder_url' => DRIVE_FOLDER,
        'media' => [['kind' => 'drive', 'drive_file_id' => 'VID'], ['kind' => 'drive', 'drive_file_id' => 'COV', 'role' => 'cover']],
        'action' => 'publish',
    ])->assertCreated();

    $post = SocialPost::first();
    runPublishJob($post->id);
    expect($post->refresh()->status)->toBe('publishing');
    Queue::assertPushed(PublishSocialPostJob::class, 2); // the first dispatch + one re-check

    runPublishJob($post->id);
    expect($post->refresh()->status)->toBe('published')->and($post->ig_media_id)->toBe('REEL1')->and($post->ig_permalink)->toBe('https://instagram.com/reel/1');

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/1784/media') && $r['media_type'] === 'REELS' && str_contains($r['cover_url'], '/storage/social/') && $r['share_to_feed'] === 'true');
    expect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/1784/media'))->count())->toBe(1); // container not recreated
});

it('reports publishing progress and explains an instagram video that never finishes', function () {
    config(['queue.default' => 'database']); // a real background worker (the sync guard is tested separately)
    Queue::fake();
    connectSocial();
    fakeDriveFolder([
        ['id' => 'VID', 'name' => 'reel.mp4', 'mimeType' => 'video/mp4', 'size' => '2048', 'videoMediaMetadata' => ['width' => 1080, 'height' => 1920, 'durationMillis' => 36500]],
    ]);
    Http::fake([
        '*/v27.0/1784/media' => Http::response(['id' => 'RC']),
        '*/v27.0/RC*' => Http::response(['status_code' => 'IN_PROGRESS', 'status' => 'In Progress: Media is still being processed.']),
    ]);

    $this->postJson('/api/v1/social/posts', [
        'format' => 'reels', 'caption' => 'Reel', 'targets' => ['instagram'], 'drive_folder_url' => DRIVE_FOLDER,
        'media' => [['kind' => 'drive', 'drive_file_id' => 'VID']], 'action' => 'publish',
    ])->assertCreated();
    $post = SocialPost::first();

    $progress = $this->getJson("/api/v1/social/posts/{$post->id}")->json('data.publish_progress');
    expect($progress['steps'])->toBe([['target' => 'instagram', 'state' => 'preparing']])
        ->and($progress['started_at'])->not->toBeNull();

    runPublishJob($post->id);
    $progress = $this->getJson("/api/v1/social/posts/{$post->id}")->json('data.publish_progress');
    expect($progress['steps'])->toBe([['target' => 'instagram', 'state' => 'processing']])
        ->and($progress['rounds'])->toBe(1)
        ->and($progress['meta_status'])->toBe('In Progress: Media is still being processed.');

    // Last allowed round: gives up with Meta's own words in the error.
    $post->refresh()->forceFill(['progress' => ['rounds' => PublishSocialPostJob::MAX_ROUNDS] + $post->progress])->save();
    runPublishJob($post->id);
    $post->refresh();
    expect($post->status)->toBe('failed')
        ->and($post->errors['instagram'])->toBe('Instagram terlalu lama memproses video (status Meta: In Progress: Media is still being processed.). Coba kirim ulang.')
        ->and($this->getJson("/api/v1/social/posts/{$post->id}")->json('data.publish_progress'))->toBeNull()
        ->and($post->progress)->not->toHaveKey('started_at');
});

it('pauses on meta\'s hourly call limit and carries on with the same container', function () {
    config(['queue.default' => 'database']); // a real background worker (the sync guard is tested separately)
    Queue::fake();
    connectSocial();
    fakeDriveFolder([
        ['id' => 'VID', 'name' => 'reel.mp4', 'mimeType' => 'video/mp4', 'size' => '2048', 'videoMediaMetadata' => ['width' => 1080, 'height' => 1920, 'durationMillis' => 36500]],
    ]);
    Http::fake([
        '*/v27.0/1784/media_publish' => Http::response(['id' => 'REEL1']),
        '*/v27.0/1784/media' => Http::response(['id' => 'RC']),
        '*/v27.0/RC*' => Http::sequence()->push(['error' => ['code' => 4, 'message' => '(#4) Application request limit reached']], 403)->push(['status_code' => 'FINISHED']),
        '*/v27.0/REEL1*' => Http::response(['permalink' => 'https://instagram.com/reel/1']),
    ]);

    $this->postJson('/api/v1/social/posts', [
        'format' => 'reels', 'caption' => 'Reel', 'targets' => ['instagram'], 'drive_folder_url' => DRIVE_FOLDER,
        'media' => [['kind' => 'drive', 'drive_file_id' => 'VID']], 'action' => 'publish',
    ])->assertCreated();
    $post = SocialPost::first();

    runPublishJob($post->id);
    $post->refresh();
    expect($post->status)->toBe('publishing')
        ->and($post->errors)->toBeNull()
        ->and($post->progress['ig']['units'][0]['container'])->toBe('RC') // kept for the next attempt
        ->and($this->getJson("/api/v1/social/posts/{$post->id}")->json('data.publish_progress.retry_at'))->not->toBeNull();
    Queue::assertPushed(PublishSocialPostJob::class, fn ($job) => $job->delay !== null);

    runPublishJob($post->id);
    expect($post->refresh()->status)->toBe('published')->and($post->ig_media_id)->toBe('REEL1');
    expect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/1784/media'))->count())->toBe(1);
});

it('gives up after repeated call-limit pauses with a message about the hourly limit', function () {
    config(['queue.default' => 'database']); // a real background worker (the sync guard is tested separately)
    Queue::fake();
    connectSocial();
    fakeDriveFolder([
        ['id' => 'VID', 'name' => 'reel.mp4', 'mimeType' => 'video/mp4', 'size' => '2048', 'videoMediaMetadata' => ['width' => 1080, 'height' => 1920, 'durationMillis' => 36500]],
    ]);
    Http::fake(['*/v27.0/1784/media' => Http::response(['error' => ['code' => 4, 'message' => '(#4) Application request limit reached']], 403)]);

    $this->postJson('/api/v1/social/posts', [
        'format' => 'reels', 'caption' => 'Reel', 'targets' => ['instagram'], 'drive_folder_url' => DRIVE_FOLDER,
        'media' => [['kind' => 'drive', 'drive_file_id' => 'VID']], 'action' => 'publish',
    ])->assertCreated();
    $post = SocialPost::first();
    $post->forceFill(['progress' => ['rate_waits' => PublishSocialPostJob::MAX_RATE_LIMIT_WAITS] + ($post->progress ?? [])])->save();

    runPublishJob($post->id);
    $post->refresh();
    expect($post->status)->toBe('failed')
        ->and($post->errors['instagram'])->toStartWith('Batas jumlah permintaan API Meta per jam tercapai.')
        ->and($post->errors['instagram'])->not->toContain('100 posting');
});

it('polls instagram less often the longer a video takes', function () {
    $schedule = array_map(fn ($r) => PublishSocialPostJob::pollDelay($r), range(1, PublishSocialPostJob::MAX_ROUNDS));
    expect($schedule[0])->toBe(15)->and($schedule[10])->toBe(30)->and(end($schedule))->toBe(60)
        ->and(array_sum($schedule))->toBeGreaterThan(25 * 60)->toBeLessThan(35 * 60)
        ->and(PublishSocialPostJob::MAX_ROUNDS * 3600 / array_sum($schedule))->toBeLessThan(120); // well under Meta's ~200 calls/hour
});

it('refuses instagram video while the queue runs sync, and the job never polls meta in a loop', function () {
    connectSocial();
    fakeDriveFolder([
        ['id' => 'VID', 'name' => 'reel.mp4', 'mimeType' => 'video/mp4', 'size' => '2048', 'videoMediaMetadata' => ['width' => 1080, 'height' => 1920, 'durationMillis' => 36500]],
    ]);
    Http::fake([
        '*/v27.0/1784/media' => Http::response(['id' => 'RC']),
        '*/v27.0/RC*' => Http::response(['status_code' => 'IN_PROGRESS', 'status' => 'In Progress']),
    ]);
    expect(config('queue.default'))->toBe('sync');
    $this->getJson('/api/v1/social/settings')->assertJsonPath('data.queue_sync', true);

    $reel = ['format' => 'reels', 'caption' => 'Reel', 'targets' => ['instagram'], 'drive_folder_url' => DRIVE_FOLDER, 'media' => [['kind' => 'drive', 'drive_file_id' => 'VID']]];
    $this->postJson('/api/v1/social/posts', $reel + ['action' => 'publish'])
        ->assertStatus(422)->assertJsonPath('message', QueueMode::SYNC_MESSAGE);
    expect(SocialPost::count())->toBe(0);

    // A post that reached the queue anyway (e.g. queued before the switch) stops after one check.
    $id = $this->postJson('/api/v1/social/posts', $reel + ['action' => 'draft'])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/social/posts/{$id}/publish")->assertStatus(422);
    SocialPost::find($id)->forceFill(['status' => 'publishing'])->save();
    runPublishJob($id);

    $post = SocialPost::find($id);
    expect($post->status)->toBe('failed')->and($post->errors['instagram'])->toBe(QueueMode::SYNC_MESSAGE);
    expect(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v27.0/RC'))->count())->toBe(1);
});

it('uses an image in a reels post as the cover, else the video second', function () {
    connectSocial();
    fakeDriveFolder([
        ['id' => 'VID', 'name' => 'video.mp4', 'mimeType' => 'video/mp4', 'size' => '2048', 'videoMediaMetadata' => ['width' => 1080, 'height' => 1920, 'durationMillis' => 20000]],
        ['id' => 'IMG', 'name' => 'gambar.png', 'mimeType' => 'image/png', 'size' => '100', 'imageMediaMetadata' => ['width' => 1080, 'height' => 1920]],
        ['id' => 'COV', 'name' => 'cover.png', 'mimeType' => 'image/png', 'size' => '100', 'imageMediaMetadata' => ['width' => 1080, 'height' => 1920]],
    ]);
    $save = fn (array $media, array $extra = []) => $this->postJson('/api/v1/social/posts', $extra + [
        'format' => 'reels', 'caption' => 'Reel', 'targets' => ['instagram'], 'drive_folder_url' => DRIVE_FOLDER, 'media' => $media, 'action' => 'draft',
    ])->assertCreated()->json('data');

    // Sent as plain items (e.g. picked while the format was Feed): the image becomes the cover.
    $one = $save([['kind' => 'drive', 'drive_file_id' => 'VID'], ['kind' => 'drive', 'drive_file_id' => 'IMG']]);
    expect(collect($one['media'])->firstWhere('name', 'gambar.png')['role'])->toBe('cover');

    // A file named cover wins over other images; a second image is still too many items.
    $this->postJson('/api/v1/social/posts', [
        'format' => 'reels', 'targets' => ['instagram'], 'drive_folder_url' => DRIVE_FOLDER, 'action' => 'draft',
        'media' => [['kind' => 'drive', 'drive_file_id' => 'VID'], ['kind' => 'drive', 'drive_file_id' => 'IMG'], ['kind' => 'drive', 'drive_file_id' => 'COV']],
    ])->assertStatus(422)->assertJsonValidationErrors('media');

    // No image: the cover comes from the chosen second.
    $two = $save([['kind' => 'drive', 'drive_file_id' => 'VID']], ['cover_offset_ms' => 1300]);
    expect(collect($two['media'])->pluck('role')->all())->toBe(['item'])->and($two['cover_offset_ms'])->toBe(1300);

    // Feed has no cover: a cover role is turned back into a normal item.
    $feed = $save([['kind' => 'drive', 'drive_file_id' => 'COV', 'role' => 'cover']], ['format' => 'feed']);
    expect(collect($feed['media'])->pluck('role')->all())->toBe(['item']);
});

it('posts every story frame and a facebook story', function () {
    connectSocial();
    $n = 0;
    Http::fake([
        '*/v27.0/1784/media_publish' => function () use (&$n) {
            return Http::response(['id' => 'S'.(++$n)]);
        },
        '*/v27.0/1784/media' => Http::sequence()->push(['id' => 'SC1'])->push(['id' => 'SC2']),
        '*/v27.0/SC*' => Http::response(['status_code' => 'FINISHED']),
        '*/v27.0/S1*' => Http::response(['permalink' => null]),
        '*/v27.0/111/photos' => Http::sequence()->push(['id' => 'FP1'])->push(['id' => 'FP2']),
        '*/v27.0/111/photo_stories' => Http::sequence()->push(['success' => true, 'post_id' => 'FS1'])->push(['success' => true, 'post_id' => 'FS2']),
    ]);

    $this->post('/api/v1/social/posts', [
        'format' => 'story', 'targets' => ['instagram', 'facebook'], 'action' => 'publish',
        'media' => [
            ['kind' => 'upload', 'file' => UploadedFile::fake()->image('a.jpg', 1080, 1920)],
            ['kind' => 'upload', 'file' => UploadedFile::fake()->image('b.png', 1080, 1920)],
        ],
    ], ['Accept' => 'application/json'])->assertCreated();

    $post = SocialPost::first();
    expect($post->status)->toBe('published')->and($post->ig_media_id)->toBe('S1')->and($post->fb_post_id)->toBe('FS1');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/1784/media') && $r['media_type'] === 'STORIES');
    expect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/media_publish'))->count())->toBe(2);
});

it('publishes a facebook reel through the hosted upload', function () {
    connectSocial();
    Http::fake([
        '*/v27.0/111/video_reels' => Http::sequence()->push(['video_id' => 'V9', 'upload_url' => 'x'])->push(['success' => true]),
        'rupload.facebook.com/*' => Http::response(['success' => true]),
        '*/v27.0/V9*' => Http::response(['permalink_url' => '/reel/V9']),
    ]);

    $this->post('/api/v1/social/posts', [
        'format' => 'reels', 'caption' => 'Reel', 'targets' => ['facebook'], 'action' => 'publish',
        'media' => [['kind' => 'upload', 'file' => UploadedFile::fake()->create('r.mp4', 500, 'video/mp4'), 'duration_ms' => 30000, 'width' => 1080, 'height' => 1920]],
    ], ['Accept' => 'application/json'])->assertCreated();

    $post = SocialPost::first();
    expect($post->status)->toBe('published')->and($post->fb_post_id)->toBe('V9')->and($post->fb_permalink)->toBe('https://www.facebook.com/reel/V9');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'rupload.facebook.com/video-upload/v27.0/V9') && $r->hasHeader('file_url') && $r->header('Authorization')[0] === 'OAuth PAGE_TOKEN');
});

// --------------------------------------------------------------- validation

it('validates format rules', function () {
    config(['queue.default' => 'database']); // a real background worker (the sync guard is tested separately)
    connectSocial();
    $img = fn ($w = 1080, $h = 1080) => ['kind' => 'upload', 'file' => UploadedFile::fake()->image('i.jpg', $w, $h)];
    $vid = fn ($sec) => ['kind' => 'upload', 'file' => UploadedFile::fake()->create('v.mp4', 100, 'video/mp4'), 'duration_ms' => $sec * 1000];
    $post = fn (array $data) => $this->post('/api/v1/social/posts', $data + ['action' => 'schedule', 'scheduled_at' => now()->addDay()->toIso8601String()], ['Accept' => 'application/json']);

    $post(['format' => 'feed', 'caption' => 'x', 'targets' => ['instagram']])->assertStatus(422)->assertJsonValidationErrors('media');
    $post(['format' => 'feed', 'targets' => ['instagram'], 'media' => [$img(1600, 500)]])->assertStatus(422)->assertJsonValidationErrors('media');
    $post(['format' => 'feed', 'targets' => ['facebook'], 'media' => [$img(), $vid(10)]])->assertStatus(422)->assertJsonValidationErrors('media');
    $post(['format' => 'feed', 'targets' => ['instagram'], 'media' => array_fill(0, 11, $img())])->assertStatus(422)->assertJsonValidationErrors('media');
    $post(['format' => 'reels', 'targets' => ['instagram'], 'media' => [$img()]])->assertStatus(422)->assertJsonValidationErrors('media');
    $post(['format' => 'reels', 'targets' => ['instagram', 'facebook'], 'media' => [$vid(120)]])->assertStatus(422)->assertJsonValidationErrors('media');
    $post(['format' => 'story', 'targets' => ['instagram'], 'media' => [$vid(75)]])->assertStatus(422)->assertJsonValidationErrors('media');
    $post(['format' => 'feed', 'caption' => str_repeat('#a ', 31), 'targets' => ['instagram'], 'media' => [$img()]])->assertStatus(422)->assertJsonValidationErrors('caption');

    // Allowed: text-only Facebook, a 120 s Reel to Instagram only, a carousel of 10.
    $post(['format' => 'feed', 'caption' => 'Teks saja', 'targets' => ['facebook']])->assertCreated();
    $post(['format' => 'reels', 'targets' => ['instagram'], 'media' => [$vid(120)]])->assertCreated();
    $post(['format' => 'feed', 'targets' => ['instagram'], 'media' => array_fill(0, 10, $img(1080, 1350))])->assertCreated();
});

it('keeps drafts loose but rejects a schedule in the past', function () {
    $this->postJson('/api/v1/social/posts', ['format' => 'feed', 'caption' => 'ide', 'targets' => ['instagram'], 'action' => 'draft'])->assertCreated();
    $this->postJson('/api/v1/social/posts', ['format' => 'feed', 'caption' => 'x', 'targets' => ['facebook'], 'action' => 'schedule', 'scheduled_at' => now()->subMinute()->toIso8601String()])
        ->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
    $this->postJson('/api/v1/social/posts', ['format' => 'feed', 'caption' => 'x', 'targets' => ['facebook'], 'action' => 'publish'])->assertStatus(422);
});

it('edits media: keeps, reorders and removes', function () {
    $this->post('/api/v1/social/posts', [
        'format' => 'feed', 'targets' => ['instagram'], 'action' => 'draft',
        'media' => [['kind' => 'upload', 'file' => UploadedFile::fake()->image('a.jpg', 1080, 1080)], ['kind' => 'upload', 'file' => UploadedFile::fake()->image('b.jpg', 1080, 1080)]],
    ], ['Accept' => 'application/json'])->assertCreated();
    $post = SocialPost::with('media')->first();
    [$a, $b] = [$post->media[0], $post->media[1]];

    $this->post("/api/v1/social/posts/{$post->id}", [
        '_method' => 'PUT', 'format' => 'feed', 'targets' => ['instagram'], 'action' => 'draft',
        'media' => [['kind' => 'existing', 'id' => $b->id]],
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(1, 'data.media')->assertJsonPath('data.media.0.id', $b->id);

    Storage::disk('public')->assertMissing($a->path);
    Storage::disk('public')->assertExists($b->path);
});

// ------------------------------------------------------- scheduling & retry

it('schedules a post, prefetches drive media and the scheduler queues it when due', function () {
    Queue::fake();
    connectSocial();
    fakeDriveFolder();

    $this->postJson('/api/v1/social/posts', [
        'format' => 'feed', 'caption' => 'Nanti', 'targets' => ['instagram'], 'drive_folder_url' => DRIVE_FOLDER,
        'media' => [['kind' => 'drive', 'drive_file_id' => 'IMG2']], 'action' => 'schedule', 'scheduled_at' => now()->addHour()->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.media.0.local', false);
    Queue::assertPushed(FetchSocialPostMediaJob::class);

    Artisan::call('social:publish-due');
    Queue::assertNotPushed(PublishSocialPostJob::class);

    $this->travel(61)->minutes();
    Artisan::call('social:publish-due');
    Artisan::call('social:publish-due');
    Queue::assertPushed(PublishSocialPostJob::class, 1);
    expect(SocialPost::first()->status)->toBe('publishing');
});

it('marks partial and retries only the failed target', function () {
    connectSocial();
    Http::fake([
        '*/v27.0/1784/media' => Http::sequence()
            ->push(['error' => ['message' => 'Media download failed', 'code' => 9004, 'error_subcode' => 2207052]], 400)
            ->push(['id' => 'CONTAINER']),
        '*/v27.0/111/photos' => Http::response(['id' => 'P', 'post_id' => '111_1']),
        '*/v27.0/111_1*' => Http::response(['permalink_url' => 'https://facebook.com/1']),
        '*/v27.0/CONTAINER*' => Http::response(['status_code' => 'FINISHED']),
        '*/v27.0/1784/media_publish' => Http::response(['id' => 'IG2']),
        '*/v27.0/IG2*' => Http::response(['permalink' => 'https://instagram.com/p/2']),
    ]);

    $this->post('/api/v1/social/posts', [
        'format' => 'feed', 'caption' => 'Halo', 'targets' => ['facebook', 'instagram'], 'action' => 'publish',
        'media' => [['kind' => 'upload', 'file' => UploadedFile::fake()->image('a.jpg', 1080, 1080)]],
    ], ['Accept' => 'application/json'])->assertCreated();

    $post = SocialPost::first();
    expect($post->status)->toBe('partial')
        ->and($post->errors['instagram'])->toContain('tidak bisa mengambil media')
        ->and($post->fb_post_id)->toBe('111_1');

    $this->putJson("/api/v1/social/posts/{$post->id}", ['format' => 'feed', 'caption' => 'x', 'targets' => ['facebook'], 'action' => 'draft'])->assertStatus(422);

    $this->postJson("/api/v1/social/posts/{$post->id}/publish")->assertOk();
    expect($post->refresh()->status)->toBe('published')->and($post->ig_media_id)->toBe('IG2');
    expect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/111/photos'))->count())->toBe(1);
});

it('marks posts by hand and cancels', function () {
    $post = SocialPost::create(['format' => 'story', 'targets' => ['instagram'], 'status' => 'draft']);

    $this->postJson("/api/v1/social/posts/{$post->id}/mark", ['status' => 'published', 'ig_permalink' => 'https://instagram.com/stories/x'])
        ->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.ig_permalink', 'https://instagram.com/stories/x');
    expect($post->refresh()->published_at)->not->toBeNull();

    $this->postJson("/api/v1/social/posts/{$post->id}/mark", ['status' => 'cancelled'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect($post->refresh()->published_at)->toBeNull();
});

it('needs the publish permission to post or schedule', function () {
    $role = Role::create(['name' => 'writer', 'guard_name' => 'sanctum']);
    $role->givePermissionTo(['social-menu', 'social-list', 'social-create', 'social-edit']);
    $writer = User::factory()->create();
    $writer->assignRole('writer');
    Sanctum::actingAs($writer);
    connectSocial();

    $this->postJson('/api/v1/social/posts', ['format' => 'feed', 'caption' => 'x', 'targets' => ['facebook'], 'action' => 'draft'])->assertCreated();
    $this->postJson('/api/v1/social/posts', ['format' => 'feed', 'caption' => 'x', 'targets' => ['facebook'], 'action' => 'publish'])->assertForbidden();
    $this->getJson('/api/v1/social/settings')->assertOk();
    $this->postJson('/api/v1/social/settings/test')->assertForbidden();
});

it('lists posts with counts and deletes only from OPUS', function () {
    SocialPost::create(['format' => 'feed', 'caption' => 'A', 'targets' => ['facebook'], 'status' => 'draft']);
    SocialPost::create(['format' => 'reels', 'title' => 'E01', 'caption' => 'B', 'targets' => ['instagram'], 'status' => 'published', 'ig_media_id' => '1']);

    $this->getJson('/api/v1/social/posts?status=draft')->assertOk()->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.counts.draft', 1)->assertJsonPath('data.counts.published', 1);
    $this->getJson('/api/v1/social/posts?search=E01')->assertOk()->assertJsonCount(1, 'data.data');
    $this->getJson('/api/v1/social/posts?format=reels')->assertOk()->assertJsonCount(1, 'data.data');

    $this->deleteJson('/api/v1/social/posts/'.SocialPost::where('caption', 'B')->value('id'))->assertOk();
    Http::assertNothingSent();
});

// --------------------------------------------------------------- sheet import

it('imports the content calendar sheet once', function () {
    connectSocial();
    $rows = [
        ['Content Calendar JCD'],
        ['Tanggal', 'Jam', 'Platform', 'Konten', 'Caption + hashtag (salin apa adanya)', 'Status', 'Link post'],
        ['Minggu, 1 Nov 2026', '19.00', 'Instagram', "F3 · Cara kami bekerja (4 foto)\nSematkan setelah tayang.", "Mau bikin website?\n\n#jcd", 'Sudah tayang', DRIVE_FOLDER],
        ['Rabu, 4 Nov 2026', '19.00', 'Instagram Reels', 'E01 · Website lambat', 'Lambat itu bisa diukur', 'Sudah tayang', 'Folder Drive dihapus 25 Nov'],
        ['Selasa, 10 Nov 2026', '07.00', 'Instagram Story', 'Story Hari Pahlawan', '(Story, tanpa caption)', 'Dibatalkan (tanggal 10 Nov sudah lewat)', ''],
        ['Senin, 28 Des 2026', '10.00', 'Instagram + Facebook', 'P20 · Rencana', 'Caption baru', 'Belum tayang', DRIVE_FOLDER, 'Catatan tambahan'],
    ];
    Http::fake([
        'sheets.googleapis.com/v4/spreadsheets/SHEET123456789012345?*' => Http::response(['sheets' => [['properties' => ['title' => 'Minggu 0']]]]),
        'sheets.googleapis.com/v4/spreadsheets/SHEET123456789012345/values/*' => Http::response(['values' => $rows]),
        'www.googleapis.com/drive/v3/files?*' => Http::response(['files' => [
            ['id' => 'IMG1', 'name' => '1.jpg', 'mimeType' => 'image/jpeg', 'imageMediaMetadata' => ['width' => 1080, 'height' => 1350]],
            ['id' => 'IMG2', 'name' => '2.jpg', 'mimeType' => 'image/jpeg', 'imageMediaMetadata' => ['width' => 1080, 'height' => 1350]],
        ]]),
    ]);
    $url = 'https://docs.google.com/spreadsheets/d/SHEET123456789012345/edit?usp=sharing';

    $preview = $this->postJson('/api/v1/social/import/preview', ['url' => $url])->assertOk()
        ->assertJsonPath('data.summary.new', 4)->assertJsonPath('data.summary.published', 2)
        ->assertJsonPath('data.summary.cancelled', 1)->assertJsonPath('data.summary.draft', 1)
        ->json('data.rows');
    $keyOf = fn (string $prefix) => collect($preview)->first(fn ($r) => str_starts_with($r['title'], $prefix))['key'];

    // Only the picked rows are imported.
    $this->postJson('/api/v1/social/import', ['url' => $url, 'keys' => []])->assertStatus(422)->assertJsonValidationErrors('keys');
    $this->postJson('/api/v1/social/import', ['url' => $url, 'keys' => [$keyOf('E01'), $keyOf('P20')]])->assertOk()
        ->assertJsonPath('data.created', 2)->assertJsonPath('data.skipped', 0);
    expect(SocialPost::pluck('title')->all())->toHaveCount(2);

    // Without keys: every new row; the two already imported are skipped.
    $this->postJson('/api/v1/social/import', ['url' => $url])->assertOk()->assertJsonPath('data.created', 2)->assertJsonPath('data.skipped', 2);
    $this->postJson('/api/v1/social/import', ['url' => $url])->assertOk()->assertJsonPath('data.created', 0)->assertJsonPath('data.skipped', 4);

    $f3 = SocialPost::with('media')->where('title', 'like', 'F3%')->first();
    expect($f3->status)->toBe('published')->and($f3->format)->toBe('feed')->and($f3->notes)->toContain('Sematkan')
        ->and($f3->media)->toHaveCount(2)->and($f3->scheduled_at->toIso8601String())->toBe('2026-11-01T12:00:00+00:00');

    $reel = SocialPost::where('title', 'like', 'E01%')->first();
    expect($reel->format)->toBe('reels')->and($reel->drive_folder_url)->toBeNull();

    $story = SocialPost::where('format', 'story')->first();
    expect($story->status)->toBe('cancelled')->and($story->caption)->toBeNull();

    $plan = SocialPost::where('title', 'like', 'P20%')->first();
    expect($plan->status)->toBe('draft')->and($plan->targets())->toBe(['facebook', 'instagram'])->and($plan->notes)->toContain('Catatan tambahan');
});

it('maps meta errors to friendly messages', function () {
    expect(MetaGraphService::friendlyError(['code' => 190, 'message' => 'expired']))->toContain('Hubungkan ulang')
        ->and(MetaGraphService::friendlyError(['code' => 4, 'message' => 'limit']))->toContain('per jam')->not->toContain('100 posting')
        ->and(MetaGraphService::friendlyError(['code' => 9, 'error_subcode' => 2207042, 'message' => 'max']))->toContain('100 posting per 24 jam');
});
