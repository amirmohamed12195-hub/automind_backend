<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class MarketListings
{
    /** Only fetch individual ads on supported sites, never arbitrary model URLs. */
    public function active(array $candidates, array $sources, int $year): array
    {
        $ads = [];
        foreach ($candidates as $item) {
            $url = $item['url'] ?? null;
            if (! is_string($url) || ! in_array($url, $sources, true)
                || ($item['year'] ?? null) !== $year || ! is_int($item['price'] ?? null)
                || $item['price'] <= 0 || ! is_string($item['title'] ?? null)
                || ! preg_match('~^https://(?:eg\.instadriv\.com/(?:index\.php/)?(?:ar|en)/used-cars/[a-zA-Z0-9-]+/[a-zA-Z0-9-]+/[0-9]+|eg\.hatla2ee\.com/(?:ar|en)/car/[a-zA-Z0-9-]+/[a-zA-Z0-9-]+/[0-9]+|www\.contactcars\.com/(?:ar|en)/used-cars/[a-zA-Z0-9-]+/[a-zA-Z0-9-]+/[a-zA-Z0-9-]+)/?$~D', $url)) {
                continue;
            }
            $ads[$url] = $item;
            if (count($ads) === 8) {
                break;
            }
        }
        if (! $ads) {
            return [];
        }
        $responses = $this->pages(array_keys($ads));
        $verified = [];
        foreach ($ads as $url => $item) {
            $page = $responses[$url] ?? null;
            if (! $page instanceof Response || ! $page->ok()) {
                continue;
            }
            $html = $page->body();
            if (! preg_match('~<title[^>]*>(.*?)</title>~is', $html, $match)) {
                continue;
            }
            $title = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
            if (preg_match('/\bsold\b|expired|unavailable|تم البيع|مباع|منتهي/ui', $title)
                || preg_match('/this listing has ended|هذا الإعلان لم يعد متاح|تم بيع هذه السيارة/ui', $html)
                || ! str_contains($title, (string) $year)) {
                continue;
            }
            $text = html_entity_decode(preg_replace('~<[^>]*>~', ' ', preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', ' ', $html)));
            $digits = preg_replace('/(?<=\d)[,٬](?=\d)/u', '', $text);
            if (! preg_match('/(?<!\d)'.$item['price'].'(?!\d)/', $digits)) {
                continue;
            }
            $verified[] = $item;
        }

        return $verified;
    }

    private function pages(array $urls): array
    {
        return Http::pool(function (Pool $pool) use ($urls) {
            foreach ($urls as $url) {
                $pool->as($url)->withoutRedirecting()->connectTimeout(3)->timeout(6)
                    ->withOptions(['stream' => false, 'curl' => [CURLOPT_MAXFILESIZE => 3000000]])
                    ->get($url);
            }
        });
    }

    /** A search index can lag behind the actual offers. Only use the
     * catalogue's own in-stock structured data, never a price guide. */
    public function directOffers(string $brand, string $model, int $year, ?string $trim): array
    {
        $make = Str::slug($brand);
        $name = Str::slug($model);
        if ($make === '' || $name === '' || $trim || $year < 1900) {
            return [];
        }
        $base = 'https://eg.instadriv.com/en/used-cars';
        $path = "$make/$name";
        try {
            $catalogue = Http::withoutRedirecting()->connectTimeout(2)->timeout(4)
                ->withOptions(['curl' => [CURLOPT_MAXFILESIZE => 3000000]])
                ->get("$base/prices/$path/$year");
        } catch (ConnectionException) {
            return [];
        }
        if (! $catalogue->ok()) {
            return [];
        }
        $prefix = preg_quote("$base/$path/", '~');
        preg_match_all('~href="('.$prefix.'[0-9]+)"~', $catalogue->body(), $links);
        $urls = array_slice(array_unique($links[1]), 0, 6);
        if (! $urls) {
            return [];
        }
        $ads = [];
        foreach ($this->pages($urls) as $url => $response) {
            if (! $response instanceof Response || ! $response->ok()) {
                continue;
            }
            preg_match_all('~<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>~is', $response->body(), $blocks);
            foreach ($blocks[1] as $block) {
                $item = json_decode($block, true);
                $offer = $item['offers'] ?? [];
                if (($offer['availability'] ?? '') !== 'https://schema.org/InStock'
                    || ($offer['url'] ?? '') !== $url || ($offer['priceCurrency'] ?? '') !== 'EGP'
                    || ! is_int($offer['price'] ?? null) || $offer['price'] <= 0
                    || ! is_string($item['name'] ?? null)
                    || Str::slug((string) ($item['brand']['name'] ?? '')) !== $make
                    || Str::slug((string) ($item['model'] ?? '')) !== $name
                    || (string) ($item['vehicleModelDate'] ?? '') !== (string) $year) {
                    continue;
                }
                $mileage = $item['mileageFromOdometer'] ?? [];
                $ads[] = [
                    'title' => $item['name'], 'year' => $year, 'url' => $url,
                    'price' => $offer['price'],
                    'km' => ($mileage['unitCode'] ?? '') === 'KMT' && is_int($mileage['value'] ?? null) ? $mileage['value'] : null,
                ];
                break;
            }
        }

        return $ads;
    }
}
