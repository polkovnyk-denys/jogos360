<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use Closure;

/**
 * Cryptomus Merchant API v1 adapter.
 *
 * Authentication:
 *   merchant: {merchant_id}
 *   sign: md5(base64_encode($rawJsonBody) . $paymentApiKey)
 *   Content-Type: application/json
 *
 * Credentials:
 *   apiKey => Merchant ID (UUID)
 *   secret => Payment API Key (NEVER Payout API Key or User API Key)
 */
final class CryptomusGateway extends Gateway
{
    public const BASE_URL = 'https://api.cryptomus.com/v1';

    /** @var list<string> Common 2-decimal fiat invoice currencies accepted by Cryptomus Merchant API. */
    public const CURRENCIES = [
        'USD', 'EUR', 'GBP', 'PLN', 'UAH', 'CAD', 'CHF', 'CZK', 'TRY', 'BRL', 'AUD', 'KZT', 'RUB',
    ];

    /** Generate exact Cryptomus request signature over the serialized JSON body being sent. */
    public static function signBody(string $jsonBody, string $paymentApiKey): string
    {
        return md5(base64_encode($jsonBody).$paymentApiKey);
    }

    /** Check whether a Merchant ID looks like a valid UUID. */
    public static function isValidMerchantId(string $merchantId): bool
    {
        return preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', trim($merchantId)) === 1;
    }

    /**
     * Map a Cryptomus invoice status to a normalized Jogos internal signal kind.
     *
     * Final success: paid, paid_over
     * Partial / wrong amount: wrong_amount (NEVER grants access automatically)
     * Terminal failure / expiry: cancel, fail, system_fail
     * Pending: check, process, confirm_check, confirmations
     */
    public static function mapStatus(string $status): string
    {
        return match (strtolower(trim($status))) {
            'paid', 'paid_over' => 'paid',
            'wrong_amount', 'wrong_amount_waiting' => 'partial',
            'cancel', 'fail', 'system_fail', 'locked' => 'expired',
            default => 'pending',
        };
    }

    /**
     * Validate Merchant ID and Payment API Key using read-only POST /v1/payment/services.
     * Never creates a real payment to validate credentials.
     *
     * @return array{ok: bool, error: ?string, services: list<array<string, mixed>>}
     */
    public static function validateCredentials(array $keys, Closure $request): array
    {
        $merchantId = trim((string) ($keys['apiKey'] ?? ''));
        $apiKey = trim((string) ($keys['secret'] ?? ''));
        if (! self::isValidMerchantId($merchantId)) {
            return ['ok' => false, 'error' => 'invalid_merchant_id', 'services' => []];
        }
        if ($apiKey === '' || strlen($apiKey) < 16) {
            return ['ok' => false, 'error' => 'invalid_api_key', 'services' => []];
        }

        try {
            $reply = self::call($keys, '/payment/services', $request, null);
        } catch (CheckoutError $exception) {
            return ['ok' => false, 'error' => $exception->getMessage(), 'services' => []];
        }

        $services = is_array($reply['result'] ?? null) ? $reply['result'] : [];

        return ['ok' => true, 'error' => null, 'services' => $services];
    }

    /** Fetch supported payment currencies from /v1/payment/services. */
    public static function getSupportedCurrencies(array $keys, Closure $request): array
    {
        $res = self::validateCredentials($keys, $request);
        if (! $res['ok']) {
            return [];
        }
        $currencies = [];
        foreach ($res['services'] as $service) {
            $code = strtoupper(trim((string) ($service['currency'] ?? '')));
            if ($code !== '') {
                $currencies[$code] = $code;
            }
        }

        return array_values($currencies);
    }

