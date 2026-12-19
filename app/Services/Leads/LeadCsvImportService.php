<?php

namespace App\Services\Leads;

use App\Exports\Leads\LeadColumns;
use App\Interfaces\LeadRepositoryInterface;
use App\Models\Lead;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Imports the CSV made by the standalone jcd-leads-finder tool
 * (output/leads-*.csv) or the Google Sheet export of it.
 *
 * Rows are matched on Google's place_id (its own "Place ID" column, or the
 * query_place_id inside the Google Maps link), so uploading the same or a
 * newer file again updates leads instead of duplicating them.
 */
class LeadCsvImportService
{
    /** Header label (lowercased) => field. Indonesian + English labels. */
    private const HEADERS = [
        'nama bisnis' => 'name', 'business name' => 'name', 'name' => 'name',
        'kategori' => 'category', 'category' => 'category',
        'area' => 'location', 'lokasi' => 'location', 'location' => 'location',
        'alamat' => 'address', 'address' => 'address',
        'telepon' => 'phone', 'phone' => 'phone',
        'url website' => 'website', 'website' => 'website',
        'rating' => 'rating',
        'jumlah ulasan' => 'review_count', 'ulasan' => 'review_count', 'reviews' => 'review_count',
        'status bisnis' => 'business_status', 'business status' => 'business_status',
        'link google maps' => 'maps_url', 'google maps' => 'maps_url', 'maps url' => 'maps_url',
        'place id' => 'place_id', 'place_id' => 'place_id',
        'status follow-up' => 'status', 'follow-up status' => 'status',
        'catatan' => 'notes', 'notes' => 'notes',
        'email' => 'email', 'e-mail' => 'email',
        'rekomendasi layanan jcd' => 'jcd_services',
        'alasan / bahan pitch' => 'pitch',
        'pertama ditemukan' => 'first_seen_at',
        'sumber' => 'source', 'source' => 'source', 'sumber lead' => 'source',
    ];

    /** Follow-up labels as written in the Google Sheet dropdown. */
    private const STATUS_LABELS = [
        'belum dihubungi' => 'new', 'sudah dihubungi' => 'contacted', 'tertarik' => 'interested',
        'berkualitas' => 'qualified', 'penawaran/demo' => 'proposal', 'penawaran' => 'proposal', 'demo' => 'proposal',
        'tidak tertarik' => 'not_interested', 'deal' => 'deal',
    ];

    public const MAX_ROWS = 20000;

    public function __construct(private LeadRepositoryInterface $leads) {}

