<?php

namespace App\Services\Social;

use App\Models\SocialPost;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * One-time import of the old "Content Calendar" Google Sheet: every tab, the
 * row holding "Tanggal" as header, then columns found by name (Tanggal, Jam,
 * Platform, Konten, Caption, Status, Link). "Sudah tayang" rows become
 * published (by hand), "Dibatalkan" cancelled, anything else a draft with
 * the planned date: nothing is scheduled automatically. Re-importing skips
 * rows already imported.
 */
class SheetCalendarImporter
{
    private const MONTHS = [
        'jan' => 1, 'januari' => 1, 'feb' => 2, 'februari' => 2, 'mar' => 3, 'maret' => 3, 'apr' => 4, 'april' => 4,
        'mei' => 5, 'may' => 5, 'jun' => 6, 'juni' => 6, 'jul' => 7, 'juli' => 7, 'agu' => 8, 'agt' => 8, 'ags' => 8, 'agustus' => 8, 'aug' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9, 'okt' => 10, 'oktober' => 10, 'oct' => 10, 'nov' => 11, 'november' => 11,
        'des' => 12, 'desember' => 12, 'dec' => 12,
    ];

    private const COLUMNS = [
        'date' => ['tanggal', 'date'],
        'time' => ['jam', 'waktu', 'time'],
        'platform' => ['platform'],
        'content' => ['konten', 'content'],
        'caption' => ['caption'],
        'status' => ['status'],
        'link' => ['link', 'drive', 'folder'],
    ];

    public function __construct(private GoogleDriveService $drive) {}

    /**
     * Parsed rows of the sheet (nothing saved).
     *
     * @return array{spreadsheet_id: string, rows: array<int, array>}
     */
    public function preview(string $url): array
    {
        $spreadsheetId = GoogleDriveService::spreadsheetIdFromUrl($url) ?? throw new RuntimeException('Link Google Sheet tidak dikenali.');
        $rows = [];

        foreach ($this->drive->sheetValues($spreadsheetId) as $tab => $values) {
            $header = null;
            $cols = [];
            foreach ($values as $r => $row) {
                if ($header === null) {
                    $cols = $this->columns($row);
                    if (isset($cols['date'], $cols['caption'])) {
                        $header = $r;
                    }

                    continue;
                }

                $cell = fn (string $key) => isset($cols[$key]) ? trim($row[$cols[$key]] ?? '') : '';
                $content = $cell('content');
                $caption = $cell('caption');
                $when = $this->parseDate($cell('date'), $cell('time'));
                if (! $when || ($content === '' && $caption === '')) {
                    continue;
                }

                $extra = collect($row)->except(array_values($cols))->map(fn ($v) => trim((string) $v))->filter()->implode("\n");
                $lines = preg_split('/\R/', $content) ?: [];
                $title = Str::limit(trim(array_shift($lines) ?? ''), 250, '…') ?: Str::limit(strtok($caption, "\n"), 120, '…');
                $notes = trim(implode("\n", $lines)."\n".$extra) ?: null;
                $link = $cell('link');
                $platform = strtolower($cell('platform'));

                $rows[] = [
                    'key' => sha1($spreadsheetId.'|'.$tab.'|'.$when->toIso8601String().'|'.$title),
                    'tab' => $tab,
                    'scheduled_at' => $when->utc()->toIso8601String(),
                    'platform' => $cell('platform'),
                    'format' => str_contains($platform, 'reel') ? 'reels' : (str_contains($platform, 'story') ? 'story' : 'feed'),
                    'targets' => $this->targets($platform),
                    'title' => $title,
                    'notes' => $notes,
                    'caption' => in_array(strtolower($caption), ['(story, tanpa caption)', '-', '—'], true) || str_starts_with(strtolower($caption), '(story') ? null : ($caption ?: null),
                    'status' => $this->status($cell('status')),
                    'status_label' => $cell('status'),
                    'drive_folder_url' => GoogleDriveService::folderIdFromUrl($link) && str_contains($link, 'drive.google.com') ? $link : null,
                ];
            }
        }

        $existing = SocialPost::whereIn('import_key', array_column($rows, 'key'))->pluck('import_key')->all();
        foreach ($rows as &$row) {
            $row['exists'] = in_array($row['key'], $existing, true);
        }

        return ['spreadsheet_id' => $spreadsheetId, 'rows' => $rows];
    }

