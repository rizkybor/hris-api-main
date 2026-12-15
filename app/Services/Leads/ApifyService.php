<?php

namespace App\Services\Leads;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for the Apify "Google Maps Scraper" actor
 * (apify.com/compass/crawler-google-places). The data is Google Maps, the
 * scraping runs on Apify, and the account's free monthly credit pays for it.
 */
class ApifyService
{
    private const BASE = 'https://api.apify.com/v2';

    /** Keep a little credit unspent so a run never lands exactly on zero. */
    public const CREDIT_BUFFER_USD = 0.10;

    public function isConfigured(): bool
    {
        return filled(config('services.apify.token'));
    }

    private function client()
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('APIFY_TOKEN belum diisi di .env backend.');
        }

        return Http::baseUrl(self::BASE)->withToken(config('services.apify.token'))->acceptJson()->timeout(90);
    }

    /**
     * Monthly credit of the Apify account, in USD, or null when unreadable.
     *
     * @return array{max: float, used: float, remaining: float}|null
     */
    public function credit(): ?array
    {
        try {
            $data = $this->client()->get('/users/me/limits')->throw()->json('data');
        } catch (\Throwable) {
            return null;
        }
        $max = data_get($data, 'limits.maxMonthlyUsageUsd');
        $used = data_get($data, 'current.monthlyUsageUsd');
        if (! is_numeric($max) || ! is_numeric($used)) {
            return null;
        }

        return ['max' => (float) $max, 'used' => (float) $used, 'remaining' => max((float) $max - (float) $used, 0)];
    }

    /**
     * Start an actor run for several queries at once (one run per batch is
     * cheaper: every run has a start fee). Returns the run id.
     *
     * @param  float|null  $maxChargeUsd  hard cost cap; the actor stops itself when reached
     */
    public function startRun(array $queries, int $maxPlacesPerSearch, ?float $maxChargeUsd): array
    {
        $actor = config('services.apify.actor');
        $query = $maxChargeUsd !== null ? '?maxTotalChargeUsd='.number_format($maxChargeUsd, 2, '.', '') : '';

        return $this->client()->post("/acts/{$actor}/runs{$query}", [
            'searchStringsArray' => array_values($queries),
            'maxCrawledPlacesPerSearch' => $maxPlacesPerSearch,
            'language' => 'id',
            'countryCode' => 'id',
            // Paid add-ons off: base listing data is all we need.
            'maxReviews' => 0,
            'maxImages' => 0,
            'scrapeContacts' => false,
            'scrapePlaceDetailPage' => false,
            'skipClosedPlaces' => false,
        ])->throw()->json('data');
    }

    /** Wait (up to ~60s per call) for the run to move past RUNNING. */
    public function waitForRun(string $runId): array
    {
        return $this->client()->timeout(90)->get("/actor-runs/{$runId}", ['waitForFinish' => 60])->throw()->json('data');
    }

    public function datasetItems(string $datasetId): array
    {
        return $this->client()->timeout(120)->get("/datasets/{$datasetId}/items", ['clean' => 'true', 'format' => 'json'])->throw()->json() ?? [];
    }

    /** Map one Apify item onto the leads table columns. */
    public static function normalize(array $item): ?array
    {
        $placeId = $item['placeId'] ?? null;
        if (! $placeId || empty($item['title'])) {
            return null;
        }
        $status = ! empty($item['permanentlyClosed']) ? 'CLOSED_PERMANENTLY'
            : (! empty($item['temporarilyClosed']) ? 'CLOSED_TEMPORARILY' : 'OPERATIONAL');

        return [
            'place_id' => $placeId,
            'name' => mb_substr($item['title'], 0, 255),
            'address' => $item['address'] ?? null,
            'phone' => isset($item['phone']) ? mb_substr($item['phone'], 0, 50) : null,
            'website' => isset($item['website']) ? mb_substr($item['website'], 0, 500) : null,
            'rating' => is_numeric($item['totalScore'] ?? null) ? (float) $item['totalScore'] : null,
            'review_count' => (int) ($item['reviewsCount'] ?? 0),
            'business_status' => $status,
            'maps_url' => $item['url'] ?? null,
            'search_string' => $item['searchString'] ?? null,
        ];
    }
}
