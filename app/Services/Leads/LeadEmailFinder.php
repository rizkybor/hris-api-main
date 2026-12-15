<?php

namespace App\Services\Leads;

use App\Support\WebsitePlatform;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * Finds a contact email on a lead's own website: the home page first, then
 * up to two contact-looking pages linked from it. Free (no third-party
 * service); Google Maps itself has no email field.
 *
 * Only public http(s) hosts are fetched (no private/reserved IPs, also after
 * redirects), with short timeouts and a size cap, because the URLs come from
 * scraped data.
 */
class LeadEmailFinder
{
    private const TIMEOUT = 8;

    private const MAX_BYTES = 1_500_000;

    private const CONTACT_HINTS = ['contact', 'kontak', 'hubungi', 'about', 'tentang'];

    /** Addresses that show up in page source but are never the business. */
    private const JUNK = ['example.', 'sentry', 'wixpress', 'domain.com', 'email.com', 'yourname', 'nama@', 'user@', 'test@', '@2x', 'godaddy', 'cloudflare'];

    public function find(?string $website): ?string
    {
        $url = $this->normalizeUrl($website);
        if (! $url) {
            return null;
        }

        $html = $this->fetch($url);
        if ($html === null) {
            return null;
        }
        if ($email = $this->pickEmail($html, $url)) {
            return $email;
        }

        foreach (array_slice($this->contactLinks($html, $url), 0, 2) as $link) {
            $page = $this->fetch($link);
            if ($page !== null && ($email = $this->pickEmail($page, $url))) {
                return $email;
            }
        }

        return null;
    }

    public function extractEmails(string $html): array
    {
        // De-obfuscate "info [at] site [dot] com" / "info(at)site.com".
        $html = html_entity_decode($html);
        $html = preg_replace(['/\s*[\[(]\s*at\s*[\])]\s*/i', '/\s*[\[(]\s*dot\s*[\])]\s*/i'], ['@', '.'], $html);
        preg_match_all('/mailto:([^"\'?\s>]+)/i', $html, $mailto);
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,24}/i', strip_tags($html), $plain);

        return collect(array_merge($mailto[1], $plain[0]))
            ->map(fn ($e) => strtolower(trim(urldecode($e), ' .;,')))
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))
            ->reject(fn ($e) => preg_match('/\.(png|jpe?g|gif|svg|webp|css|js)$/', $e))
            ->reject(fn ($e) => collect(self::JUNK)->contains(fn ($j) => str_contains($e, $j)))
            ->unique()->values()->all();
    }

    /** Prefer an address on the site's own domain, then mailto order. */
    private function pickEmail(string $html, string $siteUrl): ?string
    {
        $emails = $this->extractEmails($html);
        if (! $emails) {
            return null;
        }
        $host = preg_replace('/^www\./', '', (string) parse_url($siteUrl, PHP_URL_HOST));
        foreach ($emails as $email) {
            if ($host && str_ends_with(substr(strrchr($email, '@'), 1), $host)) {
                return $email;
            }
        }

        return $emails[0];
    }

    private function contactLinks(string $html, string $base): array
    {
        preg_match_all('/<a\s[^>]*href=["\']([^"\'#]+)["\'][^>]*>(.*?)<\/a>/is', $html, $m, PREG_SET_ORDER);
        $baseHost = parse_url($base, PHP_URL_HOST);
        $links = [];
        foreach ($m as [, $href, $text]) {
            $haystack = strtolower($href.' '.strip_tags($text));
            if (! collect(self::CONTACT_HINTS)->contains(fn ($h) => str_contains($haystack, $h))) {
                continue;
            }
            $abs = $this->absolute($href, $base);
            if ($abs && parse_url($abs, PHP_URL_HOST) === $baseHost) {
                $links[] = $abs;
            }
        }

        return array_values(array_unique($links));
    }

    private function absolute(string $href, string $base): ?string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        if (str_starts_with($href, '//')) {
            return parse_url($base, PHP_URL_SCHEME).':'.$href;
        }
        if (preg_match('#^(mailto|tel|javascript|whatsapp):#i', $href)) {
            return null;
        }
        $root = parse_url($base, PHP_URL_SCHEME).'://'.parse_url($base, PHP_URL_HOST);

        return $root.'/'.ltrim($href, '/');
    }

    private function normalizeUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }
        // Marketplace / social / link-in-bio pages: any email there belongs
        // to the platform, not the business.
        if (WebsitePlatform::detect($url)) {
            return null;
        }

        return $this->isPublicUrl($url) ? $url : null;
    }

    public function isPublicUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);
        if (! in_array($scheme, ['http', 'https'], true) || ! $host) {
            return false;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (! $ips) {
            return false;
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    private function fetch(string $url): ?string
    {
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; LeadsFinder/1.0)', 'Accept' => 'text/html'])
                ->withOptions([
                    'allow_redirects' => [
                        'max' => 3,
                        'on_redirect' => function (RequestInterface $request, $response, UriInterface $uri) {
                            if (! $this->isPublicUrl((string) $uri)) {
                                throw new \RuntimeException('Redirect to a non-public host blocked');
                            }
                        },
                    ],
                ])
                ->get($url);
        } catch (\Throwable) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }

        return substr($response->body(), 0, self::MAX_BYTES);
    }
}
