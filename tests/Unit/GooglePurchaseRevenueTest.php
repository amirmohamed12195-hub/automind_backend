<?php

namespace Tests\Unit;

use App\Models\StoreProduct;
use App\Models\StorePurchase;
use App\Services\Billing\GooglePlayDeveloperProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GooglePurchaseRevenueTest extends TestCase
{
    private function verify(array $order, bool $test = false, int $httpStatus = 200): array
    {
        config(['billing.google.package_name' => 'com.automind.ai',
            'billing.google.api_url' => 'https://androidpublisher.googleapis.com/androidpublisher/v3']);
        Cache::put('billing:google-play-access-token', 'test-only-token', 60);
        Http::preventStrayRequests();
        Http::fake([
            '*/purchases/productsv2/tokens/*' => Http::response([
                'productLineItem' => [['productId' => 'report']], 'orderId' => 'order-1',
                'purchaseStateContext' => ['purchaseState' => 'PURCHASED'],
                'purchaseCompletionTime' => now()->toIso8601String(),
                ...($test ? ['testPurchaseContext' => []] : []),
            ]),
            '*/orders/*' => Http::response($order, $httpStatus),
        ]);
        $purchase = new StorePurchase(['purchase_token' => 'private-token',
            'environment' => 'production', 'product_id' => 'report']);
        $purchase->setRelation('storeProduct', new StoreProduct(['product_type' => 'consumable']));

        return (new GooglePlayDeveloperProvider)->reconcile($purchase)->rawReference;
    }

    private function order(): array
    {
        return ['orderId' => 'order-1', 'purchaseToken' => 'private-token', 'state' => 'PROCESSED',
            'lineItems' => [['productId' => 'report']],
            'total' => ['currencyCode' => 'EGP', 'units' => '29', 'nanos' => 990000000],
            'orderHistory' => ['processedEvent' => ['eventTime' => now()->toIso8601String()]],
            'buyerAddress' => ['buyerPostcode' => 'private-address']];
    }

    public function test_verified_order_total_is_used_and_sensitive_fields_are_discarded(): void
    {
        $revenue = $this->verify($this->order())['paidRevenue'];
        $this->assertSame('29.990000000', $revenue['value']);
        $this->assertSame('EGP', $revenue['currency']);
        $this->assertCount(3, $revenue);
        $this->assertStringNotContainsString('private-', json_encode($revenue));
    }

    public function test_test_transactions_do_not_even_request_order_revenue(): void
    {
        $this->assertNull($this->verify($this->order(), true)['paidRevenue']);
        Http::assertSentCount(1);
    }

    public function test_unavailable_or_mismatched_orders_never_fail_paid_access(): void
    {
        $this->assertNull($this->verify([], false, 403)['paidRevenue']);
        foreach ([['state' => 'REFUNDED'], ['purchaseToken' => 'other-token'],
            ['orderId' => 'other-order'], ['lineItems' => [['productId' => 'other']]]] as $change) {
            $this->assertNull($this->verify(array_replace($this->order(), $change))['paidRevenue']);
        }
    }
}
