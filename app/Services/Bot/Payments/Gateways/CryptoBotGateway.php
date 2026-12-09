<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class CryptoBotGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $gateway = $request('https://pay.crypt.bot/api/createInvoice', [
            'Crypto-Pay-API-Token: '.$keys['apiKey'], 'Content-Type: application/json',
        ], json_encode([
            'currency_type' => 'fiat',
            'fiat' => 'USD',
            'accepted_assets' => 'USDT,USDC,BTC',
            'amount' => CheckoutService::textAmount($order['cents']),
            'description' => $order['title'],
            'payload' => $order['reference'],
            'expires_in' => 3600,
            'paid_btn_name' => 'callback',
            'paid_btn_url' => $urls['status'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $invoice = ($gateway['ok'] ?? false) === true ? ($gateway['result'] ?? []) : [];
        $gatewayId = isset($invoice['invoice_id']) ? (string) $invoice['invoice_id'] : '';
        $payUrl = $invoice['web_app_invoice_url'] ?? '';

        return ['id' => $gatewayId, 'url' => $payUrl];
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
        if (($event['update_type'] ?? '') !== 'invoice_paid' || ($invoice['status'] ?? '') !== 'paid'
            || ($invoice['currency_type'] ?? '') !== 'fiat' || ($invoice['fiat'] ?? '') !== 'USD'
            || ! in_array($invoice['paid_asset'] ?? '', ['USDT', 'USDC', 'BTC'], true)
            || ! is_string($invoice['payload'] ?? null) || ! is_string($invoice['amount'] ?? null)) {
            return [];
        }

        return ['kind' => 'paid', 'ref' => $invoice['payload'], 'gateway' => (string) ($invoice['invoice_id'] ?? ''),
            'payment' => null, 'cents' => CheckoutService::cents($invoice['amount'])];
    }
}
