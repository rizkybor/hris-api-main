<?php

namespace App\Console\Commands;

use App\Interfaces\LeadRepositoryInterface;
use Illuminate\Console\Command;

/**
 * One-off import of leads found earlier by the standalone jcd-leads-finder
 * tool (its output/known-leads.json). Safe to rerun: rows are matched on
 * place_id, so existing leads are updated, not duplicated.
 */
class ImportLeadsCommand extends Command
{
    protected $signature = 'leads:import {path : Path ke known-leads.json dari jcd-leads-finder}';

    protected $description = 'Import leads dari file known-leads.json (jcd-leads-finder)';

    public function handle(LeadRepositoryInterface $leads): int
    {
        $path = $this->argument('path');
        if (! is_file($path)) {
            $this->error("File tidak ditemukan: {$path}");

            return self::FAILURE;
        }

        $store = json_decode(file_get_contents($path), true);
        if (! is_array($store)) {
            $this->error('Isi file bukan JSON yang valid.');

            return self::FAILURE;
        }

        // Group by the search that found them, so category/location are kept.
        $groups = [];
        foreach ($store as $row) {
            if (empty($row['place_id']) || empty($row['name'])) {
                continue;
            }
            $key = ($row['category_query'] ?? '').'|'.($row['location_query'] ?? '');
            $groups[$key][] = [
                'place_id' => $row['place_id'],
                'name' => mb_substr($row['name'], 0, 255),
                'address' => $row['address'] ?: null,
                'phone' => $row['phone'] ?: null,
                'website' => $row['website'] ?: null,
                'rating' => is_numeric($row['rating'] ?? null) ? (float) $row['rating'] : null,
                'review_count' => (int) ($row['review_count'] ?? 0),
                'business_status' => $row['business_status'] ?: null,
                'maps_url' => $row['maps_url'] ?: null,
                'first_seen_at' => $row['first_seen'] ?? null,
            ];
        }

        $new = 0;
        $updated = 0;
        foreach ($groups as $key => $places) {
            [$category, $location] = explode('|', $key, 2);
            foreach (array_chunk($places, 200) as $chunk) {
                $result = $leads->upsertScraped($chunk, $category ?: null, $location ?: null);
                $new += $result['new'];
                $updated += $result['updated'];
            }
        }

        $this->info("Selesai: {$new} lead baru, {$updated} diperbarui.");

        return self::SUCCESS;
    }
}
