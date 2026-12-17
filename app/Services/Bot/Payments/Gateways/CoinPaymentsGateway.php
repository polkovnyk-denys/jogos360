<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class CoinPaymentsGateway extends Gateway
{
    /** @var list<string> Supported CoinPayments 2-decimal fiat invoice currencies aligned with tariff currency catalog. */
    public const CURRENCIES = [
        'USD', 'EUR', 'GBP', 'PLN', 'UAH', 'CAD', 'CHF', 'CZK', 'RON', 'TRY', 'BRL', 'AUD', 'THB',
    ];

    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $currency = strtoupper((string) $order['currency']);
        $name = $order['title'];
        $currencyId = self::resolveCurrencyId($currency, $keys, $request);
        $payload = [
            'currency' => $currencyId,
            'invoiceId' => $ref,
            'poNumber' => $ref,
            'items' => [['name' => $name, 'quantity' => ['value' => 1, 'type' => 'quantity'], 'amount' => $amount]],
            'amount' => ['total' => $amount, 'breakdown' => ['subtotal' => $amount]],
            'successUrl' => $urls['status'],
            'cancelUrl' => $urls['cancel'],
        ];
        if (($urls['hook'] ?? '') !== '') {
            $payload['webhooks'] = [[
                'notificationsUrl' => $urls['hook'],
                'notifications' => ['invoiceCompleted', 'invoiceCancelled', 'invoiceTimedOut'],
            ]];
        }
        $reply = self::coinPayments($keys, '', $request, $payload);
        $created = $reply['invoices'][0] ?? $reply;
        $invoice = self::invoice($created, 'id', 'checkoutLink');
        if ($invoice['url'] === '') {
            $invoice = self::invoice($created, 'id', 'link');
        }

        return $invoice;
    }

    /** Create an in-bot CoinPayments invoice without throwing CheckoutError on API failures. */
    public static function createInvoice(
        array $keys,
        array $order,
        Closure $request,
        string $webhookUrl,
        string $returnUrl,
        string $cancelUrl,
    ): array {
        try {
            return self::create('coinpayments', $keys, $order, $request, [
                'hook' => $webhookUrl,
                'status' => $returnUrl,
                'cancel' => $cancelUrl,
            ], []);
        } catch (CheckoutError) {
            return ['id' => '', 'url' => ''];
        }
    }

    /** Poll CoinPayments invoice status and return a normalized in-bot settlement signal. */
    public static function invoiceStatus(array $keys, array $order, Closure $request): ?array
    {
        $gatewayId = (string) ($order['gateway_id'] ?? '');
        $reference = (string) ($order['reference'] ?? '');
        if ($gatewayId === '' || $reference === '') {
            return null;
        }
        try {
            $reply = self::coinPayments($keys, '/'.rawurlencode($gatewayId), $request);
        } catch (CheckoutError) {
            return null;
        }
        $invoice = is_array($reply['invoice'] ?? null) ? $reply['invoice'] : $reply;
        if (($invoice['id'] ?? '') !== $gatewayId) {
            return null;
        }
        $externalRef = (string) ($invoice['invoiceId'] ?? ($invoice['poNumber'] ?? ''));
        if ($externalRef !== '' && $externalRef !== $reference) {
            return null;
        }
        $status = strtolower((string) ($invoice['status'] ?? ''));
        if (in_array($status, ['cancelled', 'timedout', 'timed_out', 'expired'], true)) {
            return ['kind' => 'expired', 'ref' => $reference, 'gateway' => $gatewayId];
        }
        if ($status !== 'completed') {
            return null;
        }
        $paidCents = self::extractTotalCents($invoice['amount'] ?? []);
        $expectedCents = (int) ($order['amount'] ?? $order['cents'] ?? -1);
        $paidCurrency = strtoupper((string) ($invoice['currency']['symbol'] ?? ($order['currency'] ?? '')));
        $expectedCurrency = strtoupper((string) ($order['currency'] ?? ''));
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
        ];
    }

    /** Extract CoinPayments invoice ID from an incoming webhook JSON payload. */
    public static function extractWebhookInvoiceId(string $raw): string
    {
        try {
            $event = self::jsonNotification($raw);
        } catch (CheckoutError) {
            return '';
        }
        $invoiceId = $event['invoice']['id'] ?? ($event['id'] ?? '');

        return is_scalar($invoiceId) ? trim((string) $invoiceId) : '';
    }

    /**
     * Verify HMAC-SHA256 CoinPayments webhook signature headers against any matching endpoint URL.
     *
     * @param  list<string>  $candidateUrls
     */
    public static function verifyWebhookSignature(
        string $raw,
        array $keys,
        string $client,
        string $timestamp,
        string $signature,
        array $candidateUrls,
    ): bool {
        if ($client === '' || $timestamp === '' || $signature === '' || ! hash_equals($keys['apiKey'], $client)) {
            return false;
        }
        foreach ($candidateUrls as $url) {
            if ($url === '') {
                continue;
            }
            $expected = base64_encode(hash_hmac('sha256', "\xEF\xBB\xBFPOST".$url.$client.$timestamp.$raw, $keys['secret'], true));
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $notice = self::jsonNotification($raw);
        $invoiceId = $notice['invoice']['id'] ?? ($notice['id'] ?? '');
        $type = strtolower((string) ($notice['type'] ?? ''));
        if ($type !== 'invoicecompleted' || ! is_scalar($invoiceId) || (string) $invoiceId === '' || ! $find((string) $invoiceId)) {
            return [];
        }
        $invoiceId = (string) $invoiceId;
        $invoice = self::coinPayments($keys, '/'.rawurlencode($invoiceId), $request);

        return strtolower((string) ($invoice['status'] ?? '')) === 'completed' && ($invoice['id'] ?? '') === $invoiceId
            ? self::signal($invoiceId, (string) ($invoice['invoiceId'] ?? ''),
                self::extractTotalCents($invoice['amount'] ?? []), (string) ($invoice['currency']['symbol'] ?? ''), $invoiceId)
            : [];
    }

    private static function resolveCurrencyId(string $currency, array $keys, Closure $request): string
    {
        $explicitId = trim((string) ($keys['extra1'] ?? ''));
        if ($explicitId !== '') {
            $pricingCurrency = $request('https://a-api.coinpayments.net/api/v1/currencies/'.rawurlencode($explicitId), [], '', 'GET');
            if (strtoupper((string) ($pricingCurrency['symbol'] ?? '')) !== $currency || ($pricingCurrency['type'] ?? '') !== 'fiat') {
                throw new CheckoutError('В настройках CoinPayments укажите идентификатор '.$currency.'.', 409);
            }

            return $explicitId;
        }

        $catalog = $request('https://a-api.coinpayments.net/api/v1/currencies?q='.rawurlencode($currency), [], '', 'GET');
        $items = is_array($catalog['items'] ?? null) ? $catalog['items'] : (is_array($catalog) ? $catalog : []);
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $symbol = strtoupper((string) ($item['symbol'] ?? ''));
            $type = strtolower((string) ($item['type'] ?? ''));
            $status = strtolower((string) ($item['status'] ?? 'active'));
            $id = $item['id'] ?? null;
            if ($symbol === $currency && $type === 'fiat' && $status === 'active' && is_scalar($id) && (string) $id !== '') {
                return (string) $id;
            }
        }

        throw new CheckoutError('В CoinPayments не найдена валюта '.$currency.'.', 409);
    }

    private static function extractTotalCents(mixed $amount): ?int
    {
        if (! is_array($amount)) {
            return null;
        }
        $total = $amount['total'] ?? ($amount['displayValue'] ?? null);
        if (is_array($total)) {
            if (is_string($total['displayValue'] ?? null)) {
                return CheckoutService::cents($total['displayValue']);
            }
            if (is_int($total['value'] ?? null)) {
                return $total['value'];
            }
        }
        if (is_string($total) || is_int($total) || is_float($total)) {
            return CheckoutService::cents((string) $total);
        }

        return null;
    }

    private static function coinPayments(array $keys, string $path, Closure $request, ?array $data = null): array
    {
        $url = 'https://a-api.coinpayments.net/api/v2/merchant/invoices'.$path;
        $method = $data === null ? 'GET' : 'POST';
        $body = $data === null ? '' : self::json($data);
        $date = gmdate('Y-m-d\TH:i:s');
        $client = $keys['apiKey'];
        $signature = base64_encode(hash_hmac('sha256', "\xEF\xBB\xBF".$method.$url.$client.$date.$body,
            $keys['secret'], true));

        return $request($url, ['Content-Type: application/json', 'X-CoinPayments-Client: '.$client,
            'X-CoinPayments-Timestamp: '.$date, 'X-CoinPayments-Signature: '.$signature], $body, $method);
    }
}
