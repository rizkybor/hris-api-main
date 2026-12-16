<?php

namespace App\Services\Leads;

use App\Models\Lead;
use App\Support\WebsitePlatform;
use Carbon\CarbonInterface;

/**
 * The note a lead starts with when a search finds it: where it was found
 * and what Google Maps says about it, written so sales can see at a glance
 * why it is a prospect. Sales edit or replace it freely afterwards.
 */
class LeadAutoNote
{
    private const BUSINESS_STATUS = [
        'CLOSED_TEMPORARILY' => 'Tutup sementara',
        'CLOSED_PERMANENTLY' => 'Tutup permanen',
    ];

    /**
     * @param  array  $place  a normalised place (ApifyService::normalize or SerperService::search)
     * @param  string|null  $search  the search text that found it ("klinik gigi di Jakarta Selatan")
     * @param  string  $source  'Google Maps' (SME leads) or 'pencarian Google' (B2B/niche leads via Serper)
     */
    public static function forPlace(array $place, ?string $search, ?CarbonInterface $foundAt = null, string $source = 'Google Maps'): string
    {
        return self::compose([
            'source' => $source,
            'search' => $search,
            'found_at' => $foundAt ?? now(),
            'maps_category' => $place['category_name'] ?? null,
            'website' => $place['website'] ?? null,
            'phone' => $place['phone'] ?? null,
            'rating' => $place['rating'] ?? null,
            'review_count' => $place['review_count'] ?? 0,
            'business_status' => $place['business_status'] ?? null,
        ]);
    }

    /** Same note from what is stored on a lead (for leads found earlier). */
    public static function forLead(Lead $lead): string
    {
        $search = collect([$lead->category, $lead->location])->filter()->implode(' di ');

        return self::compose([
            'source' => str_starts_with((string) $lead->place_id, 'serper:') ? 'pencarian Google' : 'Google Maps',
            'search' => $search !== '' ? $search : null,
            'found_at' => $lead->first_seen_at ?? $lead->created_at,
            'maps_category' => null,
            'website' => $lead->website,
            'phone' => $lead->phone,
            'rating' => $lead->rating,
            'review_count' => $lead->review_count,
            'business_status' => $lead->business_status,
        ]);
    }

    private static function compose(array $d): string
    {
        $date = $d['found_at'] ? $d['found_at']->copy()->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y') : null;
        $lines = [];

        $lines[] = 'Ditemukan dari '.($d['source'] ?? 'Google Maps')
            .($d['search'] ? ' (pencarian "'.$d['search'].'")' : '')
            .($date ? ' pada '.$date : '').'.';

        if ($d['maps_category']) {
            $lines[] = 'Kategori di Maps: '.$d['maps_category'].'.';
        }

        $lines[] = self::websiteLine($d['website']);
        $lines[] = self::contactLine($d['phone']);

        if ($d['rating']) {
            $lines[] = 'Rating '.number_format((float) $d['rating'], 1, ',', '.').' dari '.(int) $d['review_count'].' ulasan.';
        } else {
            $lines[] = 'Belum ada rating di Google Maps.';
        }

        if (isset(self::BUSINESS_STATUS[$d['business_status'] ?? ''])) {
            $lines[] = 'Status usaha: '.self::BUSINESS_STATUS[$d['business_status']].'.';
        }

        return implode("\n", $lines);
    }

    private static function websiteLine(?string $website): string
    {
        if (! filled($website)) {
            return 'Belum punya website. Peluang untuk penawaran website.';
        }
        $platform = WebsitePlatform::detect($website);
        if ($platform && ! WebsitePlatform::countsAsWebsite($website)) {
            return 'Belum punya website sendiri, hanya halaman '.$platform['label'].'. Peluang untuk penawaran website.';
        }
        $host = parse_url(str_contains($website, '://') ? $website : 'https://'.$website, PHP_URL_HOST) ?: $website;

        return 'Sudah punya website ('.preg_replace('/^www\./', '', $host).'). Bisa ditawarkan pengembangan website atau sistem.';
    }

    private static function contactLine(?string $phone): string
    {
        if (! filled($phone)) {
            return 'Tidak ada nomor telepon di Google Maps.';
        }

        return (new Lead(['phone' => $phone]))->whatsapp_number
            ? 'Nomor HP bisa dihubungi lewat WhatsApp.'
            : 'Nomor telepon kantor (bukan WhatsApp), hubungi lewat telepon atau email.';
    }
}
