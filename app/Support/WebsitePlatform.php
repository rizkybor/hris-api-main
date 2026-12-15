<?php

namespace App\Support;

/**
 * Recognises "websites" that are really a page on someone else's platform
 * (a Tokopedia shop, an Instagram profile, a Linktree...). Google Maps lists
 * them in the website field, but for selling a website they are not one.
 */
class WebsitePlatform
{
    /**
     * Platform types that count as "no website yet" for a lead: a marketplace
     * shop, a social profile or a link-in-bio page is not a site of their own.
     * Remove a type here to count it as a website again.
     */
    public const NO_WEBSITE_TYPES = ['marketplace', 'social', 'link'];

    /** Host prefix (without www./m.) => [label, type]. */
    private const PLATFORMS = [
        'tokopedia.' => ['Tokopedia', 'marketplace'],
        'tk.tokopedia.' => ['Tokopedia', 'marketplace'],
        'tokopedia.link' => ['Tokopedia', 'marketplace'],
        'shopee.' => ['Shopee', 'marketplace'],
        'shp.ee' => ['Shopee', 'marketplace'],
        'id.shp.ee' => ['Shopee', 'marketplace'],
        'bukalapak.' => ['Bukalapak', 'marketplace'],
        'lazada.' => ['Lazada', 'marketplace'],
        'blibli.' => ['Blibli', 'marketplace'],
        'olx.' => ['OLX', 'marketplace'],
        'instagram.' => ['Instagram', 'social'],
        'l.instagram.' => ['Instagram', 'social'],
        'facebook.' => ['Facebook', 'social'],
        'fb.' => ['Facebook', 'social'],
        'tiktok.' => ['TikTok', 'social'],
        'twitter.' => ['X / Twitter', 'social'],
        'x.com' => ['X / Twitter', 'social'],
        'youtube.' => ['YouTube', 'social'],
        'linkedin.' => ['LinkedIn', 'social'],
        'linktr.ee' => ['Linktree', 'link'],
        'taplink.cc' => ['Taplink', 'link'],
        'lynk.id' => ['Lynk.id', 'link'],
        's.id' => ['s.id', 'link'],
        'heylink.me' => ['Heylink', 'link'],
        'bio.link' => ['Bio.link', 'link'],
        'beacons.ai' => ['Beacons', 'link'],
        'msha.ke' => ['Milkshake', 'link'],
        'wa.me' => ['WhatsApp', 'link'],
        'api.whatsapp.' => ['WhatsApp', 'link'],
        'whatsapp.' => ['WhatsApp', 'link'],
        'bit.ly' => ['Bitly', 'link'],
        'goo.gl' => ['Google', 'link'],
        'g.page' => ['Google', 'link'],
        'google.' => ['Google', 'link'],
        'business.site' => ['Google Business', 'link'],
        'wa.link' => ['WhatsApp', 'link'],
        // Free page builders: a page without an own domain.
        'sites.google.' => ['Google Sites', 'link'],
        'business.google.' => ['Google Business', 'link'],
        'desty.page' => ['Desty', 'link'],
        'contact.page' => ['Contact.page', 'link'],
        'localo.site' => ['Localo', 'link'],
        'blogspot.' => ['Blogspot', 'link'],
        'taplink.id' => ['Taplink', 'link'],
        'linkr.bio' => ['Linkr', 'link'],
        'carrd.co' => ['Carrd', 'link'],
        'gofood.' => ['GoFood', 'marketplace'],
        'grab.' => ['Grab', 'marketplace'],
    ];

    /** @return array{label: string, type: string}|null */
    public static function detect(?string $url): ?array
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://'.$url;
        }
        $host = preg_replace('/^(www|m)\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        if ($host === '') {
            return null;
        }

        // Longest prefix first, so "tk.tokopedia." wins over "tokopedia.".
        $match = null;
        foreach (self::PLATFORMS as $prefix => [$label, $type]) {
            $isMatch = str_ends_with($prefix, '.') ? str_starts_with($host, $prefix) : ($host === $prefix || str_ends_with($host, '.'.$prefix));
            if ($isMatch && (! $match || strlen($prefix) > strlen($match[0]))) {
                $match = [$prefix, $label, $type];
            }
        }

        return $match ? ['label' => $match[1], 'type' => $match[2]] : null;
    }

    /** Does this URL count as the business having its own website? */
    public static function countsAsWebsite(?string $url): bool
    {
        if (trim((string) $url) === '') {
            return false;
        }
        $platform = self::detect($url);

        return ! $platform || ! in_array($platform['type'], self::NO_WEBSITE_TYPES, true);
    }
}
