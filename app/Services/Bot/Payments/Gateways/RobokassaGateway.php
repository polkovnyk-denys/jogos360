<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Payments\PaymentGateways;
use Closure;

class RobokassaGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $gateway = (string) random_int(100000000, 2147483647);
        $country = $provider === 'robokassa_ru' ? 'ru' : 'kz';
        $signature = hash('sha256', implode(':', [$id, $amount, $gateway, $urls['status'], 'GET', $secret, 'Shp_order='.$ref]));

        return ['id' => $gateway, 'url' => "https://auth.robokassa.{$country}/Merchant/Payment/Index", 'fields' => [
            'MerchantLogin' => $id, 'OutSum' => $amount, 'InvId' => $gateway,
            'Description' => $name, 'Encoding' => 'utf-8', 'Shp_order' => $ref,
            'SuccessUrl2' => $urls['status'], 'SuccessUrl2Method' => 'GET', 'SignatureValue' => $signature,
        ]];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $data = self::postFields($raw);
        $amount = $data['OutSum'] ?? '';
        $invoice = $data['InvId'] ?? '';
        $ref = $data['Shp_order'] ?? '';
        $signature = hash('sha256', implode(':', [$amount, $invoice, $keys['extra1'], 'Shp_order='.$ref]));
        if (! ctype_digit($invoice) || ! hash_equals($signature, strtolower($data['SignatureValue'] ?? ''))) {
            self::invalid();
        }

        return self::acknowledgment('OK'.$invoice) + self::signal($invoice, $ref, CheckoutService::cents($amount),
            PaymentGateways::CURRENCIES[$provider], $invoice);
    }
}
