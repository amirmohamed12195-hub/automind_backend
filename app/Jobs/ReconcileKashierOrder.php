<?php

namespace App\Jobs;

use App\Models\KashierOrder;
use App\Services\Billing\KashierCheckoutService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class ReconcileKashierOrder implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $uniqueFor = 1800;

    public int $tries = 4;

    public int $timeout = 60;

    public function __construct(public readonly string $orderId)
    {
        $this->onQueue('billing');
    }

    public function uniqueId(): string
    {
        return $this->orderId;
    }

    public function backoff(): array
    {
        return [60, 180, 600];
    }

    public function handle(KashierCheckoutService $service): void
    {
        $order = KashierOrder::whereKey($this->orderId)->where('status', 'pending')
            ->where('mode', config('kashier.mode'))->whereNotNull('session_id')
            ->whereNotNull('user_id')->where('expires_at', '<=', now())->first();
        if ($order) {
            $service->refresh($order);
        }
    }
}
