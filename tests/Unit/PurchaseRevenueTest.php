<?php

namespace Tests\Unit;

use App\Models\KashierOrder;
use App\Models\StorePurchase;
use App\Services\Billing\PurchaseRevenue;
use Tests\TestCase;

class PurchaseRevenueTest extends TestCase
{
    private function purchase(array $overrides = []): StorePurchase
    {
        return new StorePurchase(array_replace([
            'platform' => 'apple', 'environment' => 'production', 'state' => 'active',
            'transaction_id' => 'private-store-transaction', 'purchased_at' => now(),
            'raw_reference' => ['priceMilliunits' => 1990, 'currency' => 'USD'],
        ], $overrides));
    }

    public function test_signed_apple_price_converts_milliunits_and_hides_identifiers(): void
    {
        $service = new PurchaseRevenue;
        $p = $this->purchase();
        $a = $service->store($p);
        $this->assertSame('1.990', $a['value']);
        $this->assertSame('USD', $a['currency']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $a['eventId']);
        $this->assertSame($a, $service->store($p));
        $this->assertStringNotContainsString('private-store-transaction', json_encode($a));
        $this->assertCount(4, $a);
    }

    public function test_sandbox_refunds_trials_old_and_shared_purchases_are_excluded(): void
    {
        foreach ([['environment' => 'sandbox'], ['state' => 'refunded'],
            ['purchased_at' => now()->subDays(2)],
            ['raw_reference' => ['priceMilliunits' => 0, 'currency' => 'USD']],
            ['raw_reference' => ['priceMilliunits' => 1990, 'currency' => 'USD', 'ownershipType' => 'FAMILY_SHARED']],
            ['raw_reference' => ['priceMilliunits' => 1990, 'currency' => 'USD', 'transactionReason' => 'RENEWAL']],
            ['raw_reference' => ['priceMilliunits' => 1990, 'currency' => 'invalid']],
        ] as $change) {
            $this->assertNull((new PurchaseRevenue)->store($this->purchase($change)));
        }
    }

    public function test_google_uses_verified_order_amount_and_excludes_license_testers(): void
    {
        $raw = ['paidRevenue' => ['value' => '29.990000000', 'currency' => 'EGP', 'paidAt' => now()->toIso8601String()]];
        $purchase = $this->purchase(['platform' => 'google', 'order_id' => 'order-1', 'raw_reference' => $raw]);
        $this->assertSame('29.990000000', (new PurchaseRevenue)->store($purchase)['value']);
        $purchase->raw_reference = [...$raw, 'testPurchase' => true];
        $this->assertNull((new PurchaseRevenue)->store($purchase));
        $purchase->raw_reference = [];
        $this->assertNull((new PurchaseRevenue)->store($purchase));
    }

    public function test_kashier_requires_live_paid_and_fulfilled_order(): void
    {
        $order = new KashierOrder(['id' => 'order-1', 'mode' => 'live', 'status' => 'paid',
            'amount_minor' => 3000, 'currency' => 'EGP', 'paid_at' => now(), 'store_purchase_id' => 'purchase-1']);
        $this->assertSame('30.00', (new PurchaseRevenue)->kashier($order)['value']);
        $order->mode = 'test';
        $this->assertNull((new PurchaseRevenue)->kashier($order));
        $order->mode = 'live';
        $order->store_purchase_id = null;
        $this->assertNull((new PurchaseRevenue)->kashier($order));
    }
}
