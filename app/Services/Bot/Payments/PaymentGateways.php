<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments;

use Closure;
use SimpleXMLElement;

final class PaymentGateways
{
    public const NAMES = [
        'yoomoney' => 'ЮMoney', 'yookassa' => 'ЮKassa', 'robokassa_ru' => 'Robokassa RU',
        'robokassa_kz' => 'Robokassa KZ', 'paypal' => 'PayPal', 'tbank' => 'Т-Банк',
        'wayforpay' => 'WayForPay', 'cloudpayments' => 'CloudPayments', 'paykeeper' => 'PayKeeper',
        'freedompay_kz' => 'FreedomPay KZ', 'freedompay_uz' => 'FreedomPay UZ', 'freedompay_kg' => 'FreedomPay KG',
        'cryptocom' => 'Crypto.com Pay', 'bepaid' => 'BePaid', 'modulbank' => 'Модульбанк',
        'p24' => 'Przelewy24', 'paytr' => 'PayTR', 'iyzico' => 'iyzico', 'coinpayments' => 'CoinPayments', 'cryptomus' => 'Cryptomus', 'webpay' => 'WebPay',
        'prodamus' => 'Prodamus RU', 'tochka' => 'Точка', 'manual' => 'Полуавтоматический платёж',
        'lemon' => 'Lemon Squeezy', 'polar' => 'Polar', 'dodo' => 'Dodo Payments', 'paddle' => 'Paddle',
        'revenuecat' => 'RevenueCat Billing', 'superwall' => 'Superwall · Stripe',
        'test' => 'Без оплаты (для тестов)',
    ];

    public const CRYPTO = ['crypto', 'cryptocom', 'coinpayments', 'cryptomus'];

    public const CURRENCIES = [
        'yoomoney' => 'RUB', 'yookassa' => 'RUB', 'robokassa_ru' => 'RUB', 'robokassa_kz' => 'KZT',
        'tbank' => 'RUB', 'wayforpay' => 'UAH', 'cloudpayments' => 'RUB', 'paykeeper' => 'RUB',
        'freedompay_kz' => 'KZT', 'freedompay_uz' => 'UZS', 'freedompay_kg' => 'KGS', 'bepaid' => 'BYN',
        'modulbank' => 'RUB', 'p24' => 'PLN', 'paytr' => 'TRY', 'iyzico' => 'TRY', 'webpay' => 'BYN',
        'prodamus' => 'RUB', 'tochka' => 'RUB', 'manual' => 'RUB',
    ];

    public const CREDENTIALS = [
        'yoomoney' => ['Номер кошелька', 'Секрет HTTP-уведомлений'],
        'yookassa' => ['Shop ID', 'Боевой секретный ключ'],
        'robokassa_ru' => ['MerchantLogin', 'Боевой пароль №1', 'Боевой пароль №2'],
        'robokassa_kz' => ['MerchantLogin', 'Боевой пароль №1', 'Боевой пароль №2'],
        'paypal' => ['Live Client ID', 'Live Client Secret'],
        'tbank' => ['TerminalKey', 'Пароль терминала'],
        'wayforpay' => ['Merchant Account', 'Secret Key'],
        'cloudpayments' => ['Public ID', 'API Secret'],
        'paykeeper' => ['Адрес формы https://ВАШ_СЕРВЕР.server.paykeeper.ru/create/', 'Секрет оповещений'],
        'freedompay_kz' => ['Merchant ID', 'Secret Key'],
        'freedompay_uz' => ['Merchant ID', 'Secret Key'],
        'freedompay_kg' => ['Merchant ID', 'Secret Key'],
        'cryptocom' => ['Боевой секретный ключ', 'Секрет уведомлений'],
        'bepaid' => ['Shop ID', 'Секрет магазина'],
        'modulbank' => ['Идентификатор магазина', 'Секретный ключ'],
        'p24' => ['Merchant ID', 'REST API Key', 'CRC Key', 'POS ID (если отличается от Merchant ID)'],
        'paytr' => ['Merchant ID', 'Merchant Key', 'Merchant Salt'],
        'iyzico' => ['API Key', 'Secret Key'],
        'coinpayments' => ['Integration Client ID', 'Integration Client Secret', 'Currency ID доллара США (USD)'],
        'cryptomus' => ['Merchant ID', 'Payment API Key'],
        'webpay' => ['Store ID', 'Secret Key формы WEBPAY'],
        'prodamus' => ['Адрес страницы https://ВАША_ФОРМА.payform.ru/', 'Секретный ключ страницы'],
        'tochka' => ['Код клиента customerCode', 'Идентификатор торговой точки merchantId'],
        'manual' => ['Реквизиты и инструкция покупателю в одной строке'],
        'lemon' => ['Боевой API Key', 'Секрет вебхука', 'Store ID'],
        'polar' => ['Боевой Organization Access Token с правами checkouts:write и products:read', 'Секрет вебхука'],
        'dodo' => ['Боевой API Key', 'Signing Key вебхука'],
        'paddle' => ['Боевой API Key с разрешением transaction.write', 'Endpoint Secret вебхука'],
        'revenuecat' => ['Secret API Key v2 с правом customer_information:purchases:read',
            'Токен из настройки Authorization вебхука (без слова Bearer, минимум 32 символа)', 'Project ID'],
        'superwall' => ['Боевой Stripe API Key с доступом к Prices и Checkout Sessions', 'Signing Secret вебхука Stripe'],
    ];

