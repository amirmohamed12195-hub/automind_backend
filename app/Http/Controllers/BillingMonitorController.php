<?php

namespace App\Http\Controllers;

use App\Models\StorePurchase;
use App\Services\Billing\BillingMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class BillingMonitorController
{
    public function __invoke(BillingMonitor $monitor): JsonResponse
    {
        $data = $monitor->snapshot();
        $history = $monitor->history();
        if (config('billing.enabled') && $history['checked'] < time() - 300) {
            $data['issues']['scanner'] = ['title' => 'Incident tracking overdue', 'detail' => 'Check the monitor log and private storage. Live checks are still shown.', 'severity' => 'warning', 'user' => null];
        }
        $orders = DB::table('kashier_orders')->where('mode', 'live')->latest()->limit(20)
            ->get(['id', 'user_id', 'plan_code', 'amount_minor', 'currency', 'status', 'created_at']);
        $transactions = StorePurchase::where('environment', 'production')->whereIn('platform', ['google', 'apple'])
            ->latest('last_verified_at')->limit(20)->get(['user_id', 'platform', 'product_id', 'state', 'raw_reference', 'last_verified_at'])
            ->reject(fn ($purchase) => $purchase->raw_reference['testPurchase'] ?? false);
        $ids = collect($data['issues'])->pluck('user')->merge(array_column($data['recent'], 0))->merge($transactions->pluck('user_id'))->merge($orders->pluck('user_id'))->filter()->unique();
        $users = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');
        $keys = [];
        foreach ($data['issues'] as $key => $issue) {
            $keys[] = hash('sha256', $key);
        }

        return response()->json([
            'html' => view('partials.billing-monitor', $data + compact('history', 'orders', 'users', 'transactions'))->render(),
            'keys' => $keys,
            'missing' => $data['missing'],
        ])->header('Cache-Control', 'private, no-store');
    }
}
