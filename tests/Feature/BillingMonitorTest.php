<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\CreditLedgerEntry;
use App\Models\KashierOrder;
use App\Models\StorePurchase;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Services\Billing\BillingMonitor;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class BillingMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        File::delete(storage_path('framework/testing/monitor-'.getmypid().'.json'));
        $this->seed(BillingCatalogSeeder::class);
        config(['billing.enabled' => true]);
        cache()->put('billing:last-sweep', time());
    }

    public function test_admin_only_and_no_provider_secrets(): void
    {
        $this->get('/admin/billing/monitor')->assertRedirect(route('admin.login'));
        $this->withSession([config('admin.session_key') => true])->get('/admin/billing/monitor')->assertOk()
            ->assertJsonPath('missing', 0)->assertSee('Kashier payments')->assertDontSee('purchase_token');
    }

    public function test_unfulfilled_live_order_opens_once_and_closes(): void
    {
        $plan = BillingPlan::where('code', 'PLUS_MONTHLY')->sole();
        $order = KashierOrder::create(['user_id' => User::factory()->create()->id, 'billing_plan_id' => $plan->id,
            'plan_code' => $plan->code, 'mode' => 'test', 'idempotency_key' => (string) Str::uuid(), 'amount_minor' => 10000,
            'currency' => 'EGP', 'status' => 'paid', 'paid_at' => now(), 'expires_at' => now()->addHour()]);
        $monitor = app(BillingMonitor::class);
        $this->assertSame(0, $monitor->snapshot()['missing']);
        $order->update(['mode' => 'live']);
        $monitor->record();
        $monitor->record();
        $this->assertCount(1, $monitor->history()['open']);
        $this->assertSame(1, $monitor->snapshot()['missing']);
        $order->update(['status' => 'refunded']);
        $monitor->record();
        $this->assertCount(0, $monitor->history()['open']);
        $this->assertCount(1, $monitor->history()['closed']);
    }

    public function test_active_store_purchase_requires_correct_period_account_and_plan(): void
    {
        $product = DB::table('store_products')->where('product_type', 'subscription')->where('platform', 'google')->first();
        $p = StorePurchase::create(['user_id' => User::factory()->create()->id, 'store_product_id' => $product->id,
            'platform' => 'google', 'product_id' => $product->product_id, 'environment' => 'production', 'state' => 'active',
            'purchased_at' => now()->subMonth(), 'expires_at' => now()->addMonth(), 'last_verified_at' => now()]);
        $m = app(BillingMonitor::class);
        $this->assertSame(1, $m->snapshot()['missing']);
        $e = UserEntitlement::create(['user_id' => $p->user_id, 'billing_plan_id' => $product->billing_plan_id, 'store_purchase_id' => $p->id,
            'entitlement_key' => 'test-grant', 'source' => 'store', 'platform' => 'google', 'status' => 'active', 'period_end' => now()->subDay()]);
        $this->assertSame(1, $m->snapshot()['missing']);
        $e->update(['period_end' => $p->expires_at]);
        $this->assertSame(1, $m->snapshot()['active']);
        $this->assertSame(0, $m->snapshot()['missing']);
        $e->update(['user_id' => User::factory()->create()->id]);
        $this->assertSame(1, $m->snapshot()['missing']);
    }

    public function test_queue_and_heartbeat_detected_even_when_sweep_stopped(): void
    {
        cache()->forget('billing:last-sweep');
        DB::table('jobs')->insert(['queue' => 'billing', 'payload' => '{}', 'attempts' => 0, 'available_at' => time() - 400, 'created_at' => time() - 400]);
        $issues = app(BillingMonitor::class)->snapshot()['issues'];
        $this->assertArrayHasKey('queue', $issues);
        $this->assertArrayHasKey('worker', $issues);
    }

    public function test_used_report_is_not_mistaken_for_a_missing_credit(): void
    {
        $product = DB::table('store_products')->where('product_type', 'consumable')->where('platform', 'google')->first();
        $purchase = StorePurchase::create(['user_id' => User::factory()->create()->id, 'store_product_id' => $product->id,
            'platform' => 'google', 'product_id' => $product->product_id, 'environment' => 'production', 'state' => 'active',
            'purchased_at' => now(), 'last_verified_at' => now(), 'consumed' => true]);
        $monitor = app(BillingMonitor::class);
        $this->assertSame(1, $monitor->snapshot()['missing']);
        foreach (['PURCHASE_GRANTED' => 1, 'REPORT_RESERVED' => -1] as $type => $quantity) {
            CreditLedgerEntry::create(['store_purchase_id' => $quantity === 1 ? $purchase->id : null, 'user_id' => $purchase->user_id,
                'entry_type' => $type, 'quantity' => $quantity, 'balance_after' => max(0, $quantity), 'idempotency_key' => $type]);
        }
        $this->assertSame(0, $monitor->snapshot()['missing']);
    }

    public function test_ended_term_with_stale_active_state_is_a_review_not_proof_of_payment(): void
    {
        $product = DB::table('store_products')->where('product_type', 'subscription')->where('platform', 'google')->first();
        $purchase = StorePurchase::create(['user_id' => User::factory()->create()->id, 'store_product_id' => $product->id,
            'platform' => 'google', 'product_id' => $product->product_id, 'environment' => 'production', 'state' => 'active',
            'purchased_at' => now()->subMonths(2), 'expires_at' => now()->subDay(), 'last_verified_at' => now()->subMonth()]);
        $data = app(BillingMonitor::class)->snapshot();
        $this->assertSame(0, $data['missing']);
        $this->assertArrayHasKey('expiry.'.$purchase->id, $data['issues']);
    }
}
