<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Resources\PaginateResource;
use App\Http\Resources\SocialPostResource;
use App\Jobs\FetchSocialPostMediaJob;
use App\Jobs\PublishSocialPostJob;
use App\Models\SocialPost;
use App\Models\SocialPostMedia;
use App\Models\SocialSetting;
use App\Services\Social\GoogleDriveService;
use App\Services\Social\SocialMediaStore;
use App\Support\QueueMode;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Middleware\PermissionMiddleware;

/**
 * Konten Sosial: the content calendar for the Facebook Page and Instagram.
 * Posts are Feed (one image/video or a carousel), Reels or Story; media are
 * uploaded or picked from a Google Drive folder. Saved as a draft,
 * scheduled, or published right away (queue job). Deleting a post only
 * removes it from OPUS, never from Facebook/Instagram.
 */
class SocialPostController extends Controller implements HasMiddleware
{
    private const IG_CAPTION_MAX = 2200;

    private const IG_HASHTAG_MAX = 30;

    private const IG_RATIO_MIN = 0.8;   // 4:5

    private const IG_RATIO_MAX = 1.91;  // 1.91:1

    private const MAX_ITEMS = 10;

    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['social-menu|social-list']), only: ['index', 'show']),
            new Middleware(PermissionMiddleware::using(['social-create']), only: ['store']),
            new Middleware(PermissionMiddleware::using(['social-edit']), only: ['update', 'mark']),
            new Middleware(PermissionMiddleware::using(['social-create|social-edit']), only: ['driveFolder']),
            new Middleware(PermissionMiddleware::using(['social-delete']), only: ['destroy']),
            new Middleware(PermissionMiddleware::using(['social-publish']), only: ['publish']),
        ];
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:255',
            'status' => ['nullable', Rule::in(SocialPost::STATUSES)],
            'format' => ['nullable', Rule::in(SocialPost::FORMATS)],
            'row_per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $posts = SocialPost::with(['creator:id,name', 'media'])
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['format'] ?? null, fn ($q, $format) => $q->where('format', $format))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($w) => $w->where('caption', 'like', "%{$search}%")->orWhere('title', 'like', "%{$search}%")))
            ->orderByRaw('COALESCE(scheduled_at, published_at, created_at) DESC')
            ->orderByDesc('id')
            ->paginate((int) ($filters['row_per_page'] ?? 20));

        $payload = PaginateResource::make($posts, SocialPostResource::class)->toArray($request);
        $payload['counts'] = SocialPost::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return ResponseHelper::jsonResponse(true, 'Social Posts Retrieved Successfully', $payload, 200);
    }

    public function show(string $id)
    {
        $post = SocialPost::with(['creator:id,name', 'media'])->find($id);

        return $post
            ? ResponseHelper::jsonResponse(true, 'Social Post Retrieved Successfully', SocialPostResource::make($post), 200)
            : ResponseHelper::jsonResponse(false, 'Posting tidak ditemukan', null, 404);
    }

    public function store(Request $request, GoogleDriveService $drive, SocialMediaStore $store)
    {
        return $this->save($request, new SocialPost(['created_by' => $request->user()?->id]), 201, $drive, $store);
    }

    public function update(Request $request, string $id, GoogleDriveService $drive, SocialMediaStore $store)
    {
        $post = SocialPost::with('media')->find($id);
        if (! $post) {
            return ResponseHelper::jsonResponse(false, 'Posting tidak ditemukan', null, 404);
        }
        if (! $post->isEditable()) {
            return ResponseHelper::jsonResponse(false, 'Posting yang sudah/sedang terkirim tidak bisa diubah.', null, 422);
        }

        return $this->save($request, $post, 200, $drive, $store);
    }

    /** Images/videos of a shared Google Drive folder, to pick from in the composer. */
    public function driveFolder(Request $request, GoogleDriveService $drive)
    {
        $data = $request->validate(['url' => 'required|string|max:500']);
        $folderId = GoogleDriveService::folderIdFromUrl($data['url']);
        if (! $folderId) {
            throw ValidationException::withMessages(['url' => 'Link folder Google Drive tidak dikenali.']);
        }

        try {
            $files = $drive->listFolder($folderId);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        return ResponseHelper::jsonResponse(true, 'Drive Folder Retrieved Successfully', [
            'folder_id' => $folderId,
            'files' => array_map(fn ($f) => $f + ['thumbnail_url' => 'https://drive.google.com/thumbnail?id='.urlencode($f['id']).'&sz=w600'], $files),
        ], 200);
    }

    /** Post now, or retry the targets that failed. */
    public function publish(string $id)
    {
        $post = SocialPost::with('media')->find($id);
        if (! $post) {
            return ResponseHelper::jsonResponse(false, 'Posting tidak ditemukan', null, 404);
        }
        if (! in_array($post->status, ['draft', 'scheduled', 'failed', 'partial'], true) || $post->pendingTargets() === []) {
            return ResponseHelper::jsonResponse(false, 'Posting ini tidak perlu dikirim lagi.', null, 422);
        }
        if (! SocialSetting::current()->isConnected()) {
            return ResponseHelper::jsonResponse(false, 'Facebook Page belum terhubung. Buka Pengaturan Konten Sosial.', null, 422);
        }
        if (! $post->hasSentSomething()) {
            $this->validateContent($post->format, $post->targets(), $post->caption, $post->link, $post->items()->all(), $post->cover());
        }
        if (QueueMode::isSync() && $post->needsBackgroundQueue()) {
            return ResponseHelper::jsonResponse(false, QueueMode::SYNC_MESSAGE, null, 422);
        }

        $this->queuePublish($post);

        return ResponseHelper::jsonResponse(true, 'Posting sedang dikirim', SocialPostResource::make($post->load('creator:id,name', 'media')), 200);
    }

    /**
     * Manual status: posted by hand (e.g. a Story from the phone), cancelled,
     * or back to draft.
     */
    public function mark(Request $request, string $id)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['published', 'cancelled', 'draft'])],
            'ig_permalink' => 'nullable|url:http,https|max:500',
            'fb_permalink' => 'nullable|url:http,https|max:500',
        ]);
        $post = SocialPost::with('media')->find($id);
        if (! $post) {
            return ResponseHelper::jsonResponse(false, 'Posting tidak ditemukan', null, 404);
        }
        if ($post->status === 'publishing') {
            return ResponseHelper::jsonResponse(false, 'Posting sedang dikirim, tunggu sampai selesai.', null, 422);
        }
        if ($data['status'] !== 'published' && $post->hasSentSomething()) {
            return ResponseHelper::jsonResponse(false, 'Posting ini sudah terkirim lewat OPUS.', null, 422);
        }

        $fill = ['status' => $data['status'], 'updated_by' => $request->user()?->id];
        if ($data['status'] === 'published') {
            $fill += [
                'published_at' => $post->published_at ?? now(),
                'errors' => null,
                'ig_permalink' => $data['ig_permalink'] ?? $post->ig_permalink,
                'fb_permalink' => $data['fb_permalink'] ?? $post->fb_permalink,
            ];
        } else {
            $fill['published_at'] = null;
        }
        $post->forceFill($fill)->save();

        $message = ['published' => 'Ditandai sudah tayang', 'cancelled' => 'Posting dibatalkan', 'draft' => 'Dikembalikan ke draft'][$data['status']];

        return ResponseHelper::jsonResponse(true, $message, SocialPostResource::make($post->refresh()->load('creator:id,name', 'media')), 200);
    }

    public function destroy(string $id)
    {
        $post = SocialPost::with('media')->find($id);
        if (! $post) {
            return ResponseHelper::jsonResponse(false, 'Posting tidak ditemukan', null, 404);
        }
        if ($post->status === 'publishing') {
            return ResponseHelper::jsonResponse(false, 'Posting sedang dikirim, tunggu sampai selesai.', null, 422);
        }

        foreach ($post->media as $media) {
            $media->deleteFile();
        }
        $post->delete();

        return ResponseHelper::jsonResponse(true, 'Posting dihapus dari OPUS', null, 200);
    }

    // -----------------------------------------------------------------------

    private function save(Request $request, SocialPost $post, int $status, GoogleDriveService $drive, SocialMediaStore $store)
    {
        $data = $request->validate([
            'format' => ['required', Rule::in(SocialPost::FORMATS)],
            'title' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:5000',
            'caption' => 'nullable|string|max:20000',
            'link' => 'nullable|url:http,https|max:500',
            'targets' => 'required|array|min:1',
            'targets.*' => ['string', Rule::in(SocialPost::TARGETS)],
            'drive_folder_url' => 'nullable|string|max:500',
            'share_to_feed' => 'nullable|boolean',
            'cover_offset_ms' => 'nullable|integer|min:0|max:900000',
            'media' => 'nullable|array|max:'.(self::MAX_ITEMS + 1),
            'media.*.kind' => ['required', Rule::in(['existing', 'drive', 'upload'])],
            'media.*.id' => 'nullable|integer',
            'media.*.drive_file_id' => 'nullable|string|max:200',
            'media.*.file' => 'nullable|file|mimetypes:image/jpeg,image/png,video/mp4,video/quicktime|max:307200',
            'media.*.role' => ['nullable', Rule::in(['item', 'cover'])],
            'media.*.width' => 'nullable|integer|min:1|max:20000',
            'media.*.height' => 'nullable|integer|min:1|max:20000',
            'media.*.duration_ms' => 'nullable|integer|min:0',
            'action' => ['required', Rule::in(['draft', 'schedule', 'publish'])],
            'scheduled_at' => 'nullable|required_if:action,schedule|date',
        ], [
            'scheduled_at.required_if' => 'Isi tanggal & jam jadwal.',
            'media.*.file.max' => 'Ukuran file maksimal 300 MB.',
            'media.*.file.mimetypes' => 'Gunakan gambar JPG/PNG atau video MP4/MOV.',
        ]);

        $action = $data['action'];
        if ($action !== 'draft' && ! $request->user()?->can('social-publish')) {
            return ResponseHelper::jsonResponse(false, 'Anda tidak punya izin memposting/menjadwalkan.', null, 403);
        }
        if ($action === 'publish' && ! SocialSetting::current()->isConnected()) {
            return ResponseHelper::jsonResponse(false, 'Facebook Page belum terhubung. Buka Pengaturan Konten Sosial.', null, 422);
        }
        if ($action === 'schedule' && now()->greaterThanOrEqualTo($data['scheduled_at'])) {
            throw ValidationException::withMessages(['scheduled_at' => 'Waktu jadwal harus di masa depan.']);
        }

        $targets = array_values(array_unique($data['targets']));
        $caption = filled($data['caption'] ?? null) ? trim($data['caption']) : null;
        $media = $this->coverRoles($data['format'], $this->resolveMedia($data['media'] ?? [], $request, $post, $data['drive_folder_url'] ?? null, $drive));
        $items = array_values(array_filter($media, fn ($m) => $m['role'] === 'item'));
        $cover = collect($media)->firstWhere('role', 'cover');

        if ($action !== 'draft') {
            $this->validateContent($data['format'], $targets, $caption, $data['link'] ?? null, $items, $cover);
            if (QueueMode::isSync() && in_array('instagram', $targets, true) && collect($items)->contains('type', 'video')) {
                return ResponseHelper::jsonResponse(false, QueueMode::SYNC_MESSAGE, null, 422);
            }
        } else {
            $this->validateBasics($data['format'], $items, $cover);
        }

        DB::transaction(function () use ($post, $data, $targets, $caption, $action, $media, $store, $request) {
            $post->fill([
                'format' => $data['format'],
                'title' => filled($data['title'] ?? null) ? trim($data['title']) : null,
                'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null,
                'caption' => $caption,
                'link' => $data['link'] ?? null,
                'targets' => $targets,
                'drive_folder_url' => filled($data['drive_folder_url'] ?? null) ? trim($data['drive_folder_url']) : null,
                'share_to_feed' => (bool) ($data['share_to_feed'] ?? true),
                'cover_offset_ms' => $data['cover_offset_ms'] ?? null,
                'status' => $action === 'schedule' ? 'scheduled' : 'draft',
                'scheduled_at' => $data['scheduled_at'] ?? null, // the planned date for drafts
                'errors' => null,
                'progress' => null,
                'updated_by' => $request->user()?->id,
            ])->save();

            $this->syncMedia($post, $media, $store);
        });

        $post->load('media');
        if ($action === 'publish') {
            $this->queuePublish($post);
        } elseif ($action === 'schedule' && $post->media->contains(fn ($m) => ! $m->isLocal())) {
            FetchSocialPostMediaJob::dispatch($post->id); // copy Drive files early
        }

        $message = ['draft' => 'Draft disimpan', 'schedule' => 'Posting dijadwalkan', 'publish' => 'Posting sedang dikirim'][$action];

        return ResponseHelper::jsonResponse(true, $message, SocialPostResource::make($post->refresh()->load('creator:id,name', 'media')), $status);
    }

    /**
     * The posted media list as plain descriptors (validated, not stored yet).
     *
     * @return array<int, array{kind: string, role: string, type: string, model: ?SocialPostMedia, file: ?UploadedFile, attrs: array, width: ?int, height: ?int, duration_ms: ?int}>
     */
    private function resolveMedia(array $input, Request $request, SocialPost $post, ?string $folderUrl, GoogleDriveService $drive): array
    {
        $driveFiles = null;
        $out = [];

        foreach ($input as $i => $row) {
            $role = $row['role'] ?? 'item';
            if ($row['kind'] === 'existing') {
                $model = $post->exists ? $post->media->firstWhere('id', (int) ($row['id'] ?? 0)) : null;
                if (! $model) {
                    throw ValidationException::withMessages(["media.{$i}" => 'Media tidak ditemukan.']);
                }
                $out[] = ['kind' => 'existing', 'role' => $role, 'type' => $model->type, 'model' => $model, 'file' => null, 'attrs' => [],
                    'width' => $model->width, 'height' => $model->height, 'duration_ms' => $model->duration_ms];
            } elseif ($row['kind'] === 'drive') {
                if ($driveFiles === null) {
                    $folderId = GoogleDriveService::folderIdFromUrl($folderUrl);
                    if (! $folderId) {
                        throw ValidationException::withMessages(['drive_folder_url' => 'Isi link folder Google Drive.']);
                    }
                    try {
                        $driveFiles = collect($drive->listFolder($folderId))->keyBy('id');
                    } catch (RuntimeException $e) {
                        throw ValidationException::withMessages(['drive_folder_url' => $e->getMessage()]);
                    }
                }
                $f = $driveFiles->get($row['drive_file_id'] ?? '');
                if (! $f) {
                    throw ValidationException::withMessages(["media.{$i}" => 'File tidak ada di folder Drive tersebut.']);
                }
                $out[] = ['kind' => 'drive', 'role' => $role, 'type' => $f['type'], 'model' => null, 'file' => null,
                    'attrs' => ['name' => $f['name'], 'mime' => $f['mime'], 'size' => $f['size'], 'drive_file_id' => $f['id']],
                    'width' => $f['width'], 'height' => $f['height'], 'duration_ms' => $f['duration_ms']];
            } else {
                $file = $request->file("media.{$i}.file");
                if (! $file instanceof UploadedFile) {
                    throw ValidationException::withMessages(["media.{$i}" => 'File belum dipilih.']);
                }
                $type = str_starts_with((string) $file->getMimeType(), 'video/') ? 'video' : 'image';
                $size = $type === 'image' ? @getimagesize($file->getRealPath()) : null;
                $out[] = ['kind' => 'upload', 'role' => $role, 'type' => $type, 'model' => null, 'file' => $file,
                    'attrs' => ['name' => $file->getClientOriginalName()],
                    'width' => $size[0] ?? ($row['width'] ?? null), 'height' => $size[1] ?? ($row['height'] ?? null),
                    'duration_ms' => $type === 'video' ? ($row['duration_ms'] ?? null) : null];
            }
        }

        return $out;
    }

    private function syncMedia(SocialPost $post, array $media, SocialMediaStore $store): void
    {
        $keep = collect($media)->where('kind', 'existing')->map(fn ($m) => $m['model']->id)->all();
        foreach ($post->media()->whereNotIn('id', $keep)->get() as $old) {
            $old->deleteFile();
            $old->delete();
        }

        foreach (array_values($media) as $position => $m) {
            $attrs = ['position' => $position, 'role' => $m['role'], 'width' => $m['width'], 'height' => $m['height'], 'duration_ms' => $m['duration_ms']];
            if ($m['kind'] === 'existing') {
                $m['model']->forceFill($attrs)->save();
            } elseif ($m['kind'] === 'drive') {
                $post->media()->create($attrs + $m['attrs'] + ['type' => $m['type']]);
            } else {
                $stored = $store->storeUpload($m['file'], $m['type']);
                $post->media()->create(array_merge($attrs, $m['attrs'], [
                    'type' => $m['type'], 'path' => $stored['path'], 'mime' => $stored['mime'], 'size' => $stored['size'],
                    'width' => $stored['width'] ?? $m['width'], 'height' => $stored['height'] ?? $m['height'],
                ]));
            }
        }
    }

    /**
     * Only Reels have a cover. A Reels post with its video plus an image
     * (e.g. cover.png from the Drive folder) uses that image as the cover
     * automatically, preferring one named cover/sampul/thumbnail; without
     * an image the cover comes from cover_offset_ms (a second in the video).
     */
    private function coverRoles(string $format, array $media): array
    {
        if ($format !== 'reels') {
            return array_map(fn ($m) => ['role' => 'item'] + $m, $media);
        }
        if (collect($media)->contains('role', 'cover')) {
            return $media;
        }
        $items = array_filter($media, fn ($m) => $m['role'] === 'item');
        $images = array_filter($items, fn ($m) => $m['type'] === 'image');
        if (! $images || count(array_filter($items, fn ($m) => $m['type'] === 'video')) !== 1) {
            return $media;
        }
        $name = fn ($m) => (string) ($m['model']->name ?? $m['attrs']['name'] ?? '');
        $pick = collect($images)->keys()->first(fn ($k) => preg_match('/cover|sampul|thumbnail/i', $name($media[$k])))
            ?? array_key_first($images);
        $media[$pick]['role'] = 'cover';

        return $media;
    }

    /** Shape rules that hold even for drafts. */
    private function validateBasics(string $format, array $items, ?array $cover): void
    {
        $errors = [];
        if (count($items) > self::MAX_ITEMS) {
            $errors['media'] = 'Maksimal '.self::MAX_ITEMS.' gambar/video per posting.';
        }
        if ($cover && ($format !== 'reels' || $cover['type'] !== 'image')) {
            $errors['media'] = 'Sampul hanya untuk Reels dan harus berupa gambar.';
        }
        if ($format === 'reels' && (count($items) > 1 || (count($items) === 1 && $items[0]['type'] !== 'video'))) {
            $errors['media'] = 'Reels berisi tepat 1 video (sampul boleh 1 gambar).';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Rules Facebook/Instagram would otherwise reject only at publish time. */
    private function validateContent(string $format, array $targets, ?string $caption, ?string $link, array $items, $cover): void
    {
        $items = array_map(fn ($m) => $m instanceof SocialPostMedia
            ? ['type' => $m->type, 'width' => $m->width, 'height' => $m->height, 'duration_ms' => $m->duration_ms, 'role' => $m->role]
            : $m, $items);
        $cover = $cover instanceof SocialPostMedia ? ['type' => $cover->type, 'role' => 'cover'] : $cover;
        $this->validateBasics($format, $items, $cover);

        $errors = [];
        $ig = in_array('instagram', $targets, true);
        $fb = in_array('facebook', $targets, true);
        $count = count($items);
        $videos = array_values(array_filter($items, fn ($m) => $m['type'] === 'video'));
        $seconds = fn ($m) => $m['duration_ms'] !== null ? $m['duration_ms'] / 1000 : null;

        if ($format === 'feed') {
            if ($count === 0 && ($ig || (! $caption && ! $link))) {
                $errors['media'] = $ig ? 'Instagram wajib memakai gambar atau video.' : 'Isi caption, link, atau media.';
            }
            if ($fb && $count > 1 && $videos) {
                $errors['media'] = 'Album Facebook hanya bisa berisi foto. Hapus video atau hilangkan centang Facebook.';
            }
            if ($ig && $count > 1) {
                foreach ($videos as $v) {
                    if (($s = $seconds($v)) !== null && $s > 60) {
                        $errors['media'] = 'Video di carousel Instagram maksimal 60 detik.';
                    }
                }
            }
            if ($ig) {
                foreach ($items as $m) {
                    if ($m['type'] === 'image' && $m['width'] && $m['height']) {
                        $r = $m['width'] / $m['height'];
                        if ($r < self::IG_RATIO_MIN - 0.005 || $r > self::IG_RATIO_MAX + 0.005) {
                            $errors['media'] = 'Rasio gambar Feed Instagram harus antara 4:5 (potret) dan 1,91:1 (lanskap). Contoh aman: 1080×1080 atau 1080×1350.';
                        }
                    }
                }
            }
        }

        if ($format === 'reels' || ($format === 'feed' && $count === 1 && $videos)) {
            if ($format === 'reels' && $count !== 1) {
                $errors['media'] = 'Reels membutuhkan 1 video.';
            }
            if ($videos && ($s = $seconds($videos[0])) !== null) {
                if ($s < 3) {
                    $errors['media'] = 'Video minimal 3 detik.';
                } elseif ($ig && $s > 900) {
                    $errors['media'] = 'Reels Instagram maksimal 15 menit.';
                } elseif ($format === 'reels' && $fb && $s > 90) {
                    $errors['media'] = 'Reels Facebook maksimal 90 detik. Hilangkan centang Facebook atau pendekkan video.';
                }
            }
        }

        if ($format === 'story') {
            if ($count === 0) {
                $errors['media'] = 'Story membutuhkan minimal 1 gambar/video.';
            }
            foreach ($videos as $v) {
                if (($s = $seconds($v)) !== null && $s > 60) {
                    $errors['media'] = 'Video Story maksimal 60 detik per frame.';
                }
            }
        }

        if ($ig && $format !== 'story' && $caption) {
            if (mb_strlen($caption) > self::IG_CAPTION_MAX) {
                $errors['caption'] = 'Caption Instagram maksimal '.self::IG_CAPTION_MAX.' karakter.';
            } elseif (preg_match_all('/#[\p{L}\p{N}_]+/u', $caption) > self::IG_HASHTAG_MAX) {
                $errors['caption'] = 'Instagram maksimal '.self::IG_HASHTAG_MAX.' hashtag.';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function queuePublish(SocialPost $post): void
    {
        // Keep what already went out (e.g. Story frames already posted); start the rest fresh.
        $progress = $post->progress ?? [];
        if (isset($progress['ig']['units'])) {
            $progress['ig']['units'] = array_map(fn ($u) => $u['media'] ? $u : ['container' => null, 'children' => null, 'media' => null], $progress['ig']['units']);
        }
        unset($progress['errors'], $progress['rounds'], $progress['rate_waits'], $progress['retry_at'], $progress['ig']['status']);
        $progress['started_at'] = now()->toIso8601String();

        $post->forceFill(['status' => 'publishing', 'errors' => null, 'progress' => $progress ?: null])->save();
        PublishSocialPostJob::dispatch($post->id);
    }
}
