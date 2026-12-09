<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class CoinPaymentsGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $currency = $order['currency'];
        $name = $order['title'];
        $pricingCurrency = $request('https://a-api.coinpayments.net/api/v1/currencies/'.rawurlencode($keys['extra1']), [], '', 'GET');
        if (($pricingCurrency['symbol'] ?? '') !== $currency || ($pricingCurrency['type'] ?? '') !== 'fiat') {
            throw new CheckoutError('В настройках CoinPayments укажите идентификатор USD.', 409);
        }
        $reply = self::coinPayments($keys, '', $request, [
            'currency' => $keys['extra1'], 'invoiceId' => $ref, 'poNumber' => $ref,
            'items' => [['name' => $name, 'quantity' => ['value' => 1, 'type' => 'quantity'], 'amount' => $amount]],
            'amount' => ['total' => $amount, 'breakdown' => ['subtotal' => $amount]],
            'webhooks' => [['notificationsUrl' => $urls['hook'], 'notifications' => ['invoiceCompleted']]],
            'successUrl' => $urls['status'], 'cancelUrl' => $urls['cancel'],
        ]);

        return self::invoice($reply['invoices'][0] ?? [], 'id', 'checkoutLink');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $notice = self::jsonNotification($raw);
        $invoiceId = $notice['invoice']['id'] ?? '';
        if (($notice['type'] ?? '') !== 'InvoiceCompleted' || ! is_string($invoiceId) || ! $find($invoiceId)) {
            return [];
        }
        $invoice = self::coinPayments($keys, '/'.rawurlencode($invoiceId), $request);

        return ($invoice['status'] ?? '') === 'completed' && ($invoice['id'] ?? '') === $invoiceId
            ? self::signal($invoiceId, (string) ($invoice['invoiceId'] ?? ''),
                CheckoutService::cents((string) ($invoice['amount']['total'] ?? '')), (string) ($invoice['currency']['symbol'] ?? ''), $invoiceId)
            : [];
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
