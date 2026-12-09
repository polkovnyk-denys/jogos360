<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use Closure;
use SimpleXMLElement;

class FreedomPayGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $formHeader = 'Content-Type: application/x-www-form-urlencoded';
        $country = substr($provider, -2);
        $script = $country === 'kz' ? 'init_payment' : 'init_payment.php';
        $fields = [
            'pg_merchant_id' => $id, 'pg_amount' => $amount, 'pg_currency' => $currency, 'pg_salt' => bin2hex(random_bytes(8)),
            'pg_description' => $name, 'pg_order_id' => $ref, 'pg_result_url' => $urls['hook'],
            'pg_request_method' => 'POST', 'pg_success_url' => $urls['status'], 'pg_success_url_method' => 'GET',
            'pg_failure_url' => $urls['cancel'], 'pg_failure_url_method' => 'GET',
        ];
        $fields['pg_sig'] = self::freedomHash($script, $fields, $secret);
        $reply = $request("https://api.freedompay.{$country}/{$script}", [$formHeader], self::form($fields), 'POST', true);
        if (($reply['pg_status'] ?? '') !== 'ok' || ! hash_equals(self::freedomHash($script, $reply, $secret), $reply['pg_sig'] ?? '')) {
            throw new CheckoutError('FreedomPay не подтвердил создание счёта.', 502);
        }

        return self::invoice($reply, 'pg_payment_id', 'pg_redirect_url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $secret = $keys['secret'];
        $data = self::postFields($raw);
        $path = (string) parse_url($server['REQUEST_URI'] ?? $server['SCRIPT_NAME'] ?? '/bot.php', PHP_URL_PATH);
        $script = str_ends_with($path, '/') ? '' : basename($path);
        $signature = self::freedomHash($script, $query + $data, $secret);
        if (! hash_equals($signature, $data['pg_sig'] ?? '')) {
            self::invalid();
        }
        $fields = ['pg_status' => 'ok', 'pg_description' => 'Accepted', 'pg_salt' => $data['pg_salt'] ?? ''];
        $fields['pg_sig'] = self::freedomHash($script, $fields, $secret);
        $xml = new SimpleXMLElement('<response/>');
        foreach ($fields as $field => $value) {
            $xml->addChild($field, htmlspecialchars($value, ENT_XML1, 'UTF-8'));
        }
        $invoice = $data['pg_payment_id'] ?? '';

        return self::acknowledgment($xml->asXML(), 'application/xml')
            + (($data['pg_result'] ?? '') === '1' && ($data['pg_testing_mode'] ?? '0') === '0'
                ? self::signal($invoice, $data['pg_order_id'] ?? '', CheckoutService::cents($data['pg_amount'] ?? ''),
                    $data['pg_currency'] ?? '', $invoice) : []);
    }

    private static function freedomHash(string $script, array $data, string $secret): string
    {
        unset($data['pg_sig']);
        foreach ($data as $value) {
            if (! is_scalar($value)) {
                self::invalid();
            }
        }
        ksort($data, SORT_STRING);

        return md5(implode(';', [$script, ...array_values($data), $secret]));
    }
}