    /** Fetch supported cryptocurrency networks from /v1/payment/services. */
    public static function getSupportedNetworks(array $keys, Closure $request): array
    {
        $res = self::validateCredentials($keys, $request);
        if (! $res['ok']) {
            return [];
        }
        $networks = [];
        foreach ($res['services'] as $service) {
            $net = strtoupper(trim((string) ($service['network'] ?? '')));
            if ($net !== '') {
                $networks[$net] = $net;
            }
        }

        return array_values($networks);
    }

    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $payload = [
            'amount' => CheckoutService::textAmount((int) $order['cents']),
            'currency' => strtoupper((string) $order['currency']),
            'order_id' => (string) $order['reference'],
            'lifetime' => 3600,
        ];
        if (($urls['hook'] ?? '') !== '') {
            $payload['url_callback'] = (string) $urls['hook'];
        }
        if (($urls['cancel'] ?? '') !== '') {
            $payload['url_return'] = (string) $urls['cancel'];
        }
        if (($urls['status'] ?? '') !== '') {
            $payload['url_success'] = (string) $urls['status'];
        }

        $reply = self::call($keys, '/payment', $request, $payload);
        $result = is_array($reply['result'] ?? null) ? $reply['result'] : [];

        return self::invoice($result, 'uuid', 'url');
    }

    /** Create an in-bot Cryptomus hosted payment page without throwing on API failures. */
    public static function createInvoice(
        array $keys,
        array $order,
        Closure $request,
        string $webhookUrl,
        string $returnUrl,
        string $cancelUrl,
    ): array {
        try {
            return self::create('cryptomus', $keys, $order, $request, [
                'hook' => $webhookUrl,
                'status' => $returnUrl,
                'cancel' => $cancelUrl,
            ], []);
        } catch (CheckoutError) {
            return ['id' => '', 'url' => ''];
        }
    }

    /** Query Cryptomus POST /v1/payment/info and return a normalized settlement signal. */
    public static function invoiceStatus(array $keys, array $order, Closure $request): ?array
    {
        $gatewayId = trim((string) ($order['gateway_id'] ?? ''));
        $reference = trim((string) ($order['reference'] ?? ''));
        if ($gatewayId === '' && $reference === '') {
            return null;
        }
        $payload = $gatewayId !== '' ? ['uuid' => $gatewayId] : ['order_id' => $reference];
        try {
            $reply = self::call($keys, '/payment/info', $request, $payload);
        } catch (CheckoutError) {
            return null;
        }
        $result = is_array($reply['result'] ?? null) ? $reply['result'] : [];
        if ($result === []) {
            return null;
        }

        return self::normalizePayload($result, $order);
    }

    /** Verify incoming Cryptomus webhook signature using constant-time comparison. */
    public static function verifyWebhookSignature(string $rawBody, string $paymentApiKey): bool
    {
        if ($rawBody === '' || $paymentApiKey === '') {
            return false;
        }
        try {
            $data = self::jsonNotification($rawBody);
        } catch (CheckoutError) {
            return false;
        }
        $incomingSign = $data['sign'] ?? null;
        if (! is_string($incomingSign) || $incomingSign === '') {
            return false;
        }
        unset($data['sign']);

        // Match Cryptomus PHP SDK serialization (JSON_UNESCAPED_UNICODE) and also standard json_encode fallback.
        $encodedUnescaped = json_encode($data, JSON_UNESCAPED_UNICODE);
        $encodedDefault = json_encode($data);
        $expectedUnescaped = is_string($encodedUnescaped) ? self::signBody($encodedUnescaped, $paymentApiKey) : '';
        $expectedDefault = is_string($encodedDefault) ? self::signBody($encodedDefault, $paymentApiKey) : '';

        return ($expectedUnescaped !== '' && hash_equals($expectedUnescaped, $incomingSign))
            || ($expectedDefault !== '' && hash_equals($expectedDefault, $incomingSign));
    }

    /** @return array{uuid: string, order_id: string} */
    public static function extractWebhookIdentifiers(string $rawBody): array
    {
        try {
            $data = self::jsonNotification($rawBody);
        } catch (CheckoutError) {
            return ['uuid' => '', 'order_id' => ''];
        }

        return [
            'uuid' => is_string($data['uuid'] ?? null) ? trim($data['uuid']) : '',
            'order_id' => is_string($data['order_id'] ?? null) ? trim($data['order_id']) : '',
        ];
    }

    /** Normalize a Cryptomus payment info / webhook payload against an internal order row. */
    public static function normalizePayload(array $data, array $order): ?array
    {
        $gatewayId = (string) ($data['uuid'] ?? ($order['gateway_id'] ?? ''));
        $reference = (string) ($data['order_id'] ?? ($order['reference'] ?? ''));
        if ($reference === '' || $reference !== (string) ($order['reference'] ?? '')) {
            return null;
        }
        if (! empty($order['gateway_id']) && $gatewayId !== '' && $gatewayId !== (string) $order['gateway_id']) {
            return null;
        }

        $providerStatus = strtolower(trim((string) ($data['status'] ?? '')));
        $mapped = self::mapStatus($providerStatus);
        if ($mapped === 'expired') {
            return [
                'kind' => 'expired',
                'ref' => $reference,
                'gateway' => $gatewayId,
                'provider_status' => $providerStatus,
            ];
        }
        if ($mapped === 'partial') {
            return [
                'kind' => 'partial',
                'ref' => $reference,
                'gateway' => $gatewayId,
                'provider_status' => $providerStatus,
                'paid_amount' => isset($data['payment_amount']) ? (string) $data['payment_amount'] : null,
                'paid_currency' => isset($data['payer_currency']) ? strtoupper((string) $data['payer_currency']) : null,
                'network' => isset($data['network']) ? (string) $data['network'] : null,
                'tx_hash' => isset($data['txid']) ? (string) $data['txid'] : null,
            ];
        }
        if ($mapped !== 'paid') {
            return null;
        }

        $rawAmount = (string) ($data['amount'] ?? '');
        $paidCents = CheckoutService::cents($rawAmount);
        $expectedCents = (int) ($order['amount'] ?? $order['cents'] ?? -1);
        $paidCurrency = strtoupper(trim((string) ($data['currency'] ?? '')));
        $expectedCurrency = strtoupper(trim((string) ($order['currency'] ?? '')));
        if ($paidCents === null || $paidCents !== $expectedCents || $paidCurrency !== $expectedCurrency) {
            return null;
        }

        return [
            'kind' => 'paid',
            'ref' => $reference,
            'gateway' => $gatewayId,
            'payment' => $gatewayId,
            'cents' => $paidCents,
            'currency' => $paidCurrency,
            'provider_status' => $providerStatus,
            'paid_amount' => isset($data['payment_amount']) ? (string) $data['payment_amount'] : null,
            'paid_currency' => isset($data['payer_currency']) ? strtoupper((string) $data['payer_currency']) : null,
            'network' => isset($data['network']) ? (string) $data['network'] : null,
            'tx_hash' => isset($data['txid']) ? (string) $data['txid'] : null,
        ];
    }

    /** Send a signed JSON request to Cryptomus Merchant API v1. */
    private static function call(array $keys, string $path, Closure $request, ?array $payload): array
    {
        $merchantId = trim((string) ($keys['apiKey'] ?? ''));
        $apiKey = trim((string) ($keys['secret'] ?? ''));
        $jsonBody = $payload === null ? '' : (json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
        $sign = self::signBody($jsonBody, $apiKey);
        $headers = [
            'merchant' => $merchantId,
            'sign' => $sign,
            'Content-Type' => 'application/json',
        ];
        // When payload is null, send empty array/string through transport while preserving exact signature over ''.
        $reply = $request(self::BASE_URL.$path, $headers, $jsonBody, 'POST');
        if (! is_array($reply)) {
            throw new CheckoutError('Cryptomus API returned an invalid response.', 502);
        }
        if (isset($reply['state']) && (int) $reply['state'] !== 0) {
            $msg = is_string($reply['message'] ?? null) ? $reply['message'] : 'Cryptomus API error';
            throw new CheckoutError($msg, 400);
        }

        return $reply;
    }
}
