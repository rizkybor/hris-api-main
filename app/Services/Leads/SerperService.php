<?php

namespace App\Services\Leads;

use App\Models\LeadFinderSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for Serper.dev (a Google Search wrapper) — used for the B2B/
 * niche leads path (distributor, supplier, dst. that don't show up neatly
 * under a Google Maps business category), unlike ApifyService which scrapes
 * Google Maps directly.
 *
 * Free quota is a ONE-TIME lifetime grant for new accounts (2,500 queries as
 * of December 2026 — sourced from third-party pricing pages, not from
 * serper.dev itself; re-check serper.dev/pricing before relying on this for
 * large volumes), not a monthly reset like Apify/Google Places.
 */
class SerperService
{
    private const ENDPOINT = 'https://google.serper.dev/search';

    /** Keep a little quota unspent so a run never lands exactly on zero. */
    private const SAFETY_BUFFER = 20;

    public function isConfigured(): bool
    {
        return filled($this->apiKey());
    }

    public function apiKey(): ?string
    {
        return LeadFinderSetting::serperApiKey();
    }

    public function freeLifetimeCap(): int
    {
        return (int) config('services.serper.free_lifetime_cap', 2500);
    }

    /** @return array{allowed: bool, remaining: int, used: int} */
    public function canSpend(): array
    {
        $used = LeadFinderSetting::serperUsageCount();
        $remaining = $this->freeLifetimeCap() - self::SAFETY_BUFFER - $used;
        $allowPaid = (bool) config('services.serper.allow_paid_usage', false);

        return ['allowed' => $allowPaid || $remaining > 0, 'remaining' => max($remaining, 0), 'used' => $used];
    }

    public function recordSpend(): int
    {
        $setting = LeadFinderSetting::current();
        if (! $setting->exists) {
            $setting->save();
        }
        $setting->increment('serper_usage_count');

        return $setting->serper_usage_count;
    }

    /** @return array{used: int, cap: int, remaining: int} */
    public function usageSummary(): array
    {
        $used = LeadFinderSetting::serperUsageCount();
        $cap = $this->freeLifetimeCap();

        return ['used' => $used, 'cap' => $cap, 'remaining' => max($cap - $used, 0)];
    }

    /**
     * One Google Search query, normalised onto the leads table columns.
     * Deduped per domain (several pages from the same site often show up for
     * one query).
     */
    public function search(string $query): array
    {
        $apiKey = $this->apiKey();
        if (! filled($apiKey)) {
            throw new RuntimeException('Serper API key belum diisi. Isi di Pencarian & Pengaturan.');
        }

        $response = Http::withHeaders(['X-API-KEY' => $apiKey])
            ->timeout(30)
            ->post(self::ENDPOINT, ['q' => $query, 'gl' => 'id', 'hl' => 'id', 'num' => 10])
            ->throw();

        $seenDomains = [];
        $results = [];
        foreach ($response->json('organic', []) as $item) {
            $place = self::normalize($item, $query);
            if (! $place) {
                continue;
            }
            $domain = parse_url($place['website'], PHP_URL_HOST) ?: $place['website'];
            $domain = preg_replace('/^www\./', '', (string) $domain);
            if (isset($seenDomains[$domain])) {
                continue;
            }
            $seenDomains[$domain] = true;
            $results[] = $place;
        }

        return $results;
    }

    /**
     * Map one Serper organic result onto the leads table columns. Unlike
     * Google Maps, a web search result has no structured address/phone/
     * rating — only a page title and URL. `LeadEmailFinder` fills in email
     * (and website health) later by visiting the site itself, same as for
     * Maps-sourced leads.
     */
    private static function normalize(array $item, string $query): ?array
    {
        $link = $item['link'] ?? null;
        $title = $item['title'] ?? null;
        if (! filled($link) || ! filled($title)) {
            return null;
        }
        $host = parse_url($link, PHP_URL_HOST);
        if (! $host) {
            return null;
        }
        $domain = preg_replace('/^www\./', '', $host);

        return [
            'place_id' => 'serper:'.$domain,
            'name' => mb_substr($title, 0, 255),
            'address' => null,
            'phone' => null,
            'website' => mb_substr($link, 0, 500),
            'rating' => null,
            'review_count' => 0,
            'business_status' => null, // unknown — never treat as closed
            'maps_url' => null,
            'search_string' => $query,
            'category_name' => null,
        ];
    }
}
