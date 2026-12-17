<?php

namespace App\Services\Social;

use App\Models\SocialPost;
use App\Models\SocialPostMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Puts post media on the public disk (Instagram fetches them by URL).
 * Images become JPEG (Instagram accepts JPEG only); videos are kept as-is.
 */
class SocialMediaStore
{
    public function __construct(private GoogleDriveService $drive) {}

    /** @return array{path: string, mime: string, size: int, width: ?int, height: ?int} */
    public function storeUpload(UploadedFile $file, string $type): array
    {
        if ($type === 'video') {
            $ext = strtolower($file->getClientOriginalExtension() ?: 'mp4');
            $path = $this->newPath(in_array($ext, ['mp4', 'mov', 'm4v'], true) ? $ext : 'mp4');
            $this->disk()->putFileAs(dirname($path), $file, basename($path));

            return ['path' => $path, 'mime' => $file->getMimeType() ?: 'video/mp4', 'size' => (int) $file->getSize(), 'width' => null, 'height' => null];
        }

        return $this->storeImageFrom($file->getRealPath(), $file->getMimeType());
    }

    /** Copies a Drive file in (no-op when already local). */
    public function ensureLocal(SocialPostMedia $media): void
    {
        if ($media->isLocal()) {
            return;
        }
        if (! $media->drive_file_id) {
            throw new RuntimeException('Media "'.($media->name ?: $media->id).'" tidak punya file.');
        }

        $tmp = storage_path('app/social-tmp/'.Str::uuid());
        try {
            $this->drive->download($media->drive_file_id, $tmp);

            if ($media->type === 'video') {
                $ext = strtolower(pathinfo((string) $media->name, PATHINFO_EXTENSION));
                $path = $this->newPath(in_array($ext, ['mp4', 'mov', 'm4v'], true) ? $ext : 'mp4');
                $stream = fopen($tmp, 'r');
                $this->disk()->writeStream($path, $stream);
                is_resource($stream) && fclose($stream);
                $media->forceFill(['path' => $path, 'size' => filesize($tmp) ?: $media->size])->save();
            } else {
                $stored = $this->storeImageFrom($tmp, $media->mime);
                $media->forceFill([
                    'path' => $stored['path'], 'mime' => $stored['mime'], 'size' => $stored['size'],
                    'width' => $stored['width'] ?? $media->width, 'height' => $stored['height'] ?? $media->height,
                ])->save();
            }
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array{path: string, mime: string, size: int, width: ?int, height: ?int} */
    private function storeImageFrom(string $source, ?string $mime): array
    {
        $info = @getimagesize($source);
        $path = $this->newPath('jpg');

        if (($info['mime'] ?? $mime) === 'image/jpeg') {
            $stream = fopen($source, 'r');
            $this->disk()->writeStream($path, $stream);
            is_resource($stream) && fclose($stream);
        } else {
            $src = @imagecreatefromstring((string) file_get_contents($source));
            if (! $src) {
                throw new RuntimeException('Gambar tidak bisa dibaca (gunakan JPG atau PNG).');
            }
            $canvas = imagecreatetruecolor(imagesx($src), imagesy($src));
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopy($canvas, $src, 0, 0, 0, 0, imagesx($src), imagesy($src));
            ob_start();
            imagejpeg($canvas, null, 92);
            $this->disk()->put($path, ob_get_clean());
        }

        return [
            'path' => $path,
            'mime' => 'image/jpeg',
            'size' => (int) $this->disk()->size($path),
            'width' => $info[0] ?? null,
            'height' => $info[1] ?? null,
        ];
    }

    private function newPath(string $ext): string
    {
        return 'social/'.now()->format('Y/m').'/'.Str::uuid().'.'.$ext;
    }

    private function disk()
    {
        return Storage::disk(SocialPost::IMAGE_DISK);
    }
}
