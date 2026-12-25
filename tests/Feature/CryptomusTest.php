<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\Gateways\CryptomusGateway;
use App\Services\Bot\Payments\PaymentGateways;
use App\Services\Bot\Platform\SupportKnowledgeBase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CryptomusTest extends TestCase
{
    use RefreshDatabase;

    private string $merchantId = '11111111-2222-3333-4444-555555555555';

    private string $apiKey = 'test_cryptomus_payment_api_key_123456';

    public function test_cryptomus_is_registered_in_payment_gateways_and_ai_kb(): void
    {
        $this->assertArrayHasKey('cryptomus', PaymentGateways::NAMES);
        $this->assertContains('cryptomus', PaymentGateways::CRYPTO);
        $this->assertSame(['Merchant ID', 'Payment API Key'], PaymentGateways::CREDENTIALS['cryptomus']);

        $kb = SupportKnowledgeBase::compose('как подключить Cryptomus');
        $this->assertStringContainsString('Cryptomus', $kb);
        $this->assertStringContainsString('Payment API Key', $kb);
    }

    public function test_credential_validation_uses_signed_read_only_services_call(): void
    {
        $invalidUuid = CryptomusGateway::validateCredentials(
            ['apiKey' => 'not-a-uuid', 'secret' => $this->apiKey],
            fn () => $this->fail('Should not call API for invalid UUID'),
        );
        $this->assertFalse($invalidUuid['ok']);
        $this->assertSame('invalid_merchant_id', $invalidUuid['error']);

        $captured = null;
        $ok = CryptomusGateway::validateCredentials(
            ['apiKey' => $this->merchantId, 'secret' => $this->apiKey],
            function (string $url, array $headers, string $body, string $method) use (&$captured): array {
                $captured = compact('url', 'headers', 'body', 'method');

                return [
                    'state' => 0,
                    'result' => [
                        ['currency' => 'USDT', 'network' => 'TRC20', 'is_available' => true],
                        ['currency' => 'BTC', 'network' => 'BTC', 'is_available' => true],
                    ],
                ];
            },
        );
        $this->assertTrue($ok['ok']);
        $this->assertSame('https://api.cryptomus.com/v1/payment/services', $captured['url']);
        $this->assertSame('POST', $captured['method']);
        $this->assertSame($this->merchantId, $captured['headers']['merchant']);
        $this->assertSame(CryptomusGateway::signBody('', $this->apiKey), $captured['headers']['sign']);

        $currencies = CryptomusGateway::getSupportedCurrencies(
            ['apiKey' => $this->merchantId, 'secret' => $this->apiKey],
            fn () => ['state' => 0, 'result' => [['currency' => 'USDT', 'network' => 'TRC20']]],
        );
        $this->assertSame(['USDT'], $currencies);

        $networks = CryptomusGateway::getSupportedNetworks(
            ['apiKey' => $this->merchantId, 'secret' => $this->apiKey],
            fn () => ['state' => 0, 'result' => [['currency' => 'USDT', 'network' => 'TRC20']]],
        );
        $this->assertSame(['TRC20'], $networks);

        $apiError = CryptomusGateway::validateCredentials(
            ['apiKey' => $this->merchantId, 'secret' => 'wrong_payment_api_key_999999'],
            fn () => throw new CheckoutError('Invalid signature', 401),
        );
        $this->assertFalse($apiError['ok']);
        $this->assertSame('Invalid signature', $apiError['error']);
    }

    public function test_create_payment_signs_exact_json_body(): void
    {
        $captured = null;
        $invoice = CryptomusGateway::createInvoice(
            ['apiKey' => $this->merchantId, 'secret' => $this->apiKey],
            ['cents' => 2900, 'currency' => 'USD', 'reference' => 'cm_order_1'],
            function (string $url, array $headers, string $body, string $method) use (&$captured): array {
                $captured = compact('url', 'headers', 'body', 'method');

                return [
                    'state' => 0,
                    'result' => [
                        'uuid' => 'inv-uuid-123',
                        'url' => 'https://pay.cryptomus.com/pay/inv-uuid-123',
                        'status' => 'check',
                    ],
                ];
            },
            'https://bot.test/api/bot/webhooks/cryptomus/10',
            'https://t.me/testbot',
            'https://t.me/testbot',
        );

        $this->assertSame('inv-uuid-123', $invoice['id']);
        $this->assertSame('https://pay.cryptomus.com/pay/inv-uuid-123', $invoice['url']);
        $this->assertSame('https://api.cryptomus.com/v1/payment', $captured['url']);
        $this->assertSame(CryptomusGateway::signBody($captured['body'], $this->apiKey), $captured['headers']['sign']);

        $decoded = json_decode($captured['body'], true);
        $this->assertSame('29.00', $decoded['amount']);
        $this->assertSame('USD', $decoded['currency']);
        $this->assertSame('cm_order_1', $decoded['order_id']);
        $this->assertSame(3600, $decoded['lifetime']);
    }

    public function test_webhook_signature_verification_and_status_mapping(): void
    {
        $payload = [
            'type' => 'payment',
            'uuid' => 'inv-uuid-123',
            'order_id' => 'cm_order_1',
            'amount' => '29.00',
            'currency' => 'USD',
            'payment_amount' => '29.05',
            'payer_currency' => 'USDT',
            'network' => 'TRC20',
            'txid' => '0xabc',
            'status' => 'paid',
        ];
        $sign = CryptomusGateway::signBody(json_encode($payload, JSON_UNESCAPED_UNICODE), $this->apiKey);
        $rawValid = json_encode([...$payload, 'sign' => $sign], JSON_UNESCAPED_UNICODE);
        $rawInvalid = json_encode([...$payload, 'sign' => 'bad_signature'], JSON_UNESCAPED_UNICODE);

        $this->assertTrue(CryptomusGateway::verifyWebhookSignature($rawValid, $this->apiKey));
        $this->assertFalse(CryptomusGateway::verifyWebhookSignature($rawInvalid, $this->apiKey));
        $this->assertFalse(CryptomusGateway::verifyWebhookSignature($rawValid, 'different_project_key'));

        $order = ['reference' => 'cm_order_1', 'gateway_id' => 'inv-uuid-123', 'amount' => 2900, 'currency' => 'USD'];
        $paidSignal = CryptomusGateway::normalizePayload($payload, $order);
        $this->assertSame('paid', $paidSignal['kind']);
        $this->assertSame(2900, $paidSignal['cents']);
        $this->assertSame('TRC20', $paidSignal['network']);

        // Partial payment MUST NOT grant access
        $partial = CryptomusGateway::normalizePayload([...$payload, 'status' => 'wrong_amount'], $order);
        $this->assertSame('partial', $partial['kind']);

        // Expired / cancelled / failed
        $this->assertSame('expired', CryptomusGateway::normalizePayload([...$payload, 'status' => 'cancel'], $order)['kind']);
        $this->assertSame('expired', CryptomusGateway::normalizePayload([...$payload, 'status' => 'fail'], $order)['kind']);
        $this->assertSame('expired', CryptomusGateway::normalizePayload([...$payload, 'status' => 'system_fail'], $order)['kind']);

        // Overpaid is final success
        $this->assertSame('paid', CryptomusGateway::normalizePayload([...$payload, 'status' => 'paid_over'], $order)['kind']);

        // Pending returns null
        $this->assertNull(CryptomusGateway::normalizePayload([...$payload, 'status' => 'check'], $order));

        // Amount / currency / order_id mismatch returns null
        $this->assertNull(CryptomusGateway::normalizePayload([...$payload, 'amount' => '10.00'], $order));
        $this->assertNull(CryptomusGateway::normalizePayload([...$payload, 'currency' => 'EUR'], $order));
        $this->assertNull(CryptomusGateway::normalizePayload([...$payload, 'order_id' => 'other_order'], $order));
    }
}
