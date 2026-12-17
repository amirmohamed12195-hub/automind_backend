<?php

namespace Tests\Feature;

use App\Exceptions\BillingException;
use App\Models\BillingPlan;
use App\Models\BillingPlanRegion;
use App\Models\DiagnosticSession;
use App\Models\StoreProduct;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\Vehicle;
use App\Services\Billing\AppleAppStoreProvider;
use App\Services\Billing\AppleSignedDataVerifier;
use App\Services\Billing\BillingCatalogService;
use App\Services\Billing\BillingMonitor;
use App\Services\Billing\EntitlementService;
use App\Services\Billing\KashierCheckoutService;
use App\Services\Billing\ReportEntitlementService;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class CustomerAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.enabled' => true, 'billing.environment' => 'production', 'billing.platforms.apple' => true, 'billing.platforms.google' => true, 'billing.apple.bundle_id' => 'com.automind.ai', 'billing.apple.app_id' => '12345']);
        Http::preventStrayRequests();
        $this->seed(BillingCatalogSeeder::class);
    }

    private function provider(bool $subscription): AppleAppStoreProvider
    {
        $signed = Mockery::mock(AppleSignedDataVerifier::class);
        $payload = ['bundleId' => 'com.automind.ai', 'transactionId' => '1001', 'originalTransactionId' => '1001', 'environment' => 'Production', 'purchaseDate' => now()->subMonth()->getTimestampMs(), 'productId' => config('billing.products.'.($subscription ? 'plus_monthly' : 'single_report').'.apple'), 'type' => $subscription ? 'Auto-Renewable Subscription' : 'Consumable'];
        if ($subscription) {
            $payload['expiresDate'] = now()->subDay()->getTimestampMs();
            $new = array_replace($payload, ['expiresDate' => now()->addDays(29)->getTimestampMs(), 'transactionId' => '1002']);
            $signed->shouldReceive('verify')->with('new')->andReturn($new);
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            openssl_pkey_export($key, $pem);
            config(['billing.apple.issuer_id' => 'test-only', 'billing.apple.key_id' => 'test', 'billing.apple.private_key' => $pem]);
            Http::fake(['*/inApps/v1/subscriptions/1001' => Http::response(['data' => [['lastTransactions' => [['originalTransactionId' => '1001', 'status' => 1, 'signedTransactionInfo' => 'new']]]]])]);
        }
        $signed->shouldReceive('verify')->with('old')->andReturn($payload);

        return new AppleAppStoreProvider($signed);
    }

    public function test_production_apple_purchase_with_standard_transaction_fields(): void
    {
        $this->assertSame('active', $this->provider(false)->verifyPurchase(['signedTransactionInfo' => 'old'])->state);
    }

    public function test_late_apple_event_does_not_roll_back_active_expiry(): void
    {
        $p = $this->provider(true)->verifyPurchase(['signedTransactionInfo' => 'old']);
        $this->assertSame('active', $p->state);
        $this->assertTrue($p->expiresAt->isFuture(), 'Latest Apple transaction is active but provider returned expired term.');
    }

    public function test_user_after_last_free_report_has_a_purchase_path(): void
    {
        BillingPlan::where('code', 'FREE')->update(['reports_per_period' => 1]);
        $u = User::factory()->create(['country_code' => 'UA']);
        $v = Vehicle::factory()->for($u)->create();
        $reports = app(ReportEntitlementService::class);
        $make = fn () => DiagnosticSession::factory()->create(['user_id' => $u->id, 'vehicle_id' => $v->id]);
        $s = $make();
        $reports->reserve($s);
        $reports->finalize($s);
        try {
            $reports->reserve($make());
            $this->fail();
        } catch (BillingException $e) {
            $this->assertSame('ENTITLEMENT_REQUIRED', $e->errorCode);
        }
        $n = 0;
        foreach (['apple', 'google'] as $platform) {
            $cat = app(BillingCatalogService::class)->forUser($u, $platform);
            $n += collect($cat['plans'])->pluck('products')->flatten(1)->where('availableForSale', true)->count();
        }
        $this->assertGreaterThan(0, $n, 'No available plan after free quota.');
    }

    public function test_annual_quota_includes_twelve_independent_months_and_february(): void
    {
        $anchor = now()->setDate(2028, 1, 31)->setTime(9, 15);
        $this->travelTo($anchor->copy());
        BillingPlan::where('code', 'FREE')->update(['reports_per_period' => 0]);
        $u = User::factory()->create();
        $v = Vehicle::factory()->for($u)->create();
        $sub = UserEntitlement::create(['user_id' => $u->id, 'billing_plan_id' => BillingPlan::where('code', 'PLUS_YEARLY')->sole()->id,
            'source' => 'store', 'entitlement_key' => 'one-year', 'status' => 'active', 'period_start' => $anchor, 'period_end' => $anchor->copy()->addYear()]);
        $reports = app(ReportEntitlementService::class);
        $make = fn () => DiagnosticSession::factory()->create(['user_id' => $u->id, 'vehicle_id' => $v->id]);
        for ($i = 0; $i < 12; $i++) {
            $this->travelTo($anchor->copy()->addMonthsNoOverflow($i));
            for ($n = 0; $n < 4; $n++) {
                $session = $make();
                $reservation = $reports->reserve($session);
                $reports->finalize($session);
                $this->assertSame('subscription', $reservation->source);
            }
            $this->travelTo($anchor->copy()->addMonthsNoOverflow($i + 1)->subSecond());
            try {
                $reports->reserve($make());
                $this->fail('Fifth report should require additional credit');
            } catch (BillingException $e) {
                $this->assertSame('REPORT_LIMIT_REACHED', $e->errorCode);
            }
        }
        $this->assertSame(12, $sub->usagePeriods()->count());
        $this->travelTo($anchor->copy()->addYear());
        $this->assertNull(app(EntitlementService::class)->activeSubscription($u));
    }

    public function test_hidden_region_stays_hidden_and_alert_resolves_when_offers_return(): void
    {
        StoreProduct::where('platform', 'google')->update(['active_for_sale' => true, 'store_status' => 'active']);
        BillingPlan::where('code', 'FREE')->update(['reports_per_period' => 0]);
        $u = User::factory()->create(['country_code' => 'QA']);
        $m = app(BillingMonitor::class);
        $this->assertArrayNotHasKey('catalog.'.$u->id, $m->snapshot()['issues']);
        foreach (BillingPlan::all() as $plan) {
            $plan->regions()->create(['country_code' => 'QA', 'visible' => false, 'paywall_variant' => 'default']);
        }
        $this->assertArrayHasKey('catalog.'.$u->id, $m->snapshot()['issues']);
        BillingPlanRegion::where('country_code', 'QA')->update(['visible' => true]);
        $this->assertArrayNotHasKey('catalog.'.$u->id, $m->snapshot()['issues']);
    }

    public function test_kashier_checkout_excludes_non_egypt_accounts_even_on_web(): void
    {
        config(['kashier.enabled' => true]);
        $user = User::factory()->create(['country_code' => 'SA']);
        $checkout = app(KashierCheckoutService::class);
        $this->assertSame([], $checkout->catalog($user));
        $this->expectException(BillingException::class);
        $checkout->create($user, 'PLUS_YEARLY', (string) Str::uuid());
    }

    public function test_notification_still_requires_app_id(): void
    {
        $signed = Mockery::mock(AppleSignedDataVerifier::class);
        $signed->shouldReceive('verify')->once()->andReturn(['notificationUUID' => 'abc', 'data' => ['bundleId' => 'com.automind.ai', 'environment' => 'Production']]);
        $this->expectException(BillingException::class);
        (new AppleAppStoreProvider($signed))->verifyNotification('outer');
    }
}
