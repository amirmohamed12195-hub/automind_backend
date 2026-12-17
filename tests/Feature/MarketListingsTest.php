<?php

namespace Tests\Feature;

use App\Services\Ai\MarketListings;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketListingsTest extends TestCase
{
    public function test_only_live_individual_ads_matching_the_advertised_price_are_kept(): void
    {
        $base = 'https://eg.instadriv.com/en/used-cars/kia/cerato/';
        $urls = [$base.'1', $base.'2', $base.'3', $base.'4', $base.'5', $base.'6', 'https://other.example.test/used/1'];
        $ads = array_map(fn ($url) => ['url' => $url, 'year' => 2021, 'title' => 'Kia', 'price' => 920000], $urls);
        Http::preventStrayRequests();
        Http::fake([
            $urls[0] => Http::response('<title>Kia 2021</title>920,000 EGP'),
            $urls[1] => Http::response('<title>Kia 2021</title>920,000 EGP', 410),
            $urls[2] => Http::response('<title>Kia 2021 - Sold</title>920,000 EGP'),
            $urls[3] => Http::response('<title>تم البيع 2021</title>920,000 EGP'),
            $urls[4] => Http::response('<title>Kia 2021</title>1,920,000 EGP'),
            $urls[5] => Http::response('', 302, ['Location' => 'https://other.example.test']),
        ]);
        $service = new MarketListings;
        $this->assertSame([$ads[0]], $service->active([...$ads, $ads[0]], $urls, 2021));
        Http::assertSentCount(6);
        $this->assertSame([], $service->active($ads, [], 2021));
    }

    public function test_catalogue_fallback_checks_stock_currency_and_exact_car_on_the_detail_page(): void
    {
        $root = 'https://eg.instadriv.com/en/used-cars';
        $ad = "$root/kia/cerato/";
        $links = '';
        $responses = [];
        foreach (range(1, 5) as $id) {
            $links .= '<a href="'.$ad.$id.'">Offer</a>';
            $data = [
                'name' => 'Kia Cerato', 'brand' => ['name' => 'Kia'],
                'model' => $id === 2 ? 'Rio' : 'Cerato', 'vehicleModelDate' => $id === 3 ? 2020 : 2021,
                'offers' => [
                    'url' => $ad.$id, 'price' => 910000, 'priceCurrency' => $id === 4 ? 'USD' : 'EGP',
                    'availability' => 'https://schema.org/'.($id === 5 ? 'SoldOut' : 'InStock'),
                ],
            ];
            $responses[$ad.$id] = Http::response('<script type="application/ld+json">'.json_encode($data).'</script>');
        }
        Http::preventStrayRequests();
        Http::fake($responses + ["$root/prices/kia/cerato/2021" => Http::response($links)]);
        $service = new MarketListings;
        $this->assertSame([], $service->directOffers('Kia', 'Cerato', 2021, 'specific trim'));
        $result = $service->directOffers('Kia', 'Cerato', 2021, null);
        $this->assertCount(1, $result);
        $this->assertSame($ad.'1', $result[0]['url']);
        $this->assertSame(910000, $result[0]['price']);
    }
}
