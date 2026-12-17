<?php

namespace App\Services\Social;

use App\Models\SocialSetting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Read-only Google Drive + Sheets access with a plain API key (free, no
 * billing): lists a media folder, downloads its files and reads the old
 * content-calendar sheet. Works for files shared "Anyone with the link".
 */
class GoogleDriveService
{
    private const DRIVE = 'https://www.googleapis.com/drive/v3';

    private const SHEETS = 'https://sheets.googleapis.com/v4/spreadsheets';

    public function apiKey(): ?string
    {
        return SocialSetting::current()->googleApiKey();
    }

    public function isConfigured(): bool
    {
        return filled($this->apiKey());
    }

    public static function folderIdFromUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (preg_match('~/folders/([A-Za-z0-9_-]{10,})~', $url, $m) || preg_match('~[?&]id=([A-Za-z0-9_-]{10,})~', $url, $m)) {
            return $m[1];
        }

        return preg_match('~^[A-Za-z0-9_-]{10,}$~', $url) ? $url : null;
    }

    public static function spreadsheetIdFromUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if (preg_match('~/spreadsheets/d/([A-Za-z0-9_-]{10,})~', $url, $m)) {
            return $m[1];
        }

        return preg_match('~^[A-Za-z0-9_-]{20,}$~', $url) ? $url : null;
    }

    /**
     * Images and videos of a folder, in natural name order (1, 2, 10).
     *
     * @return array<int, array{id: string, name: string, mime: string, type: string, size: ?int, width: ?int, height: ?int, duration_ms: ?int, is_cover: bool}>
     */
    public function listFolder(string $folderId): array
    {
        $files = [];
        $pageToken = null;
        do {
            $data = $this->check($this->http()->get(self::DRIVE.'/files', array_filter([
                'q' => "'{$folderId}' in parents and trashed = false",
                'fields' => 'nextPageToken,files(id,name,mimeType,size,imageMediaMetadata(width,height,rotation),videoMediaMetadata(width,height,durationMillis))',
                'pageSize' => 200,
                'supportsAllDrives' => 'true',
                'includeItemsFromAllDrives' => 'true',
                'pageToken' => $pageToken,
                'key' => $this->requireKey(),
            ])), 'folder');
            array_push($files, ...($data['files'] ?? []));
            $pageToken = $data['nextPageToken'] ?? null;
        } while ($pageToken);

        $media = collect($files)
            ->filter(fn ($f) => str_starts_with($f['mimeType'] ?? '', 'image/') || str_starts_with($f['mimeType'] ?? '', 'video/'))
            ->map(function ($f) {
                $isVideo = str_starts_with($f['mimeType'], 'video/');
                $meta = $isVideo ? ($f['videoMediaMetadata'] ?? []) : ($f['imageMediaMetadata'] ?? []);
                [$w, $h] = [$meta['width'] ?? null, $meta['height'] ?? null];
                if (! $isVideo && in_array((int) ($meta['rotation'] ?? 0), [1, 3], true)) {
                    [$w, $h] = [$h, $w]; // rotated 90/270 degrees
                }

                return [
                    'id' => $f['id'],
                    'name' => $f['name'],
                    'mime' => $f['mimeType'],
                    'type' => $isVideo ? 'video' : 'image',
                    'size' => isset($f['size']) ? (int) $f['size'] : null,
                    'width' => $w ? (int) $w : null,
                    'height' => $h ? (int) $h : null,
                    'duration_ms' => isset($meta['durationMillis']) ? (int) $meta['durationMillis'] : null,
                    'is_cover' => ! $isVideo && (bool) preg_match('/(cover|sampul|thumbnail)/i', pathinfo($f['name'], PATHINFO_FILENAME)),
                ];
            })
            ->sort(fn ($a, $b) => strnatcasecmp($a['name'], $b['name']))
            ->values()
            ->all();

        return $media;
    }

    /** Streams a file to a local path (large videos never sit in memory). */
    public function download(string $fileId, string $destination): void
    {
        @mkdir(dirname($destination), 0775, true);
        $response = $this->http()->timeout(900)->sink($destination)->get(self::DRIVE.'/files/'.rawurlencode($fileId), [
            'alt' => 'media',
            'supportsAllDrives' => 'true',
            'key' => $this->requireKey(),
        ]);

        if (! $response->successful()) {
            @unlink($destination);
            $this->check($response, 'file');
        }
        if (! is_file($destination) || filesize($destination) === 0) {
            file_put_contents($destination, $response->body()); // faked/odd clients that skip the sink
        }
    }

    /**
     * Every tab of a spreadsheet as rows of strings.
     *
     * @return array<string, array<int, array<int, string>>>
     */
    public function sheetValues(string $spreadsheetId): array
    {
        $meta = $this->check($this->http()->get(self::SHEETS.'/'.rawurlencode($spreadsheetId), [
            'fields' => 'sheets.properties.title',
            'key' => $this->requireKey(),
        ]), 'sheet');

        $tabs = [];
        foreach ($meta['sheets'] ?? [] as $sheet) {
            $title = $sheet['properties']['title'] ?? null;
            if ($title === null) {
                continue;
            }
            $data = $this->check($this->http()->get(self::SHEETS.'/'.rawurlencode($spreadsheetId).'/values/'.rawurlencode("'".str_replace("'", "''", $title)."'"), [
                'valueRenderOption' => 'FORMATTED_VALUE',
                'key' => $this->requireKey(),
            ]), 'sheet');
            $tabs[$title] = array_map(fn ($row) => array_map(fn ($v) => (string) $v, $row), $data['values'] ?? []);
        }

        return $tabs;
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->timeout(60)->connectTimeout(15);
    }

    private function requireKey(): string
    {
        return $this->apiKey() ?: throw new RuntimeException('API key Google belum diisi. Buka Pengaturan Konten Sosial → Google Drive.');
    }

    private function check(Response $response, string $what): array
    {
        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $status = $response->status();
        $message = $response->json('error.message') ?? "HTTP {$status}";
        $reason = $response->json('error.errors.0.reason') ?? $response->json('error.status');

        $hint = match (true) {
            $status === 404 => match ($what) {
                'folder' => 'Folder Drive tidak ditemukan atau belum dibagikan "Siapa saja yang memiliki link".',
                'sheet' => 'Sheet tidak ditemukan atau belum dibagikan "Siapa saja yang memiliki link".',
                default => 'File Drive tidak ditemukan atau belum dibagikan "Siapa saja yang memiliki link".',
            },
            $status === 403 && (str_contains((string) $reason, 'accessNotConfigured') || str_contains($message, 'has not been used') || str_contains($message, 'is disabled')) => 'Google Drive API / Google Sheets API belum diaktifkan di project Google Cloud API key ini.',
            $status === 403 && in_array($reason, ['forbidden', 'insufficientFilePermissions', 'PERMISSION_DENIED'], true) => 'Tidak punya akses. Bagikan folder/sheet ke "Siapa saja yang memiliki link" (Viewer).',
            in_array($status, [400, 403], true) && str_contains($message, 'API key') => 'API key Google tidak valid atau dibatasi untuk API lain.',
            $status === 429 || ($status === 403 && str_contains((string) $reason, 'RateLimit')) => 'Batas permintaan Google tercapai. Coba lagi beberapa menit lagi.',
            default => null,
        };

        throw new RuntimeException($hint ? "{$hint} (Google: {$message})" : "Google: {$message}");
    }
}