    public const CATALOG = [
        'lemon' => 'Variant ID из Lemon Squeezy',
        'polar' => 'Product ID из Polar',
        'dodo' => 'Product ID из Dodo Payments',
        'paddle' => 'Product ID из Paddle',
        'revenuecat' => 'Production Purchase Link RevenueCat и Product Identifier через пробел',
        'superwall' => 'ссылку на веб-пейволл Superwall и Stripe Price ID через пробел',
    ];

    public const BUYER_EMAIL_MAX_LENGTH = 100;

    public const BUYER_FIELDS = [
        'p24' => ['email'],
        'paytr' => ['email', 'name', 'surname', 'phone', 'address'],
        'iyzico' => ['email', 'name', 'surname', 'phone', 'address', 'city', 'country', 'identity'],
    ];

    private const GATEWAYS = [
        'stripe' => Gateways\StripeGateway::class,
        'crypto' => Gateways\CryptoBotGateway::class,
        'yoomoney' => Gateways\YooMoneyGateway::class,
        'yookassa' => Gateways\YooKassaGateway::class,
        'paypal' => Gateways\PayPalGateway::class,
        'tbank' => Gateways\TBankGateway::class,
        'wayforpay' => Gateways\WayForPayGateway::class,
        'cloudpayments' => Gateways\CloudPaymentsGateway::class,
        'paykeeper' => Gateways\PayKeeperGateway::class,
        'bepaid' => Gateways\BePaidGateway::class,
        'modulbank' => Gateways\ModulbankGateway::class,
        'p24' => Gateways\Przelewy24Gateway::class,
        'paytr' => Gateways\PayTRGateway::class,
        'iyzico' => Gateways\IyzicoGateway::class,
        'cryptocom' => Gateways\CryptoComGateway::class,
        'coinpayments' => Gateways\CoinPaymentsGateway::class,
        'cryptomus' => Gateways\CryptomusGateway::class,
        'webpay' => Gateways\WebPayGateway::class,
        'prodamus' => Gateways\ProdamusGateway::class,
        'tochka' => Gateways\TochkaGateway::class,
        'manual' => Gateways\ManualTransferGateway::class,
        'test' => Gateways\TestGateway::class,
        'lemon' => Gateways\LemonSqueezyGateway::class,
        'polar' => Gateways\PolarGateway::class,
        'dodo' => Gateways\DodoPaymentsGateway::class,
        'paddle' => Gateways\PaddleGateway::class,
        'revenuecat' => Gateways\RevenueCatGateway::class,
        'superwall' => Gateways\SuperwallGateway::class,
        'robokassa_ru' => Gateways\RobokassaRuGateway::class,
        'robokassa_kz' => Gateways\RobokassaKzGateway::class,
        'freedompay_kz' => Gateways\FreedomPayKzGateway::class,
        'freedompay_uz' => Gateways\FreedomPayUzGateway::class,
        'freedompay_kg' => Gateways\FreedomPayKgGateway::class,
    ];

    public static function validProduct(string $provider, string $value): bool
    {
        $pattern = match ($provider) {
            'lemon' => '/^[1-9][0-9]{0,14}$/D',
            'polar' => '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',
            'dodo' => '/^pdt_[a-zA-Z0-9]{6,64}$/D',
            'paddle' => '/^pro_[a-z0-9]{26}$/D',
            'revenuecat' => '~^https://pay\.rev\.cat/[a-zA-Z0-9_-]{4,180}/? [A-Za-z0-9_.:-]{1,128}$~D',
            'superwall' => '~^https://[a-zA-Z0-9-]+\.superwall\.app/[a-zA-Z0-9_/-]{1,180} price_[a-zA-Z0-9]{6,128}$~D',
            default => null,
        };

        return $pattern !== null && preg_match($pattern, $value) === 1;
    }

    public static function readXml(string $raw): array
    {
        if (stripos($raw, '<!DOCTYPE') !== false) {
            throw new CheckoutError('Недопустимый XML.', 400);
        }
        $xml = @simplexml_load_string($raw, options: LIBXML_NONET);
        if (! $xml) {
            throw new CheckoutError('Провайдер вернул некорректный XML.', 502);
        }

        return self::xmlFields($xml);
    }

    private static function xmlFields(SimpleXMLElement $xml): array
    {
        $values = [];
        foreach ($xml->children() as $name => $value) {
            $values[$name] = $value->count() ? self::xmlFields($value) : (string) $value;
        }

        return $values;
    }

    public static function buyerDetails(string $provider, array $input): array
    {
        $buyer = [];
        foreach (self::BUYER_FIELDS[$provider] ?? [] as $field) {
            $value = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
            $valid = match ($field) {
                'email' => strlen($value) <= self::BUYER_EMAIL_MAX_LENGTH && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                'phone' => preg_match('/^\+?[0-9 ()-]{7,20}$/D', $value),
                'identity' => preg_match('/^[0-9]{6,20}$/D', $value),
                default => $value !== '' && mb_strlen($value) <= 180,
            };
            if (! $valid) {
                throw CheckoutError::buyer('buyer_details_invalid', 400);
            }
            $buyer[$field] = $value;
        }

        return $buyer;
    }

    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $gateway = self::GATEWAYS[$provider] ?? throw new CheckoutError('Способ оплаты недоступен.', 404);

        return $gateway::create($provider, $keys, $order, $request, $urls, $buyer);
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $gateway = self::GATEWAYS[$provider] ?? throw new CheckoutError('Неизвестное платёжное уведомление.', 404);

        return $gateway::callback($provider, $keys, $raw, $server, $query, $request, $find);
    }
}
