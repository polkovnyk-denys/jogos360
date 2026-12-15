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

    /** Create an in-bot FreedomPay payment without throwing CheckoutError on API failures. */
    public static function createPayment(
        string $provider,
        array $keys,
        array $order,
        Closure $request,
        string $hookUrl,
        string $returnUrl,
    ): array {
        try {
            return self::create($provider, $keys, $order, $request, [
                'hook' => $hookUrl,
                'status' => $returnUrl,
                'cancel' => $returnUrl,
            ], []);
        } catch (CheckoutError) {
            return ['id' => '', 'url' => ''];
        }
    }

    /** Poll FreedomPay payment status via get_status3.php and verify response signature. */
    public static function paymentStatus(string $provider, array $keys, array $order, Closure $request): ?array
    {
        $country = substr($provider, -2);
        $script = 'get_status3.php';
        $fields = [
            'pg_merchant_id' => (string) ($keys['apiKey'] ?? ''),
            'pg_order_id' => (string) ($order['reference'] ?? ''),
            'pg_salt' => bin2hex(random_bytes(8)),
        ];
        if (! empty($order['gateway_id'])) {
            $fields['pg_payment_id'] = (string) $order['gateway_id'];
        }
        $secret = (string) ($keys['secret'] ?? '');
        $fields['pg_sig'] = self::freedomHash($script, $fields, $secret);
        $reply = $request(
            "https://api.freedompay.{$country}/{$script}",
            ['Content-Type: application/x-www-form-urlencoded'],
            self::form($fields),
            'POST',
            true,
        );
        if (! is_array($reply) || $reply === [] || ($reply['pg_status'] ?? '') !== 'ok') {
            return null;
        }
        if (! hash_equals(self::freedomHash($script, $reply, $secret), (string) ($reply['pg_sig'] ?? ''))) {
            return null;
        }
        $status = strtolower((string) ($reply['pg_payment_status'] ?? $reply['pg_transaction_status'] ?? ''));
        $ref = (string) ($order['reference'] ?? '');
        $paymentId = (string) ($reply['pg_payment_id'] ?? $order['gateway_id'] ?? '');
        $cents = CheckoutService::cents((string) ($reply['pg_amount'] ?? '')) ?? (int) ($order['amount'] ?? 0);
        $currency = strtoupper((string) ($reply['pg_currency'] ?? $order['currency'] ?? ''));
        if (in_array($status, ['ok', 'success', 'paid'], true) && ($reply['pg_testing_mode'] ?? '0') === '0') {
            return [
                'kind' => 'paid',
                'ref' => $ref,
                'gateway' => $paymentId,
                'payment' => $paymentId,
                'cents' => $cents,
                'currency' => $currency,
            ];
        }
        if (in_array($status, ['revoked', 'refunded'], true)) {
            return [
                'kind' => 'refunded',
                'ref' => $ref,
                'gateway' => $paymentId,
                'payment' => $paymentId,
                'cents' => $cents,
                'currency' => $currency,
            ];
        }
        if (in_array($status, ['expired', 'error', 'failed', 'rejected'], true)) {
            return ['kind' => 'expired', 'ref' => $ref, 'gateway' => $paymentId];
        }

        return null;
    }

    /** Verify a FreedomPay form callback and build the required signed XML acknowledgment. */
    public static function verifyCallback(array $keys, string $raw, array $server, array $query): array
    {
        $secret = (string) ($keys['secret'] ?? '');
        $data = self::postFields($raw);
        $path = (string) parse_url($server['REQUEST_URI'] ?? $server['SCRIPT_NAME'] ?? '/bot.php', PHP_URL_PATH);
        $script = str_ends_with($path, '/') ? '' : basename($path);
        $signature = self::freedomHash($script, $query + $data, $secret);
        if (! hash_equals($signature, (string) ($data['pg_sig'] ?? ''))) {
            self::invalid();
        }
        $fields = ['pg_status' => 'ok', 'pg_description' => 'Accepted', 'pg_salt' => (string) ($data['pg_salt'] ?? '')];
        $fields['pg_sig'] = self::freedomHash($script, $fields, $secret);
        $xml = new SimpleXMLElement('<response/>');
        foreach ($fields as $field => $value) {
            $xml->addChild($field, htmlspecialchars($value, ENT_XML1, 'UTF-8'));
        }

        return ['event' => $data] + self::acknowledgment((string) $xml->asXML(), 'application/xml');
    }

    /** Normalize a verified FreedomPay callback payload into an in-bot order signal. */
    public static function event(array $data): array
    {
        $ref = (string) ($data['pg_order_id'] ?? '');
        $invoice = (string) ($data['pg_payment_id'] ?? '');
        if ($ref === '') {
            return [];
        }
        $cents = CheckoutService::cents((string) ($data['pg_amount'] ?? ''));
        $currency = strtoupper((string) ($data['pg_currency'] ?? ''));
        if (($data['pg_result'] ?? '') === '1' && ($data['pg_testing_mode'] ?? '0') === '0' && $cents !== null && $currency !== '') {
            return [
                'kind' => 'paid',
                'ref' => $ref,
                'gateway' => $invoice,
                'payment' => $invoice,
                'cents' => $cents,
                'currency' => $currency,
            ];
        }
        if (($data['pg_result'] ?? '') === '0' && ($data['pg_testing_mode'] ?? '0') === '0') {
            return ['kind' => 'expired', 'ref' => $ref, 'gateway' => $invoice];
        }

        return [];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $verified = self::verifyCallback($keys, $raw, $server, $query);
        $data = $verified['event'];
        $ack = ['ack' => $verified['ack'], 'type' => $verified['type']];
        $signal = self::event($data);
        if (($signal['kind'] ?? '') === 'paid') {
            return $ack + self::signal($signal['gateway'], $signal['ref'], $signal['cents'], $signal['currency'], $signal['payment']);
        }

        return $ack;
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
