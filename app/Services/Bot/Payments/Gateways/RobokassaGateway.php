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

    /** Build a direct Robokassa MD5 payment URL for in-bot tariff checkout. */
    public static function createPaymentUrl(string $provider, array $keys, array $order): array
    {
        $ref = (string) ($order['reference'] ?? '');
        $id = (string) ($keys['apiKey'] ?? '');
        $password1 = (string) ($keys['secret'] ?? '');
        if ($ref === '' || $id === '' || $password1 === '') {
            return ['id' => '', 'url' => ''];
        }
        $amount = CheckoutService::textAmount((int) $order['cents']);
        $gateway = (string) random_int(100000000, 2147483647);
        $country = $provider === 'robokassa_ru' ? 'ru' : 'kz';
        $signature = md5(implode(':', [$id, $amount, $gateway, $password1, 'Shp_order='.$ref]));
        $query = http_build_query([
            'MerchantLogin' => $id,
            'OutSum' => $amount,
            'InvId' => $gateway,
            'Description' => mb_substr((string) ($order['title'] ?? ''), 0, 100),
            'Encoding' => 'utf-8',
            'Shp_order' => $ref,
            'SignatureValue' => $signature,
        ], '', '&', PHP_QUERY_RFC3986);

        return ['id' => $gateway, 'url' => "https://auth.robokassa.{$country}/Merchant/Index.aspx?{$query}"];
    }

    /** Verify a Robokassa Result URL callback (MD5 or SHA-256) and build the required OK{InvId} acknowledgment. */
    public static function verifyCallback(array $keys, string $raw): array
    {
        $data = self::postFields($raw);
        $amount = (string) ($data['OutSum'] ?? '');
        $invoice = (string) ($data['InvId'] ?? '');
        $ref = (string) ($data['Shp_order'] ?? '');
        $password2 = (string) ($keys['extra1'] ?? '');
        $received = strtolower((string) ($data['SignatureValue'] ?? ''));
        $base = implode(':', [$amount, $invoice, $password2, 'Shp_order='.$ref]);
        $validMd5 = hash_equals(md5($base), $received);
        $validSha256 = hash_equals(hash('sha256', $base), $received);
        if (! ctype_digit($invoice) || $password2 === '' || (! $validMd5 && ! $validSha256)) {
            self::invalid();
        }

        return ['event' => $data] + self::acknowledgment('OK'.$invoice);
    }

    /** Normalize a verified Robokassa callback payload into an in-bot order signal. */
    public static function event(string $provider, array $data): array
    {
        $amount = (string) ($data['OutSum'] ?? '');
        $invoice = (string) ($data['InvId'] ?? '');
        $ref = (string) ($data['Shp_order'] ?? '');
        $cents = CheckoutService::cents($amount);
        if ($ref === '' || $invoice === '' || $cents === null) {
            return [];
        }

        return [
            'kind' => 'paid',
            'ref' => $ref,
            'gateway' => $invoice,
            'payment' => $invoice,
            'cents' => $cents,
            'currency' => PaymentGateways::CURRENCIES[$provider] ?? 'KZT',
        ];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $verified = self::verifyCallback($keys, $raw);
        $ack = ['ack' => $verified['ack'], 'type' => $verified['type']];
        $signal = self::event($provider, $verified['event']);

        return $ack + ($signal !== []
            ? self::signal($signal['gateway'], $signal['ref'], $signal['cents'], $signal['currency'], $signal['payment'])
            : []);
    }
}
