<?php

namespace App\Services\Billing;

use App\Models\StorePurchase;
use App\Models\User;
use App\Services\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class BillingMonitor
{
    public function snapshot(): array
    {
        $issues = [];
        $flag = function (string $key, string $title, string $detail, ?string $user = null, string $severity = 'warning') use (&$issues) {
            $issues[$key] = compact('title', 'detail', 'user', 'severity');
        };
        $tick = (int) cache()->get('billing:last-sweep', 0);
        $queue = DB::table('jobs')->where('queue', 'billing');
        $depth = $queue->count();
        $oldest = $queue->where('available_at', '<=', time())->min('available_at');
        $failed = DB::table('failed_jobs')->where('queue', 'billing')->count();
        if (config('billing.enabled') && (! $tick || $tick < time() - 300)) {
            $flag('worker', 'Billing sweep overdue', 'Check cron and the billing worker lock. No heartbeat in five minutes.', null, 'critical');
        }
        if ($oldest && $oldest <= time() - 300) {
            $flag('queue', 'Billing queue delayed', 'A ready job has waited at least five minutes. Check worker logs.');
        }
        if ($failed) {
            $flag('failed', 'Failed billing jobs', "$failed jobs need review. Check provider state before retrying.");
        }
        $events = DB::table('billing_events')->whereNotIn('processing_status', ['processed', 'ignored'])
            ->where(fn ($q) => $q->whereIn('processing_status', ['failed', 'needs_review'])
                ->orWhere('received_at', '<=', now()->subMinutes(5)))->get();
        foreach ($events as $event) {
            $flag('event.'.$event->id, 'Store notification unresolved', $event->platform.' · '.$event->event_type.' · '.$event->processing_status.' · Check the event in Billing.', null, 'critical');
        }

        $live = DB::table('kashier_orders')->where('mode', 'live');
        $pending = (clone $live)->whereIn('status', ['creating', 'pending'])->count();
        foreach ((clone $live)->whereIn('status', ['creating', 'pending'])->where('expires_at', '<=', now()->subMinutes(15))->cursor() as $order) {
            $flag('checkout.'.$order->id, 'Kashier status overdue', 'Confirm capture with Kashier before granting access.', $order->user_id);
        }
        foreach ((clone $live)->where('status', 'paid')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('store_purchases as p')
            ->whereColumn('p.id', 'kashier_orders.store_purchase_id')->whereColumn('p.user_id', 'kashier_orders.user_id')
            ->whereColumn('p.order_id', 'kashier_orders.id')->where('p.platform', 'kashier')->where('p.environment', 'production')
            ->where('p.state', 'active'))->cursor() as $order) {
            $flag('paid.'.$order->id, 'Paid order missing purchase', 'Kashier · '.$order->plan_code.' · Verify ownership and delivery.', $order->user_id, 'critical');
        }

        $active = 0;
        $missing = 0;
        $recent = [];
        $stores = StorePurchase::query()->from('store_purchases as p')
            ->leftJoin('store_products as sp', 'sp.id', '=', 'p.store_product_id')
            ->leftJoin('kashier_orders as ko', fn ($j) => $j->on('ko.store_purchase_id', '=', 'p.id')->where('ko.mode', 'live'))
            ->leftJoin('billing_plans as bp', 'bp.id', '=', 'ko.billing_plan_id')
            ->where('p.environment', 'production')->whereIn('p.state', ['active', 'canceledActiveUntilExpiry', 'gracePeriod'])
            ->select(['p.id', 'p.user_id', 'p.platform', 'p.raw_reference', 'p.expires_at', 'p.last_verified_at', 'p.product_id', 'p.original_transaction_id',
                'sp.product_type', 'sp.billing_plan_id', 'ko.status as checkout', 'ko.billing_plan_id as web_plan', 'bp.type as web_type', 'ko.access_ends_at'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('store_purchases as newer')
                ->where('p.platform', 'apple')->where('newer.platform', 'apple')->where('newer.environment', 'production')
                ->whereColumn('newer.original_transaction_id', 'p.original_transaction_id')
                ->whereColumn('newer.user_id', 'p.user_id')->whereColumn('newer.purchased_at', '>', 'p.purchased_at'))
            ->selectRaw("exists(select 1 from credit_ledger_entries c where c.store_purchase_id=p.id and c.user_id=p.user_id and c.entry_type='PURCHASE_GRANTED' and c.quantity>0) as granted")
            ->addSelect(['ue.id as grant_id', 'ue.status as grant_status', 'ue.period_end', 'ue.grace_period_end', 'ue.period_start', 'ue.billing_plan_id as grant_plan'])
            ->leftJoin('user_entitlements as ue', fn ($j) => $j->on('ue.store_purchase_id', '=', 'p.id')->on('ue.user_id', '=', 'p.user_id'))
            ->orderByDesc('p.last_verified_at');
        foreach ($stores->cursor() as $p) {
            if ($p->raw_reference['testPurchase'] ?? false) {
                continue;
            }
            $web = $p->platform === 'kashier';
            if ($web && $p->checkout !== 'paid') {
                continue;
            }
            $plan = $web ? $p->web_plan : $p->billing_plan_id;
            $type = $web ? $p->web_type : $p->product_type;
            $label = ucfirst($p->platform).' · '.$p->product_id;
            if ($type === 'subscription') {
                $expiry = $web ? $p->access_ends_at : $p->expires_at;
                if ($expiry && now()->gte($expiry)) {
                    if (! $web && now()->subMinutes(5)->gte($expiry)) {
                        $flag('expiry.'.$p->id, 'Renewal not verified', $label.' · Local term ended. Check store renewal or cancellation.', $p->user_id);
                    }

                    continue;
                }
                if (! $web && (! $p->last_verified_at || now()->subHours(max(1, (int) config('billing.reconciliation.stale_hours')) + 1)->gt($p->last_verified_at))) {
                    $flag('stale.'.$p->id, 'Store verification overdue', $label.' · Verify latest store status.', $p->user_id);
                }
                $end = $p->grant_status === 'gracePeriod' ? $p->grace_period_end : $p->period_end;
                $scheduled = $p->period_start && now()->lt($p->period_start);
                $ok = $p->user_id && $p->grant_id && $p->grant_plan === $plan
                    && in_array($p->grant_status, ['active', 'canceledActiveUntilExpiry', 'gracePeriod'], true)
                    && $end && now()->lt($end) && (! $expiry || Carbon::parse($end)->gte($expiry))
                    && (! $scheduled || ($web && DB::table('user_entitlements')->where('user_id', $p->user_id)
                        ->whereIn('status', ['active', 'canceledActiveUntilExpiry'])->where('period_start', '<=', now())->where('period_end', '>=', $p->period_start)->exists()));
                if (count($recent) < 20) {
                    $recent[] = [$p->user_id, $label, $expiry, $p->last_verified_at, ! $ok ? 'Review' : ($scheduled ? 'Scheduled' : 'Active')];
                }
                if ($ok && ! $scheduled) {
                    $active++;
                }
            } elseif ($type === 'consumable') {
                $ok = $p->user_id && $p->granted;
            } else {
                $ok = false;
            }
            if (! $ok) {
                $missing++;
                $flag('access.'.$p->id, $type === 'consumable' ? 'Report credit missing' : 'Subscription access mismatch',
                    $label.' · Compare the verified purchase with its grant and account.', $p->user_id, 'critical');
            }
        }
        $missing += count(array_filter(array_keys($issues), fn ($k) => str_starts_with($k, 'paid.')));
        $paid = (clone $live)->where('status', 'paid')->count();
        $expired = (clone $live)->where('status', 'expired')->count();
        $this->checkPurchasePaths($flag);
        $issues = collect($issues)->sortBy('severity')->all();

        return compact('recent', 'issues', 'active', 'missing', 'pending', 'paid', 'expired', 'tick', 'depth', 'failed', 'oldest');
    }

    private function checkPurchasePaths(callable $flag): void
    {
        if (! config('billing.enabled')) {
            return;
        }
        $free = (int) DB::table('billing_plans')->where('code', 'FREE')->value('reports_per_period');
        $accounts = User::query()->whereNull('suspended_at')->whereNull('deletion_requested_at')
            ->when($free > 0, fn ($q) => $q->whereIn('id', DB::table('report_entitlement_reservations')
                ->select('user_id')->where('source', 'free')->where('status', 'finalized')
                ->groupBy('user_id')->havingRaw('count(*) >= ?', [$free])))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('user_entitlements as e')->whereColumn('e.user_id', 'users.id')
                ->where(fn ($period) => $period->whereNull('e.period_start')->orWhere('e.period_start', '<=', now()))
                ->where(fn ($status) => $status->where(fn ($ok) => $ok->whereIn('e.status', ['active', 'canceledActiveUntilExpiry'])
                    ->where(fn ($end) => $end->whereNull('e.period_end')->orWhere('e.period_end', '>', now())))
                    ->orWhere(fn ($grace) => $grace->where('e.status', 'gracePeriod')->where('e.grace_period_end', '>', now()))))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('manual_entitlement_grants as g')
                ->whereColumn('g.user_id', 'users.id')->whereNull('g.revoked_at')->where('g.starts_at', '<=', now())->where('g.ends_at', '>', now()))
            ->whereRaw('coalesce((select balance_after from credit_ledger_entries where user_id=users.id order by id desc limit 1),0) <= 0')
            ->get(['id', 'country_code']);
        $paths = [];
        $catalog = app(BillingCatalogService::class);
        foreach ($accounts as $account) {
            $country = strtoupper($account->country_code ?: 'Unknown');
            if (! isset($paths[$country])) {
                $missing = [];
                $kashier = $country === 'EG' && config('kashier.mobile_enabled') && app(PlatformSettings::class)->get('kashier_enabled')
                    && collect(app(KashierCheckoutService::class)->catalog($account))->contains('available', true);
                if (! $kashier) {
                    foreach (['apple', 'google'] as $platform) {
                        $plans = $catalog->forUser($account, $platform)['plans'];
                        if (! collect($plans)->pluck('products')->flatten(1)->contains('availableForSale', true)) {
                            $missing[] = $platform;
                        }
                    }
                }
                $paths[$country] = $missing;
            }
            if ($paths[$country]) {
                $flag('catalog.'.$account->id, 'Free reports exhausted · no purchase option',
                    $country.' · '.implode(', ', $paths[$country]).' · Check regional availability and store products.', $account->id);
            }
        }
    }

    private function path(): string
    {
        return app()->runningUnitTests() ? storage_path('framework/testing/monitor-'.getmypid().'.json') : storage_path('app/private/billing-monitor.json');
    }

    public function history(): array
    {
        return is_file($this->path()) ? File::json($this->path(), JSON_THROW_ON_ERROR) : ['open' => [], 'closed' => [], 'checked' => 0];
    }

    public function record(): void
    {
        cache()->lock('billing:monitor', 90)->get(function () {
            $current = $this->snapshot()['issues'];
            $state = $this->history();
            $time = time();
            $open = [];
            foreach ($current as $key => $issue) {
                $open[$key] = ['start' => $state['open'][$key]['start'] ?? $time, 'title' => $issue['title']];
            }
            foreach (array_diff_key($state['open'], $open) as $key => $issue) {
                array_unshift($state['closed'], $issue + ['ref' => substr($key, -8), 'end' => $time]);
            }
            File::ensureDirectoryExists(dirname($this->path()), 0700);
            File::replace($this->path(), json_encode(['checked' => $time, 'open' => $open,
                'closed' => array_slice($state['closed'], 0, 50)], JSON_THROW_ON_ERROR), 0600);
        });
    }
}
