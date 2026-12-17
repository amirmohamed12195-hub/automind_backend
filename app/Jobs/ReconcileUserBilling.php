<?php

namespace App\Jobs;

use App\Contracts\AppleStoreProvider;
use App\Contracts\GooglePlayProvider;
use App\Exceptions\BillingException;
use App\Models\StorePurchase;
use App\Services\Billing\PurchaseVerificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ReconcileUserBilling implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public int $timeout = 180;

    public function __construct(public readonly ?string $userId = null)
    {
        $this->onQueue('billing');
    }

    public function backoff(): array
    {
        return [30, 180, 900];
    }

    public int $uniqueFor = 2400;

    public function uniqueId(): string
    {
        return $this->userId ?? 'all';
    }

    public static function candidates(): Builder
    {
        return StorePurchase::query()->whereNotNull('user_id')
            ->whereIn('platform', ['apple', 'google'])
            ->whereNotIn('state', ['expired', 'revoked', 'refunded', 'replaced'])
            ->where(fn ($q) => $q->whereHas('storeProduct', fn ($product) => $product->where('product_type', 'subscription'))
                ->orWhere(fn ($item) => $item->where('platform', 'google')->where('consumed', false)
                    ->whereHas('storeProduct', fn ($product) => $product->where('product_type', 'consumable'))));
    }

    public static function due(int $minutes): Builder
    {
        return self::candidates()->where(fn ($q) => $q->whereNull('last_verified_at')
            ->orWhere('last_verified_at', '<=', now()->subMinutes($minutes))
            ->orWhere(fn ($boundary) => $boundary->where('expires_at', '<=', now())
                ->whereColumn('last_verified_at', '<', 'expires_at')));
    }

    public function handle(AppleStoreProvider $apple, GooglePlayProvider $google, PurchaseVerificationService $purchases): void
    {
        if (! $this->userId) {
            self::due(max(1, (int) config('billing.reconciliation.stale_hours')) * 60)
                ->orderBy('last_verified_at')->limit(max(1, (int) config('billing.reconciliation.batch_size')))
                ->pluck('user_id')->unique()->each(fn ($id) => self::dispatch($id));

            return;
        }

        $query = self::due(5)->with(['user', 'storeProduct'])->where('user_id', $this->userId);

        $query->orderBy('id')->limit(max(1, (int) config('billing.reconciliation.batch_size')))->get()->each(function (StorePurchase $purchase) use ($apple, $google, $purchases): void {
            if (! $purchase->user) {
                return;
            }
            try {
                $verified = $purchase->platform === 'apple' ? $apple->reconcile($purchase) : $google->reconcile($purchase);
                $purchases->record($purchase->user, $verified, 'reconciliation');
            } catch (BillingException $e) {
                Log::warning('billing_reconciliation_failed', [
                    'purchase_id' => $purchase->id, 'platform' => $purchase->platform,
                    'error_code' => $e->errorCode, 'retryable' => $e->retryable,
                ]);
                if ($e->retryable) {
                    throw $e;
                }
                Log::error('billing_purchase_needs_review', ['purchase_id' => $purchase->id, 'code' => $e->errorCode]);
            }
        });
    }
}