    /** Throws RuntimeException when the file is not a leads CSV we understand. */
    public function assertReadable(string $path): void
    {
        $handle = fopen($path, 'r');
        if (! $handle) {
            throw new RuntimeException('File CSV tidak bisa dibaca.');
        }
        $firstLine = (string) fgets($handle);
        fclose($handle);
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        $keys = array_map(fn ($l) => self::HEADERS[mb_strtolower(trim($l))] ?? null, str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', trim($firstLine)), $delimiter));
        if (! in_array('name', $keys, true)) {
            throw new RuntimeException('Format file tidak dikenali. Kolom wajib: "Nama Bisnis". Pakai Download Template bila perlu.');
        }
    }

    /**
     * @return array{rows: int, new: int, updated: int, skipped: int}
     */
    public function import(string $path): array
    {
        $handle = fopen($path, 'r');
        if (! $handle) {
            throw new RuntimeException('File CSV tidak bisa dibaca.');
        }

        try {
            $firstLine = (string) fgets($handle);
            // Excel with Indonesian locale saves with ";" instead of ",".
            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
            $header = str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', trim($firstLine)), $delimiter);
            $map = [];
            foreach ($header as $i => $label) {
                $key = self::HEADERS[mb_strtolower(trim($label))] ?? null;
                if ($key && ! in_array($key, $map, true)) {
                    $map[$i] = $key;
                }
            }
            if (! in_array('name', $map, true)) {
                throw new RuntimeException('Format file tidak dikenali. Kolom wajib: "Nama Bisnis". Pakai Download Template bila perlu.');
            }

            $groups = [];
            $rows = 0;
            $skipped = 0;
            while (($cells = fgetcsv($handle, null, $delimiter)) !== false) {
                if ($cells === [null] || count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                    continue;
                }
                if (++$rows > self::MAX_ROWS) {
                    throw new RuntimeException('CSV terlalu besar (maks '.self::MAX_ROWS.' baris).');
                }

                $r = [];
                foreach ($map as $i => $key) {
                    $r[$key] = trim((string) ($cells[$i] ?? ''));
                }

                $r['phone'] = $this->phone($r['phone'] ?? '');
                $placeId = ($r['place_id'] ?? '') ?: ($this->placeIdFromUrl($r['maps_url'] ?? '') ?: $this->manualPlaceId($r));
                if (! $placeId || ($r['name'] ?? '') === '') {
                    $skipped++;

                    continue;
                }

                $groupKey = ($r['category'] ?? '').'|'.($r['location'] ?? '');
                $groups[$groupKey][] = [
                    'place_id' => $placeId,
                    'name' => mb_substr($r['name'], 0, 255),
                    'address' => ($r['address'] ?? '') ?: null,
                    'phone' => $r['phone'] !== '' ? mb_substr($r['phone'], 0, 50) : null,
                    'website' => ($r['website'] ?? '') ?: null,
                    'rating' => $this->number($r['rating'] ?? ''),
                    'review_count' => (int) $this->number($r['review_count'] ?? ''),
                    'business_status' => ($r['business_status'] ?? '') ?: null,
                    'maps_url' => ($r['maps_url'] ?? '') ?: null,
                    'first_seen_at' => ($r['first_seen_at'] ?? '') ?: null,
                ];

                $status = self::STATUS_LABELS[mb_strtolower($r['status'] ?? '')] ?? null;
                // The leads-finder suggests which JCD service to pitch and why:
                // keep it as the starting note for sales (new leads only).
                $notes = ($r['notes'] ?? '') ?: implode("\n", array_filter([
                    ($r['jcd_services'] ?? '') !== '' ? 'Rekomendasi JCD: '.$r['jcd_services'] : null,
                    ($r['pitch'] ?? '') !== '' ? 'Bahan pitch: '.$r['pitch'] : null,
                ]));
                $email = strtolower($r['email'] ?? '');
                $source = $this->source($r['source'] ?? '');
                $last = array_key_last($groups[$groupKey]);
                $groups[$groupKey][$last] += array_filter([
                    'status' => $status,
                    'notes' => $notes ?: null,
                    'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
                    'source' => $source,
                ]);
            }
        } finally {
            fclose($handle);
        }

        $new = 0;
        $updated = 0;
        foreach ($groups as $key => $places) {
            [$category, $location] = explode('|', $key, 2);
            foreach (array_chunk($places, 200) as $chunk) {
                $result = $this->leads->upsertScraped($chunk, $category ?: null, $location ?: null);
                $new += $result['new'];
                $updated += $result['updated'];
            }
        }

        return ['rows' => $rows, 'new' => $new, 'updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Leads typed in the template have no Google place id: they get a
     * stable one from name + phone + address, so uploading the same row
     * again updates it instead of adding it twice.
     */
    private function manualPlaceId(array $r): ?string
    {
        $name = mb_strtolower(trim($r['name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $key = implode('|', [$name, preg_replace('/\D/', '', $r['phone'] ?? ''), mb_strtolower(trim($r['address'] ?? ''))]);

        return 'manual-'.substr(sha1($key), 0, 32);
    }

    /** "Referensi" => referral; any other text is kept as it is (max 50). */
    private function source(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $labels = array_change_key_case(array_flip(LeadColumns::SOURCE_LABELS));
        $key = mb_strtolower($value);

        return $labels[$key] ?? (in_array($key, Lead::SOURCES, true) ? $key : mb_substr($value, 0, 50));
    }

    /** "'0812..." (Sheets) or 812... (Excel dropped the 0) → "0812...". */
    private function phone(string $value): string
    {
        $value = trim(ltrim(trim($value), "'"));
        if (preg_match('/^8\d{7,12}$/', $value)) {
            return '0'.$value;
        }

        return $value;
    }

    /**
     * An uploaded .xlsx (the template or an export) as a CSV on disk: first
     * sheet, values only. CSV files are returned as they are.
     */
    public function toCsv(string $path, string $extension): string
    {
        if (! in_array(strtolower($extension), ['xlsx', 'xls'], true)) {
            return $path;
        }

        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($path)->getSheet(0);
        } catch (\Throwable) {
            throw new RuntimeException('File Excel tidak bisa dibaca. Simpan ulang sebagai .xlsx lalu coba lagi.');
        }

        $csv = tempnam(sys_get_temp_dir(), 'leads').'.csv';
        $out = fopen($csv, 'w');
        foreach ($sheet->toArray(null, true, false, false) as $row) {
            fputcsv($out, array_map(fn ($cell) => is_float($cell) && floor($cell) === $cell ? (string) (int) $cell : (string) ($cell ?? ''), $row));
        }
        fclose($out);

        return $csv;
    }

    private function placeIdFromUrl(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query['query_place_id'] ?? null;
    }

    /** "4,5" (Excel id-ID) or "4.5" → 4.5; "1.234" thousands → 1234 when it has no decimals. */
    private function number(string $value): ?float
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $value)) {
            $value = str_replace('.', '', $value);
        }
        $value = str_replace(',', '.', $value);

        return is_numeric($value) ? (float) $value : null;
    }
}
