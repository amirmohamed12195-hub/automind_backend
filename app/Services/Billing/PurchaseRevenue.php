<?php

namespace App\Services\Billing;

use App\Models\KashierOrder;
use App\Models\StorePurchase;
use Carbon\CarbonImmutable;

/** Gross purchase value for ad attribution, not net profit or financial reporting. */
final class PurchaseRevenue
{
    public function store(StorePurchase $purchase): ?array
    {
        if ($purchase->environment !== 'production' || $purchase->state !== 'active') {
            return null;
        }
        $raw = $purchase->raw_reference ?? [];
        if ($raw['testPurchase'] ?? false) {
            return null;
        }
        if ($purchase->platform === 'apple') {
            if (($raw['ownershipType'] ?? null) === 'FAMILY_SHARED'
                || ($raw['transactionReason'] ?? null) === 'RENEWAL') {
                return null;
            }
            $price = $raw['priceMilliunits'] ?? null;
            if (! is_int($price) || $price <= 0) {
                return null;
            }

            return $this->payload('apple:'.$purchase->transaction_id,
                bcdiv((string) $price, '1000', 3), $raw['currency'] ?? null,
                $purchase->purchased_at?->toIso8601String());
        }
        if ($purchase->platform === 'google' && is_array($raw['paidRevenue'] ?? null)) {
            $paid = $raw['paidRevenue'];

            return $this->payload('google:'.$purchase->order_id,
                $paid['value'] ?? null, $paid['currency'] ?? null, $paid['paidAt'] ?? null);
        }

        return null;
    }

    public function kashier(KashierOrder $order): ?array
    {
        if ($order->mode !== 'live' || $order->status !== 'paid' || $order->store_purchase_id === null) {
            return null;
        }

        return $this->payload('kashier:'.$order->id,
            bcdiv((string) $order->amount_minor, '100', 2), $order->currency,
            $order->paid_at?->toIso8601String());
    }

    private function payload(string $identity, mixed $value, mixed $currency, mixed $paidAt): ?array
    {
        if (! is_string($value) || ! preg_match('/^\d+(?:\.\d{1,9})?$/', $value)
            || ! is_finite((float) $value) || (float) $value <= 0
            || ! is_string($currency) || ! preg_match('/^[A-Z]{3}$/', $currency)
            || ! is_string($paidAt)) {
            return null;
        }
        try {
            $date = CarbonImmutable::parse($paidAt);
        } catch (\Throwable) {
            return null;
        }
        // Never backfill historical purchases into a new ad campaign.
        if ($date->lt(now()->subDay()) || $date->gt(now()->addMinutes(5))) {
            return null;
        }

        return [
            'eventId' => hash_hmac('sha256', 'purchase:'.$identity, (string) config('app.key')),
            'value' => $value, 'currency' => $currency,
            'paidAt' => $date->utc()->toIso8601String(),
        ];
    }
}
