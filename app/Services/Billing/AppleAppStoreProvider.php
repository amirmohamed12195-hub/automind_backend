<?php

namespace App\Services\Billing;

use App\Contracts\AppleStoreProvider;
use App\DTO\VerifiedAppleNotification;
use App\DTO\VerifiedStorePurchase;
use App\Exceptions\BillingException;
use App\Models\StorePurchase;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AppleAppStoreProvider implements AppleStoreProvider
{
    public function __construct(private readonly AppleSignedDataVerifier $signedData) {}

    public function verifyPurchase(array $proof): VerifiedStorePurchase
    {
        $environment = $this->normalizeEnvironment($proof['environment'] ?? config('billing.environment'));
        $signed = is_string($proof['signedTransactionInfo'] ?? null) ? $proof['signedTransactionInfo'] : null;
        if ($signed) {
            // App Review and TestFlight transactions are signed as Sandbox
            // even when the installed app is a production build. The signed
            // payload is authoritative, so do not force it through the
            // catalog's configured environment.
            $payload = $this->signedData->verify($signed);
            $environment = $this->normalizeEnvironment($payload['environment'] ?? $environment);

            return $this->purchaseFromPayload($payload, $environment);
        }

        $transactionId = trim((string) ($proof['transactionId'] ?? ''));
        if ($transactionId === '') {
            throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'An Apple transaction identifier is required.');
        }
        $response = $this->request($environment)->get('/inApps/v1/transactions/'.rawurlencode($transactionId));
        if (! array_key_exists('environment', $proof) && $response->status() === 404) {
            $alternateEnvironment = $environment === 'production' ? 'sandbox' : 'production';
            $alternateResponse = $this->request($alternateEnvironment)->get('/inApps/v1/transactions/'.rawurlencode($transactionId));
            if ($alternateResponse->successful()) {
                $environment = $alternateEnvironment;
                $response = $alternateResponse;
            }
        }
        if (! $response->successful() || ! is_string($response->json('signedTransactionInfo'))) {
            throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'Apple could not confirm this transaction.', 422, $response->serverError());
        }
        $signed = $response->json('signedTransactionInfo');

        return $this->purchaseFromPayload($this->signedData->verify($signed), $environment);
    }

    public function verifyNotification(string $signedPayload): VerifiedAppleNotification
    {
        $payload = $this->signedData->verify($signedPayload);
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $environment = $this->normalizeEnvironment($data['environment'] ?? null);
        $this->validateApplication($data, $environment, true);
        $transaction = null;
        if (is_string($data['signedTransactionInfo'] ?? null)) {
            $transaction = $this->purchaseFromPayload($this->signedData->verify($data['signedTransactionInfo']), $environment);
        }
        $uuid = trim((string) ($payload['notificationUUID'] ?? ''));
        if ($uuid === '') {
            throw new BillingException('WEBHOOK_SIGNATURE_INVALID', 'Apple notification UUID is missing.', 400);
        }

        return new VerifiedAppleNotification(
            $uuid,
            (string) ($payload['notificationType'] ?? 'UNKNOWN'),
            isset($payload['subtype']) ? (string) $payload['subtype'] : null,
            $environment,
            $payload,
            $transaction,
        );
    }

    public function reconcile(StorePurchase $purchase): VerifiedStorePurchase
    {
        if (! $purchase->transaction_id) {
            throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'Apple transaction identifier is unavailable.');
        }

        return $this->verifyPurchase(['transactionId' => $purchase->transaction_id, 'environment' => $purchase->environment]);
    }

    /** @param array<string, mixed> $payload */
    private function purchaseFromPayload(array $payload, string $environment): VerifiedStorePurchase
    {
        $this->validateApplication($payload, $environment);
        $transactionId = trim((string) ($payload['transactionId'] ?? ''));
        $originalId = trim((string) ($payload['originalTransactionId'] ?? ''));
        $productId = trim((string) ($payload['productId'] ?? ''));
        if ($transactionId === '' || $productId === '') {
            throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'Apple transaction fields are incomplete.');
        }
        $subscription = str_contains(strtolower((string) ($payload['type'] ?? '')), 'subscription');
        $autoRenew = false;
        $graceEnd = null;
        if ($subscription) {
            if ($originalId === '') {
                throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'Missing subscription identity.');
            }
            [$state, $autoRenew, $graceEnd, $latest] = $this->subscriptionStatus($originalId, $environment);
            $this->validateApplication($latest, $environment);
            if (($latest['originalTransactionId'] ?? null) !== $originalId
                || empty($latest['transactionId']) || empty($latest['productId'])
                || ! str_contains(strtolower((string) ($latest['type'] ?? '')), 'subscription')
                || (isset($payload['appAccountToken'], $latest['appAccountToken'])
                    && strcasecmp($payload['appAccountToken'], $latest['appAccountToken']) !== 0)) {
                throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'Apple subscription identity mismatch.');
            }
            $payload = $latest;
            $transactionId = (string) $latest['transactionId'];
            $productId = (string) $latest['productId'];
        } else {
            $state = 'active';
        }
        $productType = $subscription ? 'subscription' : 'consumable';
        $expiresAt = $this->milliseconds($payload['expiresDate'] ?? null);
        if ($subscription && ! $expiresAt) {
            throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'Missing Apple subscription expiry.');
        }
        $revokedAt = $this->milliseconds($payload['revocationDate'] ?? null);
        if ($revokedAt) {
            $state = 'revoked';
        }

        return new VerifiedStorePurchase(
            'apple', $environment, $productId, $productType, $state,
            null, $payload['offerIdentifier'] ?? null, $transactionId, $originalId ?: $transactionId,
            null, null, isset($payload['appAccountToken']) ? strtolower((string) $payload['appAccountToken']) : null,
            $this->milliseconds($payload['purchaseDate'] ?? null), $this->milliseconds($payload['purchaseDate'] ?? null),
            $expiresAt, $graceEnd, $autoRenew, true, $productType === 'consumable',
            ['priceMilliunits' => $payload['price'] ?? null, 'currency' => $payload['currency'] ?? null, 'ownershipType' => $payload['inAppOwnershipType'] ?? null, 'transactionReason' => $payload['transactionReason'] ?? null, 'revocationDate' => $revokedAt?->toIso8601String()],
        );
    }

    /** @return array{0: string, 1: bool, 2: ?CarbonImmutable, 3: array} */
    private function subscriptionStatus(string $originalId, string $environment): array
    {
        $response = $this->request($environment)->get('/inApps/v1/subscriptions/'.rawurlencode($originalId));
        if (! $response->successful()) {
            throw new BillingException(
                'STORE_UNAVAILABLE',
                'Apple subscription status could not be confirmed.',
                $response->status() === 404 ? 422 : 503,
                $response->serverError() || $response->status() === 429,
            );
        }
        $transaction = collect($response->json('data', []))->flatMap(fn ($group) => $group['lastTransactions'] ?? [])
            ->first(fn ($item) => ($item['originalTransactionId'] ?? null) === $originalId);
        if (! is_string($transaction['signedTransactionInfo'] ?? null)) {
            throw new BillingException('STORE_UNAVAILABLE', 'Latest Apple transaction unavailable.', 503, true);
        }
        $latest = $this->signedData->verify($transaction['signedTransactionInfo']);
        $status = match ((int) ($transaction['status'] ?? 0)) {
            1 => 'active', 2 => 'expired', 3 => 'billingRetry', 4 => 'gracePeriod', 5 => 'revoked', default => throw new BillingException('STORE_UNAVAILABLE', 'Unknown Apple subscription status.', 503, true),
        };
        $renewal = is_string($transaction['signedRenewalInfo'] ?? null)
            ? $this->signedData->verify($transaction['signedRenewalInfo'])
            : [];

        return [$status, (int) ($renewal['autoRenewStatus'] ?? 0) === 1, $this->milliseconds($renewal['gracePeriodExpiresDate'] ?? null), $latest];
    }

    /** @param array<string, mixed> $payload */
    private function validateApplication(array $payload, string $environment, bool $notification = false): void
    {
        if (($payload['bundleId'] ?? null) !== config('billing.apple.bundle_id')) {
            throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'Apple transaction bundle identifier does not match AutoMind.');
        }
        if (strtolower((string) ($payload['environment'] ?? '')) !== $environment) {
            throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'Apple transaction environment does not match the verification environment.');
        }
        if (($notification || array_key_exists('appAppleId', $payload)) && $environment === 'production' && config('billing.apple.app_id') && (string) ($payload['appAppleId'] ?? '') !== (string) config('billing.apple.app_id')) {
            throw new BillingException('PURCHASE_VERIFICATION_FAILED', 'Apple application identifier does not match AutoMind.');
        }
    }

    private function request(string $environment): PendingRequest
    {
        $base = $environment === 'production' ? config('billing.apple.production_api_url') : config('billing.apple.sandbox_api_url');

        return Http::baseUrl((string) $base)->acceptJson()->withToken($this->apiToken())->timeout(15)->retry(2, 250, throw: false);
    }

    private function apiToken(): string
    {
        $issuer = trim((string) config('billing.apple.issuer_id'));
        $keyId = trim((string) config('billing.apple.key_id'));
        $key = trim((string) config('billing.apple.private_key'));
        $path = trim((string) config('billing.apple.private_key_path'));
        if ($key === '' && $path !== '' && is_file($path)) {
            $key = (string) file_get_contents($path);
        }
        $key = str_replace('\\n', "\n", $key);
        if ($issuer === '' || $keyId === '' || $key === '') {
            throw new BillingException('STORE_CREDENTIALS_MISSING', 'Apple App Store Server credentials are not configured.', 503);
        }
        $now = time();

        return JWT::encode([
            'iss' => $issuer, 'iat' => $now, 'exp' => $now + 1200,
            'aud' => 'appstoreconnect-v1', 'bid' => config('billing.apple.bundle_id'), 'nonce' => (string) Str::uuid(),
        ], $key, 'ES256', $keyId, ['typ' => 'JWT']);
    }

    private function normalizeEnvironment(mixed $environment): string
    {
        return strtolower((string) $environment) === 'production' ? 'production' : 'sandbox';
    }

    private function milliseconds(mixed $value): ?CarbonImmutable
    {
        return is_numeric($value) ? CarbonImmutable::createFromTimestampMs((int) $value) : null;
    }
}
