<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class CryptoBotGateway extends Gateway
{
    public const FIAT = [
        'USD', 'EUR', 'RUB', 'UAH', 'KZT', 'BYN', 'KGS', 'BGN',
        'AZN', 'AMD', 'PLN', 'TJS', 'GEL', 'JPY', 'TRY', 'BRL',
        'CAD', 'MDL', 'CHF', 'UZS', 'CZK', 'GBP', 'IDR', 'KRW',
        'RON', 'THB',
    ];

    public const ASSETS = ['USDT', 'TON', 'BTC', 'ETH', 'LTC', 'BNB', 'USDC', 'SOL'];

    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $currency = (string) ($order['currency'] ?? 'USD');
        $body = [
            'amount' => CheckoutService::textAmount($order['cents']),
            'description' => $order['title'],
            'payload' => $order['reference'],
            'expires_in' => 3600,
        ];
        if (in_array($currency, self::ASSETS, true)) {
            $body['currency_type'] = 'crypto';
            $body['asset'] = $currency;
        } else {
            $body['currency_type'] = 'fiat';
            $body['fiat'] = $currency;
            $body['accepted_assets'] = ($order['accepted_assets'] ?? '') !== ''
                ? (string) $order['accepted_assets']
                : 'USDT,USDC,BTC,TON,ETH,LTC,BNB';
        }
        if (($urls['status'] ?? '') !== '') {
            $body['paid_btn_name'] = 'callback';
            $body['paid_btn_url'] = $urls['status'];
        }
        $gateway = $request('https://pay.crypt.bot/api/createInvoice', [
            'Crypto-Pay-API-Token: '.$keys['apiKey'], 'Content-Type: application/json',
        ], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $invoice = ($gateway['ok'] ?? false) === true ? ($gateway['result'] ?? []) : [];
        $gatewayId = isset($invoice['invoice_id']) ? (string) $invoice['invoice_id'] : '';
        $payUrl = $invoice['web_app_invoice_url'] ?? $invoice['bot_invoice_url'] ?? $invoice['pay_url'] ?? '';
        $botUrl = $invoice['bot_invoice_url'] ?? $payUrl;

        return ['id' => $gatewayId, 'url' => $payUrl, 'bot_url' => $botUrl];
    }

    public static function status(string $token, string $invoiceId, Closure $request): ?array
    {
        $reply = $request('https://pay.crypt.bot/api/getInvoices', [
            'Crypto-Pay-API-Token: '.$token, 'Content-Type: application/json',
        ], json_encode(['invoice_ids' => $invoiceId], JSON_THROW_ON_ERROR));
        $items = ($reply['ok'] ?? false) === true ? ($reply['result']['items'] ?? []) : [];
        $invoice = is_array($items) ? ($items[0] ?? null) : null;
        if (! is_array($invoice)) {
            return null;
        }

        return self::invoiceSignal($invoice);
    }

    public static function verify(string $raw, string $signature, array $keys): array
    {
        if (! hash_equals(hash_hmac('sha256', $raw, hash('sha256', $keys['apiKey'], true)), $signature)) {
            self::invalid();
        }

        return self::jsonNotification($raw);
    }

    public static function event(array $event): array
    {
        $invoice = $event['payload'] ?? [];
        if (($event['update_type'] ?? '') !== 'invoice_paid' || ! is_array($invoice)) {
            return [];
        }

        return self::invoiceSignal($invoice) ?? [];
    }

    private static function invoiceSignal(array $invoice): ?array
    {
        $status = (string) ($invoice['status'] ?? '');
        $payload = $invoice['payload'] ?? null;
        $amount = $invoice['amount'] ?? null;
        if (! is_string($payload) || ! is_string($amount)) {
            return null;
        }
        $cents = CheckoutService::cents($amount);
        if ($cents === null) {
            return null;
        }
        if ($status === 'expired') {
            return [
                'kind' => 'expired',
                'ref' => $payload,
                'gateway' => (string) ($invoice['invoice_id'] ?? ''),
                'payment' => null,
                'cents' => $cents,
            ];
        }
        if ($status !== 'paid') {
            return null;
        }
        $type = (string) ($invoice['currency_type'] ?? '');
        $currency = $type === 'fiat' ? (string) ($invoice['fiat'] ?? '') : (string) ($invoice['asset'] ?? '');
        if ($currency === '' || ($type === 'fiat' && empty($invoice['paid_asset']))) {
            return null;
        }

        return [
            'kind' => 'paid',
            'ref' => $payload,
            'gateway' => (string) ($invoice['invoice_id'] ?? ''),
            'payment' => null,
            'cents' => $cents,
            'currency' => $currency,
        ];
    }
}