    /**
     * @param  array<int, string>|null  $keys  only these rows (preview keys); null imports every new row
     * @return array{created: int, skipped: int, media_errors: array<int, string>}
     */
    public function import(string $url, ?int $userId, ?array $keys = null): array
    {
        $preview = $this->preview($url);
        $created = 0;
        $skipped = 0;
        $mediaErrors = [];

        foreach ($preview['rows'] as $row) {
            if ($keys !== null && ! in_array($row['key'], $keys, true)) {
                continue; // not picked in the preview
            }
            if ($row['exists']) {
                $skipped++;

                continue;
            }

            $files = [];
            $notes = $row['notes'];
            if ($row['drive_folder_url'] && $row['status'] !== 'cancelled') {
                try {
                    $files = $this->drive->listFolder(GoogleDriveService::folderIdFromUrl($row['drive_folder_url']));
                } catch (Throwable $e) {
                    $mediaErrors[] = $row['title'].': '.$e->getMessage();
                    $notes = trim(($notes ?? '')."\nMedia Drive tidak bisa dibuka saat import.");
                }
            }

            DB::transaction(function () use ($row, $files, $notes, $userId) {
                $post = SocialPost::create([
                    'format' => $row['format'],
                    'title' => $row['title'],
                    'notes' => $notes,
                    'caption' => $row['caption'],
                    'targets' => $row['targets'],
                    'drive_folder_url' => $row['drive_folder_url'],
                    'status' => $row['status'],
                    'scheduled_at' => $row['scheduled_at'],
                    'published_at' => $row['status'] === 'published' ? $row['scheduled_at'] : null,
                    'source' => 'sheet',
                    'import_key' => $row['key'],
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                $position = 0;
                $cover = null;
                foreach ($files as $f) {
                    $role = $row['format'] === 'reels' && $f['is_cover'] && ! $cover ? 'cover' : 'item';
                    $cover = $cover ?: ($role === 'cover');
                    $post->media()->create([
                        'position' => $position++, 'role' => $role, 'type' => $f['type'], 'name' => $f['name'], 'mime' => $f['mime'],
                        'size' => $f['size'], 'width' => $f['width'], 'height' => $f['height'], 'duration_ms' => $f['duration_ms'],
                        'drive_file_id' => $f['id'],
                    ]);
                }
            });
            $created++;
        }

        return ['created' => $created, 'skipped' => $skipped, 'media_errors' => $mediaErrors];
    }

    private function columns(array $row): array
    {
        $cols = [];
        foreach ($row as $i => $value) {
            $value = strtolower(trim((string) $value));
            foreach (self::COLUMNS as $key => $needles) {
                if (! isset($cols[$key]) && $value !== '' && collect($needles)->contains(fn ($n) => str_starts_with($value, $n))) {
                    $cols[$key] = $i;
                    break;
                }
            }
        }

        return $cols;
    }

    /** "Minggu, 1 Nov 2026" + "19.00" in Jakarta time. */
    private function parseDate(string $date, string $time): ?CarbonImmutable
    {
        $date = strtolower(trim(preg_replace('/^[^,]*,/', '', $date)));
        if (! preg_match('/(\d{1,2})[\s\/-]+([a-z]+|\d{1,2})[\s\/-]+(\d{4})/', $date, $m)) {
            return null;
        }
        $month = ctype_digit($m[2]) ? (int) $m[2] : (self::MONTHS[$m[2]] ?? self::MONTHS[substr($m[2], 0, 3)] ?? null);
        if (! $month) {
            return null;
        }
        [$hour, $minute] = preg_match('/(\d{1,2})[.:](\d{2})/', $time, $t) ? [(int) $t[1], (int) $t[2]] : [9, 0];

        return rescue(fn () => CarbonImmutable::create((int) $m[3], $month, (int) $m[1], $hour, $minute, 0, 'Asia/Jakarta'), null, false);
    }

    private function targets(string $platform): array
    {
        $targets = [];
        if (str_contains($platform, 'facebook') || preg_match('/\bfb\b/', $platform)) {
            $targets[] = 'facebook';
        }
        if (str_contains($platform, 'instagram') || preg_match('/\big\b/', $platform) || ! $targets) {
            $targets[] = 'instagram';
        }

        return $targets;
    }

    private function status(string $label): string
    {
        $label = strtolower($label);

        return match (true) {
            str_contains($label, 'belum') || str_contains($label, 'not ') => 'draft',
            str_contains($label, 'batal') || str_contains($label, 'cancel') => 'cancelled',
            str_contains($label, 'tayang') || str_contains($label, 'posted') || str_contains($label, 'published') => 'published',
            default => 'draft',
        };
    }
}
