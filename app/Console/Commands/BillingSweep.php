<?php

namespace App\Console\Commands;

use App\Jobs\ReconcileKashierOrder;
use App\Jobs\ReconcileUserBilling;
use App\Models\BillingEvent;
use App\Models\KashierOrder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BillingSweep extends Command
{
    protected $signature = 'automind:billing-sweep';

    protected $description = 'Check overdue store purchases, checkout sessions and billing queue health';

    public function handle(): int
    {
        if (! config('billing.enabled')) {
            return self::SUCCESS;
        }

        if (config('queue.default') === 'database') {
            $stalled = DB::table('jobs')->where('queue', 'billing')->where('available_at', '<=', time() - 300)->count();
            $failed = DB::table('failed_jobs')->where('queue', 'billing')->count();
            $events = BillingEvent::whereNotIn('processing_status', ['processed', 'ignored'])
                ->where('received_at', '<=', now()->subMinutes(5))->count();
            $overdue = KashierOrder::where('mode', config('kashier.mode'))->where('status', 'pending')
                ->where('expires_at', '<=', now()->subMinutes(15))->count();
            Cache::put('billing:attention', (bool) ($stalled || $failed || $events || $overdue), 600);
            if (($stalled || $failed || $events || $overdue) && Cache::add('billing:alert', true, 300)) {
                Log::critical('billing_attention_required', compact('stalled', 'failed', 'events', 'overdue'));
            }
        }

        if (Cache::add('billing:sweep', true, 240)) {
            if (ReconcileUserBilling::due(max(1, (int) config('billing.reconciliation.stale_hours')) * 60)->exists()) {
                ReconcileUserBilling::dispatch();
            }

            KashierOrder::where('mode', config('kashier.mode'))->where('status', 'pending')
                ->whereNotNull('session_id')->whereNotNull('user_id')->where('expires_at', '<=', now())
                ->orderBy('last_checked_at')->orderBy('expires_at')->limit(50)->pluck('id')
                ->each(fn ($id) => ReconcileKashierOrder::dispatch($id));
        }

        Cache::put('billing:last-sweep', now()->timestamp, 86400);
        try {
            app(\App\Services\Billing\BillingMonitor::class)->record();
        } catch (\Throwable $error) {
            Log::error('billing_monitor_unavailable', ['type' => $error::class]);
        }

        return self::SUCCESS;
    }
}
