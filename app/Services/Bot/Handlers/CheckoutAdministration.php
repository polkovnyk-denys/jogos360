<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\CurrencyConverter;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Payments\Gateways\CoinPaymentsGateway;
use App\Services\Bot\Payments\Gateways\CryptoBotGateway;
use App\Services\Bot\Payments\Gateways\CryptomusGateway;
use App\Services\Bot\Payments\Gateways\FreedomPayKgGateway;
use App\Services\Bot\Payments\Gateways\FreedomPayKzGateway;
use App\Services\Bot\Payments\Gateways\FreedomPayUzGateway;
use App\Services\Bot\Payments\Gateways\PayPalGateway;
use App\Services\Bot\Payments\Gateways\RobokassaKzGateway;
use App\Services\Bot\Payments\Gateways\StripeGateway;
use App\Services\Bot\Payments\Gateways\WayForPayGateway;
use App\Services\Bot\Payments\Gateways\YooMoneyGateway;
use App\Services\Bot\Payments\PaymentGateways;
use App\Services\Bot\Telegram\TelegramApi;
use App\Services\Bot\Telegram\TelegramError;
use Closure;
use Illuminate\Support\Facades\Http;
use PDO;
use RuntimeException;
use Throwable;

trait CheckoutAdministration
{
    private const MANUAL_CURRENCIES = [
        'USD', 'EUR', 'UAH', 'KZT',
        'BYN', 'KGS', 'BGN', 'AZN',
        'AMD', 'PLN', 'TJS', 'GEL',
        'JPY', 'TRY', 'RUB', 'BRL',
        'CAD', 'MDL', 'CHF', 'UZS',
        'CZK', 'GBP', 'IDR', 'KRW',
        'RON', 'THB', 'BTC', 'ETH',
        'USDC', 'LTC', 'DAI', 'BCH',
        'USDT', 'XRP', 'BNB', 'ADA',
        'CRO', 'DOGE', 'TON', 'BUSD',
        'SOL', 'BLKSWN', 'XTR',
    ];

    private const CRYPTO_CURRENCIES = [
        ...CryptoBotGateway::FIAT,
        ...CryptoBotGateway::ASSETS,
    ];

    private const COINPAYMENTS_CURRENCIES = CoinPaymentsGateway::CURRENCIES;

    private const CRYPTOMUS_CURRENCIES = CryptomusGateway::CURRENCIES;

    private const STRIPE_CURRENCIES = StripeGateway::CURRENCIES;

    private const WAYFORPAY_CURRENCIES = WayForPayGateway::CURRENCIES;

    private const PAYPAL_CURRENCIES = PayPalGateway::CURRENCIES;

    private const FREEDOMPAY_KZ_CURRENCIES = FreedomPayKzGateway::CURRENCIES;

    private const FREEDOMPAY_KG_CURRENCIES = FreedomPayKgGateway::CURRENCIES;

    private const FREEDOMPAY_UZ_CURRENCIES = FreedomPayUzGateway::CURRENCIES;

    private const YOOMONEY_CURRENCIES = YooMoneyGateway::CURRENCIES;

    private const ROBOKASSA_KZ_CURRENCIES = RobokassaKzGateway::CURRENCIES;

    private const PAYMENT_SYSTEM_TYPES = [
        'stars' => [
            'name' => 'Telegram Stars',
            'default_title' => 'Telegram Stars ⭐',
            'default_currency' => 'XTR',
            'currencies' => ['XTR'],
        ],
        'manual' => [
            'name' => 'Manual Pay',
            'default_title' => 'Manual Pay',
            'default_currency' => 'USD',
            'currencies' => self::MANUAL_CURRENCIES,
        ],
        'crypto' => [
            'name' => 'CryptoBot',
            'default_title' => 'CryptoBot',
            'default_currency' => 'USD',
            'currencies' => self::CRYPTO_CURRENCIES,
        ],
        'coinpayments' => [
            'name' => 'CoinPayments',
            'default_title' => 'CoinPayments',
            'default_currency' => 'USD',
            'currencies' => self::COINPAYMENTS_CURRENCIES,
        ],
        'cryptomus' => [
            'name' => 'Cryptomus',
            'default_title' => 'Cryptomus',
            'default_currency' => 'USD',
            'currencies' => self::CRYPTOMUS_CURRENCIES,
        ],
        'stripe' => [
            'name' => 'Stripe',
            'default_title' => 'Stripe',
            'default_currency' => 'USD',
            'currencies' => self::STRIPE_CURRENCIES,
        ],
        'wayforpay' => [
            'name' => 'WayForPay',
            'default_title' => 'WayForPay',
            'default_currency' => 'UAH',
            'currencies' => self::WAYFORPAY_CURRENCIES,
        ],
        'paypal' => [
            'name' => 'PayPal',
            'default_title' => 'PayPal',
            'default_currency' => 'USD',
            'currencies' => self::PAYPAL_CURRENCIES,
        ],
        'freedompay_kz' => [
            'name' => 'FreedomPay KZ',
            'default_title' => 'FreedomPay KZ',
            'default_currency' => 'KZT',
            'currencies' => self::FREEDOMPAY_KZ_CURRENCIES,
        ],
        'freedompay_kg' => [
            'name' => 'FreedomPay KG',
            'default_title' => 'FreedomPay KG',
            'default_currency' => 'KGS',
            'currencies' => self::FREEDOMPAY_KG_CURRENCIES,
        ],
        'freedompay_uz' => [
            'name' => 'FreedomPay UZ',
            'default_title' => 'FreedomPay UZ',
            'default_currency' => 'UZS',
            'currencies' => self::FREEDOMPAY_UZ_CURRENCIES,
        ],
        'yoomoney' => [
            'name' => 'ЮMoney',
            'default_title' => 'ЮMoney',
            'default_currency' => 'RUB',
            'currencies' => self::YOOMONEY_CURRENCIES,
        ],
        'robokassa_kz' => [
            'name' => 'Robokassa KZ',
            'default_title' => 'Robokassa KZ',
            'default_currency' => 'KZT',
            'currencies' => self::ROBOKASSA_KZ_CURRENCIES,
        ],
    ];

    private function isTestPaymentEnabled(): bool
    {
        return $this->checkout !== null && (bool) ($this->checkout->providers()['test'] ?? false);
    }

    private function paymentSystemCurrencyLabel(string $currency): string
    {
        return match ($currency) {
            'XTR' => '⭐ XTR',
            'FREE' => '🎁 FREE',
            'USD' => '🇺🇸 USD',
            'EUR' => '🇪🇺 EUR',
            'UAH' => '🇺🇦 UAH',
            'KZT' => '🇰🇿 KZT',
            'BYN' => '🇧🇾 BYN',
            'KGS' => '🇰🇬 KGS',
            'BGN' => '🇧🇬 BGN',
            'AZN' => '🇦🇿 AZN',
            'AMD' => '🇦🇲 AMD',
            'PLN' => '🇵🇱 PLN',
            'TJS' => '🇹🇯 TJS',
            'GEL' => '🇬🇪 GEL',
            'JPY' => '🇯🇵 JPY',
            'TRY' => '🇹🇷 TRY',
            'BRL' => '🇧🇷 BRL',
            'CAD' => '🇨🇦 CAD',
            'MDL' => '🇲🇩 MDL',
            'CHF' => '🇨🇭 CHF',
            'UZS' => '🇺🇿 UZS',
            'CZK' => '🇨🇿 CZK',
            'GBP' => '🇬🇧 GBP',
            'IDR' => '🇮🇩 IDR',
            'KRW' => '🇰🇷 KRW',
            'RON' => '🇷🇴 RON',
            'THB' => '🇹🇭 THB',
            'AUD' => '🇦🇺 AUD',
            'DKK' => '🇩🇰 DKK',
            'HKD' => '🇭🇰 HKD',
            'ILS' => '🇮🇱 ILS',
            'INR' => '🇮🇳 INR',
            'MXN' => '🇲🇽 MXN',
            'NOK' => '🇳🇴 NOK',
            'NZD' => '🇳🇿 NZD',
            'SEK' => '🇸🇪 SEK',
            'SGD' => '🇸🇬 SGD',
            default => $currency,
        };
    }

    private function paymentSystems(): array
    {
        return $this->query('SELECT * FROM {{read:payment_systems}} ORDER BY id')->fetchAll();
    }

    private function paymentSystemById(int $id): ?array
    {
        return $this->row('SELECT * FROM {{read:payment_systems}} WHERE id = ?', [$id]);
    }

    private function paymentSystemCurrencies(array $system): array
    {
        $decoded = json_decode((string) ($system['currencies'] ?? '[]'), true);
        if (! is_array($decoded)) {
            return [];
        }

        return array_values(array_unique(array_filter($decoded, 'is_string')));
    }

    private function hasActivePaymentSystem(string $provider, ?string $currency = null): bool
    {
        $rows = $this->query('SELECT currencies FROM {{read:payment_systems}} WHERE provider = ?', [$provider])->fetchAll();
        foreach ($rows as $row) {
            $currencies = $this->paymentSystemCurrencies($row);
            if ($currencies === []) {
                continue;
            }
            if ($currency === null || in_array($currency, $currencies, true)) {
                return true;
            }
        }

        return false;
    }

    private function updatePaymentSystemCurrencies(int $id, array $currencies, ?string $defaultCurrency): void
    {
        $this->query(
            'UPDATE bot_payment_systems SET currencies = ?, default_currency = ? WHERE {{store}} = store_id AND id = ?',
            [json_encode(array_values($currencies), JSON_THROW_ON_ERROR), $defaultCurrency, $id],
        );
    }

    private function removePaymentSystemCurrency(array $system, string $currency): void
    {
        $remaining = array_values(array_filter(
            $this->paymentSystemCurrencies($system),
            static fn (string $code): bool => $code !== $currency,
        ));
        $default = in_array((string) ($system['default_currency'] ?? ''), $remaining, true)
            ? (string) $system['default_currency']
            : ($remaining[0] ?? null);
        $this->updatePaymentSystemCurrencies((int) $system['id'], $remaining, $default);
    }

    private function appendPaymentSystemCurrency(array $system, string $currency): void
    {
        $active = $this->paymentSystemCurrencies($system);
        if (! in_array($currency, $active, true)) {
            $active[] = $currency;
        }
        $default = ($system['default_currency'] ?? '') !== '' ? (string) $system['default_currency'] : $currency;
        $this->updatePaymentSystemCurrencies((int) $system['id'], $active, $default);
    }

    private function checkoutSettings(int $user, int $page = 0): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $systems = $this->query(
            'SELECT * FROM {{read:payment_systems}} ORDER BY id LIMIT ? OFFSET ?',
            [$limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [];
        foreach (array_slice($systems, 0, BotConfig::PAGE) as $system) {
            $prefix = $this->paymentSystemCurrencies($system) === [] ? '⏸ ' : '';
            $buttons[] = [$this->button($prefix.$system['title'], "ps_view:{$system['id']}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_ps_add'), 'ps_add')];

        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        $text = $header.$this->adminUi($user, 'pay_intro');
        if ($systems === [] && $page === 0) {
            $text .= "\n\n".$this->adminUi($user, 'pay_empty_note');
        }
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📁', '💳']);

        $this->send(
            $user,
            $text,
            $this->pages($user, $buttons, 'ps_list:', $page, count($systems) === $limit, [$this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')], true),
            entities: $entities ?: null,
        );
    }

    private function addPaymentSystemMenu(int $user): void
    {
        $this->saveSession($user, null);
        $buttons = [
            [$this->button(self::PAYMENT_SYSTEM_TYPES['stars']['default_title'], 'ps_create:stars')],
            [$this->button($this->adminUi($user, 'btn_ps_manual'), 'ps_create:manual')],
            [$this->button($this->adminUi($user, 'btn_ps_cat_crypto'), 'ps_cat:crypto')],
            [$this->button($this->adminUi($user, 'btn_ps_cat_services'), 'ps_cat:services')],
            [$this->button($this->adminUi($user, 'btn_back'), 'ext_cfg')],
        ];

        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        $text = $header.$this->adminUi($user, 'pay_ps_add_title');
        $this->send($user, $text, $buttons, entities: $this->boldEntitiesForLines($text, ['🗂', '📁', '💳', '🆕']) ?: null);
    }

    private function paymentCategoryMenu(int $user, string $category): void
    {
        $this->saveSession($user, null);
        $providers = match ($category) {
            'crypto' => ['crypto', 'coinpayments', 'cryptomus'],
            'services' => ['stripe', 'wayforpay', 'paypal', 'freedompay_kz', 'freedompay_kg', 'freedompay_uz', 'yoomoney', 'robokassa_kz'],
            default => [],
        };
        if ($providers === []) {
            $this->addPaymentSystemMenu($user);

            return;
        }
        $buttons = array_chunk(array_map(
            fn (string $provider): array => $this->button(self::PAYMENT_SYSTEM_TYPES[$provider]['default_title'], "ps_create:{$provider}"),
            $providers,
        ), 2);
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'ps_add')];

        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        $titleKey = $category === 'services' ? 'pay_ps_cat_services_title' : 'pay_ps_cat_crypto_title';
        $text = $header.$this->adminUi($user, $titleKey);
        $this->send($user, $text, $buttons, entities: $this->boldEntitiesForLines($text, ['🗂', '📁', '💳', '🆕']) ?: null);
    }

    private function createPaymentSystem(int $user, string $provider): void
    {
        if ($provider === 'manual') {
            $this->beginManualPaymentCreate($user);

            return;
        }
        if ($provider === 'crypto') {
            $this->beginCryptoBotCreate($user);

            return;
        }
        if ($provider === 'coinpayments') {
            $this->beginCoinPaymentsCreate($user);

            return;
        }
        if ($provider === 'cryptomus') {
            $this->beginCryptomusCreate($user);

            return;
        }
        if ($provider === 'stripe') {
            $this->beginStripeCreate($user);

            return;
        }
        if ($provider === 'wayforpay') {
            $this->beginWayForPayCreate($user);

            return;
        }
        if ($provider === 'paypal') {
            $this->beginPayPalCreate($user);

            return;
        }
        if ($provider === 'freedompay_kz') {
            $this->beginFreedomPayKzCreate($user);

            return;
        }
        if ($provider === 'freedompay_kg') {
            $this->beginFreedomPayKgCreate($user);

            return;
        }
        if ($provider === 'freedompay_uz') {
            $this->beginFreedomPayUzCreate($user);

            return;
        }
        if ($provider === 'yoomoney') {
            $this->beginYooMoneyCreate($user);

            return;
        }
        if ($provider === 'robokassa_kz') {
            $this->beginRobokassaKzCreate($user);

            return;
        }
        $meta = self::PAYMENT_SYSTEM_TYPES[$provider] ?? null;
        if ($meta === null) {
            return;
        }
        $id = $this->transaction(function () use ($provider, $meta): int {
            $publicId = $this->generatePublicId('ps_', 'payment_systems');
            $this->query(
                'INSERT INTO bot_payment_systems (store_id, id, public_id, provider, title, default_currency, currencies, created_at)
                 VALUES ({{store}}, {{next:payment_systems}}, ?, ?, ?, ?, ?, ?)',
                [
                    $publicId,
                    $provider,
                    $meta['default_title'],
                    $meta['default_currency'],
                    json_encode($meta['currencies'], JSON_THROW_ON_ERROR),
                    time(),
                ],
            );

            return (int) $this->database->lastInsertId();
        });

        $this->paymentSystemCard($user, $id);
    }

    private function paymentSystemCard(int $user, int $id): void
    {
        $this->saveSession($user, null);
        $system = $this->paymentSystemById($id);
        if (! $system) {
            $this->checkoutSettings($user);

            return;
        }
        $meta = self::PAYMENT_SYSTEM_TYPES[$system['provider']] ?? null;
        $typeName = $meta['name'] ?? $system['provider'];
        $supported = $meta['currencies'] ?? [];
        $active = $this->paymentSystemCurrencies($system);
        $missing = array_values(array_diff($supported, $active));
        $defaultLabel = ($system['default_currency'] ?? '') !== ''
            ? $this->paymentSystemCurrencyLabel((string) $system['default_currency'])
            : $this->adminUi($user, 'pay_ps_none');
        $currenciesBlock = $active === []
            ? $this->adminUi($user, 'pay_ps_currencies_none')
            : implode("\n", array_map(fn (string $code): string => '— '.$this->paymentSystemCurrencyLabel($code), $active));

        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        if ($system['provider'] === 'manual') {
            $details = trim((string) ($system['details'] ?? ''));
            $hasMedia = ($system['media_kind'] ?? '') !== '' && ($system['file_id'] ?? '') !== '';
            $text = $header.$this->adminUi($user, 'pay_ps_manual_card', [
                'type' => $typeName,
                'public_id' => $system['public_id'],
                'title' => $system['title'],
                'default_currency' => $defaultLabel,
                'media' => $this->adminUi($user, $hasMedia ? 'product_desc_added' : 'product_desc_none'),
                'details' => $details !== '' ? $details : $this->adminUi($user, 'pay_ps_none'),
                'currencies' => $currenciesBlock,
            ]);
            $entities = $this->boldEntitiesForLines($text, [
                '🗂',
                '📁',
                '💳',
                $this->adminUi($user, 'product_info_heading'),
                $this->adminUi($user, 'pay_ps_details_hdr'),
                $this->adminUi($user, 'pay_ps_currencies_hdr'),
            ]);
            $row1 = [
                $this->button($this->adminUi($user, 'btn_prod_rename'), "ps_rename:{$id}"),
                $this->button($this->adminUi($user, 'btn_ps_details'), "ps_details:{$id}"),
            ];
            $buttons = [$row1];
            $currencyRow = $this->paymentSystemCurrencyRow($user, $id, $active, $missing);
            if ($currencyRow !== []) {
                $buttons[] = $currencyRow;
            }
            $buttons[] = [
                $hasMedia
                    ? $this->button($this->adminUi($user, 'btn_prod_media_del'), "ps_media_del:{$id}")
                    : $this->button($this->adminUi($user, 'btn_prod_media_add'), "ps_media_add:{$id}"),
                $this->button($this->adminUi($user, 'btn_prod_preview'), "ps_preview:{$id}"),
            ];
            $buttons[] = [$this->button($this->adminUi($user, 'btn_prod_delete'), "ps_del:{$id}")];
            $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'ext_cfg')];
            $this->send($user, $text, $buttons, entities: $entities ?: null);

            return;
        }
        if (in_array($system['provider'], ['crypto', 'coinpayments', 'cryptomus', 'stripe', 'wayforpay', 'paypal', 'freedompay_kz', 'freedompay_kg', 'freedompay_uz', 'yoomoney', 'robokassa_kz'], true)) {
            $webhookSegment = $system['provider'] === 'crypto' ? 'cryptobot' : $system['provider'];
            $text = $header.$this->adminUi($user, 'pay_ps_crypto_card', [
                'type' => $typeName,
                'public_id' => $system['public_id'],
                'title' => $system['title'],
                'default_currency' => $defaultLabel,
                'webhook_url' => $this->providerWebhookUrl($webhookSegment),
                'currencies' => $currenciesBlock,
            ]);
            $entities = $this->boldEntitiesForLines($text, [
                '🗂',
                '📁',
                '💳',
                $this->adminUi($user, 'product_info_heading'),
                $this->adminUi($user, 'pay_ps_currencies_hdr'),
            ]);
            $credButton = $system['provider'] === 'crypto'
                ? $this->button($this->adminUi($user, 'btn_ps_token'), "ps_token:{$id}")
                : $this->button($this->adminUi($user, 'btn_provider_keys'), "ps_keys:{$id}");
            $buttons = [
                [
                    $this->button($this->adminUi($user, 'btn_prod_rename'), "ps_rename:{$id}"),
                    $credButton,
                ],
            ];
            $currencyRow = $this->paymentSystemCurrencyRow($user, $id, $active, $missing);
            if ($currencyRow !== []) {
                $buttons[] = $currencyRow;
            }
            $buttons[] = [$this->button($this->adminUi($user, 'btn_prod_delete'), "ps_del:{$id}")];
            $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'ext_cfg')];
            $this->send($user, $text, $buttons, entities: $entities ?: null);

            return;
        }
        if ($system['provider'] === 'stars') {
            $customRate = isset($system['stars_usd_rate_x1000']) && (int) $system['stars_usd_rate_x1000'] > 0
                ? (int) $system['stars_usd_rate_x1000']
                : null;
            $effectiveRate = CurrencyConverter::starsUsdRateX1000($customRate);
            $rateMode = $this->adminUi($user, $customRate !== null ? 'pay_stars_rate_custom' : 'pay_stars_rate_system');
            $starsRateLabel = CurrencyConverter::formatStarsRateUsd($effectiveRate).' / 1000 ⭐ ('.$rateMode.')';
            $text = $header.$this->adminUi($user, 'pay_ps_stars_card', [
                'type' => $typeName,
                'public_id' => $system['public_id'],
                'title' => $system['title'],
                'default_currency' => $defaultLabel,
                'stars_rate' => $starsRateLabel,
                'currencies' => $currenciesBlock,
            ]);
            $entities = $this->boldEntitiesForLines($text, [
                '🗂',
                '📁',
                '💳',
                $this->adminUi($user, 'product_info_heading'),
                $this->adminUi($user, 'pay_ps_currencies_hdr'),
            ]);
            $buttons = [
                [
                    $this->button($this->adminUi($user, 'btn_prod_rename'), "ps_rename:{$id}"),
                    $this->button($this->adminUi($user, 'btn_ps_stars_rate'), "ps_stars_rate:{$id}"),
                ],
            ];
            $currencyRow = $this->paymentSystemCurrencyRow($user, $id, $active, $missing);
            if ($currencyRow !== []) {
                $buttons[] = $currencyRow;
            }
            $buttons[] = [$this->button($this->adminUi($user, 'btn_prod_delete'), "ps_del:{$id}")];
            $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'ext_cfg')];
            $this->send($user, $text, $buttons, entities: $entities ?: null);

            return;
        }
        $text = $header.$this->adminUi($user, 'pay_ps_card', [
            'type' => $typeName,
            'public_id' => $system['public_id'],
            'title' => $system['title'],
            'default_currency' => $defaultLabel,
            'currencies' => $currenciesBlock,
        ]);
        $entities = $this->boldEntitiesForLines($text, [
            '🗂',
            '📁',
            '💳',
            $this->adminUi($user, 'product_info_heading'),
            $this->adminUi($user, 'pay_ps_currencies_hdr'),
        ]);

        $row1 = [$this->button($this->adminUi($user, 'btn_prod_rename'), "ps_rename:{$id}")];
        if ($active !== [] && $missing === []) {
            $row1[] = $this->button($this->adminUi($user, 'btn_ps_del_currency'), "ps_cur_del:{$id}");
        } elseif ($active === [] && $missing !== []) {
            $row1[] = $this->button($this->adminUi($user, 'btn_ps_add_currency'), "ps_cur_add:{$id}");
        }
        $buttons = [$row1];
        if ($active !== [] && $missing !== []) {
            $buttons[] = [
                $this->button($this->adminUi($user, 'btn_ps_add_currency'), "ps_cur_add:{$id}"),
                $this->button($this->adminUi($user, 'btn_ps_del_currency'), "ps_cur_del:{$id}"),
            ];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_prod_delete'), "ps_del:{$id}")];
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'ext_cfg')];

        $this->send($user, $text, $buttons, entities: $entities ?: null);
    }

    private function beginPaymentSystemRename(int $user, int $id): void
    {
        if (! $this->paymentSystemById($id)) {
            $this->checkoutSettings($user);

            return;
        }
        $this->saveSession($user, ['type' => 'ps_rename', 'id' => $id]);
        $this->send($user, $this->adminUi($user, 'pay_ps_rename_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), "ps_view:{$id}")],
        ]);
    }

    private function savePaymentSystemTitle(int $user, array $session, string $text): void
    {
        $id = (int) ($session['id'] ?? 0);
        if (! $this->paymentSystemById($id)) {
            $this->saveSession($user, null);
            $this->checkoutSettings($user);

            return;
        }
        if ($text === '' || mb_strlen($text) > 60 || str_contains($text, "\n")) {
            $this->send($user, $this->adminUi($user, 'pay_ps_rename_invalid'));

            return;
        }
        $this->query('UPDATE bot_payment_systems SET title = ? WHERE {{store}} = store_id AND id = ?', [$text, $id]);
        $this->paymentSystemCard($user, $id);
    }

    private function beginPaymentSystemStarsRate(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'stars') {
            $this->checkoutSettings($user);

            return;
        }
        $this->saveSession($user, ['type' => 'ps_stars_rate', 'id' => $id]);
        $customRate = isset($system['stars_usd_rate_x1000']) && (int) $system['stars_usd_rate_x1000'] > 0
            ? (int) $system['stars_usd_rate_x1000']
            : null;
        $effectiveRate = CurrencyConverter::starsUsdRateX1000($customRate);
        $systemRate = CurrencyConverter::starsUsdRateX1000();
        $buttons = [];
        if ($customRate !== null) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_ps_stars_rate_reset', [
                'rate' => CurrencyConverter::formatStarsRateUsd($systemRate),
            ]), "ps_stars_rate_reset:{$id}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_cancel'), "ps_view:{$id}")];
        $this->send($user, $this->adminUi($user, 'pay_stars_rate_prompt', [
            'rate' => CurrencyConverter::formatStarsRateUsd($effectiveRate),
            'per_star' => CurrencyConverter::formatPerStarUsd($effectiveRate),
        ]), $buttons);
    }

    private function savePaymentSystemStarsRate(int $user, array $session, string $text): void
    {
        $id = (int) ($session['id'] ?? 0);
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'stars') {
            $this->saveSession($user, null);
            $this->checkoutSettings($user);

            return;
        }
        $rateX1000 = CheckoutService::cents($text);
        if ($rateX1000 === null || $rateX1000 < 100 || $rateX1000 > 100000) {
            $this->send($user, $this->adminUi($user, 'pay_stars_rate_invalid'));

            return;
        }
        $this->query(
            'UPDATE bot_payment_systems SET stars_usd_rate_x1000 = ? WHERE {{store}} = store_id AND id = ?',
            [$rateX1000, $id],
        );
        $this->paymentSystemCard($user, $id);
    }

    private function resetPaymentSystemStarsRate(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'stars') {
            $this->checkoutSettings($user);

            return;
        }
        $this->query(
            'UPDATE bot_payment_systems SET stars_usd_rate_x1000 = NULL WHERE {{store}} = store_id AND id = ?',
            [$id],
        );
        $this->paymentSystemCard($user, $id);
    }

    private function beginManualPaymentCreate(int $user): void
    {
        $this->saveSession($user, ['type' => 'ps_manual_create', 'step' => 'title']);
        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        $text = $header.$this->adminUi($user, 'pay_manual_step_title');
        $entities = $this->boldEntitiesForLines($text, ['🗂', '🆕']);
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), 'ps_add')],
        ], entities: $entities ?: null);
    }

    private function manualPaymentCreateInput(int $user, array $session, string $text): void
    {
        $step = (string) ($session['step'] ?? 'title');
        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        if ($step === 'title') {
            if ($text === '' || mb_strlen($text) > 60 || str_contains($text, "\n")) {
                $this->send($user, $this->adminUi($user, 'pay_ps_rename_invalid'));

                return;
            }
            $this->saveSession($user, ['type' => 'ps_manual_create', 'step' => 'details', 'title' => $text]);
            $body = $header.$this->adminUi($user, 'pay_manual_step_details');
            $entities = $this->boldEntitiesForLines($body, [
                '🗂',
                '🆕',
                $this->adminUi($user, 'pay_manual_ex_card_hdr'),
                $this->adminUi($user, 'pay_manual_ex_crypto_hdr'),
            ]);
            $this->send($user, $body, [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), 'ps_add')],
            ], entities: $entities ?: null);

            return;
        }
        if ($step === 'details') {
            if ($text === '' || mb_strlen($text) > 3500) {
                $this->send($user, $this->adminUi($user, 'pay_manual_details_invalid'));

                return;
            }
            $this->saveSession($user, [
                'type' => 'ps_manual_create',
                'step' => 'currency',
                'title' => (string) ($session['title'] ?? ''),
                'details' => $text,
            ]);
            $buttons = array_chunk(array_map(
                fn (string $code): array => $this->button($this->paymentSystemCurrencyLabel($code), "ps_cur_new:{$code}"),
                self::MANUAL_CURRENCIES,
            ), 4);
            $buttons[] = [$this->button($this->adminUi($user, 'btn_cancel_stop'), 'ps_add')];
            $body = $header.$this->adminUi($user, 'pay_manual_step_currency');
            $entities = $this->boldEntitiesForLines($body, ['🗂', '🆕']);
            $this->send($user, $body, $buttons, entities: $entities ?: null);
        }
    }

    private function pickManualPaymentCurrency(int $user, string $currency): void
    {
        if (! in_array($currency, self::MANUAL_CURRENCIES, true)) {
            return;
        }
        $row = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);
        if (! $row) {
            return;
        }
        $session = json_decode($row['data'], true);
        if (! is_array($session) || ($session['type'] ?? '') !== 'ps_manual_create' || ($session['step'] ?? '') !== 'currency') {
            return;
        }
        $title = trim((string) ($session['title'] ?? ''));
        $details = trim((string) ($session['details'] ?? ''));
        if ($title === '' || $details === '') {
            $this->saveSession($user, null);

            return;
        }
        $id = $this->transaction(function () use ($title, $details, $currency): int {
            $publicId = $this->generatePublicId('ps_', 'payment_systems');
            $this->query(
                'INSERT INTO bot_payment_systems (store_id, id, public_id, provider, title, default_currency, currencies, details, created_at)
                 VALUES ({{store}}, {{next:payment_systems}}, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $publicId,
                    'manual',
                    $title,
                    $currency,
                    json_encode([$currency], JSON_THROW_ON_ERROR),
                    $details,
                    time(),
                ],
            );

            return (int) $this->database->lastInsertId();
        });

        $this->paymentSystemCard($user, $id);
    }

    private function beginPaymentSystemDetails(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'manual') {
            $this->checkoutSettings($user);

            return;
        }
        $this->saveSession($user, ['type' => 'ps_details', 'id' => $id]);
        $this->send($user, $this->adminUi($user, 'pay_manual_details_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), "ps_view:{$id}")],
        ]);
    }

    private function savePaymentSystemDetails(int $user, array $session, string $text): void
    {
        $id = (int) ($session['id'] ?? 0);
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'manual') {
            $this->saveSession($user, null);
            $this->checkoutSettings($user);

            return;
        }
        if ($text === '' || mb_strlen($text) > 3500) {
            $this->send($user, $this->adminUi($user, 'pay_manual_details_invalid'));

            return;
        }
        $this->query('UPDATE bot_payment_systems SET details = ? WHERE {{store}} = store_id AND id = ?', [$text, $id]);
        $this->paymentSystemCard($user, $id);
    }

    private function beginPaymentSystemMedia(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'manual') {
            return;
        }
        if (! $this->hasBot()) {
            $this->sendBotRequired($user, "ps_view:{$id}");

            return;
        }
        $this->saveSession($user, ['type' => 'ps_media', 'id' => $id]);
        $this->send($user, $this->adminUi($user, 'pay_ps_media_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), "ps_view:{$id}")],
        ]);
    }

    private function savePaymentSystemMedia(int $user, array $session, array $message, ?array $content = null): void
    {
        $id = (int) ($session['id'] ?? 0);
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'manual') {
            $this->saveSession($user, null);

            return;
        }
        $content ??= $this->lessonContent($message);
        if ($content === null || $content[0] === 'text') {
            $this->send($user, $this->adminUi($user, 'prod_media_invalid'));

            return;
        }
        [$kind, $fileId] = $content;
        if (! is_string($fileId) || $fileId === '') {
            $this->send($user, $this->adminUi($user, 'prod_media_invalid'));

            return;
        }
        $this->query('UPDATE bot_payment_systems SET media_kind = ?, file_id = ? WHERE {{store}} = store_id AND id = ?', [$kind, $fileId, $id]);
        $this->paymentSystemCard($user, $id);
    }

    private function deletePaymentSystemMedia(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'manual') {
            return;
        }
        $this->query('UPDATE bot_payment_systems SET media_kind = NULL, file_id = NULL WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->paymentSystemCard($user, $id);
    }

    private function previewPaymentSystem(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'manual') {
            $this->paymentSystemCard($user, $id);

            return;
        }
        $locale = $this->sellingLocale();
        $active = $this->paymentSystemCurrencies($system);
        $currency = (string) ($system['default_currency'] ?: ($active[0] ?? 'USD'));
        $matched = null;
        $matchedCharge = null;
        if ($active !== []) {
            $tariffs = $this->query(
                'SELECT t.*, p.title AS product_title
                 FROM {{read:tariffs:t}}
                 JOIN {{read:products:p}} ON p.id = t.product_id
                 ORDER BY t.enabled DESC, t.id DESC
                 LIMIT 20',
            )->fetchAll();
            foreach ($tariffs as $tariff) {
                $amount = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
                if ($amount > 0 && ($charge = $this->manualPaymentChargeForTariff($system, (string) $tariff['currency'], $amount)) !== null) {
                    $matched = $tariff;
                    $matchedCharge = $charge;
                    break;
                }
            }
        }
        if ($matched !== null && $matchedCharge !== null) {
            $productTitle = (string) $matched['product_title'];
            $tariffTitle = (string) $matched['title'];
            $rawAmount = $matched['kind'] === 'trial' ? (int) $matched['trial_amount'] : (int) $matched['amount'];
            $amountText = $this->formatConvertedChargeLabel($matchedCharge, (string) $matched['currency'], $rawAmount);
        } else {
            $anyProduct = $this->row('SELECT title FROM {{read:products}} ORDER BY id DESC LIMIT 1');
            $productTitle = (string) ($anyProduct['title'] ?? BotLocale::adminText($locale, 'pay_ps_preview_product'));
            $tariffTitle = BotLocale::adminText($locale, 'pay_ps_preview_tariff');
            $amountText = $this->formatMoneyAmount($currency, $currency === 'XTR' ? 100 : 1000);
        }
        $details = trim((string) ($system['details'] ?? ''));
        $preview = BotLocale::text($locale, 'manual_buyer_instructions', [
            'payment' => $system['title'],
            'product' => $productTitle,
            'tariff' => $tariffTitle,
            'amount' => $amountText,
            'details' => $details !== '' ? $details : $this->adminUi($user, 'pay_ps_none'),
        ]);
        $buttons = [[$this->button($this->adminUi($user, 'btn_back'), "ps_view:{$id}")]];
        $mediaKind = (string) ($system['media_kind'] ?? '');
        $fileId = (string) ($system['file_id'] ?? '');
        if ($mediaKind !== '' && $fileId !== '' && $this->hasBot()) {
            if ($mediaKind !== 'video_note' && mb_strlen($preview) <= 1024) {
                $this->sendPreviewMaterial($user, $mediaKind, $fileId, $preview, $buttons);

                return;
            }
            $this->sendPreviewMaterial($user, $mediaKind, $fileId, '', []);
        }
        $this->send($user, $preview, $buttons);
    }

    private function deletePaymentSystemCurrency(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system) {
            return;
        }
        $active = $this->paymentSystemCurrencies($system);
        if (count($active) <= 1 && ! in_array($system['provider'], ['manual', 'crypto', 'coinpayments', 'cryptomus', 'stripe', 'wayforpay', 'paypal', 'freedompay_kz', 'freedompay_kg', 'freedompay_uz', 'yoomoney', 'robokassa_kz'], true)) {
            if ($active !== []) {
                $this->removePaymentSystemCurrency($system, $active[0]);
            }
            $this->paymentSystemCard($user, $id);

            return;
        }
        if ($active === []) {
            $this->paymentSystemCard($user, $id);

            return;
        }
        $buttons = array_chunk(array_map(
            fn (string $code): array => $this->button($this->paymentSystemCurrencyLabel($code), "ps_cur_del_pick:{$id}.{$code}"),
            $active,
        ), 4);
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "ps_view:{$id}")];
        $this->send($user, $this->adminUi($user, 'pay_ps_cur_del_title'), $buttons);
    }

    private function pickDeletePaymentSystemCurrency(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([A-Z]{2,12})$/D', $argument, $match)) {
            return;
        }
        $id = (int) $match[1];
        $system = $this->paymentSystemById($id);
        if (! $system) {
            return;
        }
        $this->removePaymentSystemCurrency($system, $match[2]);
        $this->paymentSystemCard($user, $id);
    }

    private function addPaymentSystemCurrency(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system) {
            return;
        }
        $supported = self::PAYMENT_SYSTEM_TYPES[$system['provider']]['currencies'] ?? [];
        $missing = array_values(array_diff($supported, $this->paymentSystemCurrencies($system)));
        if (count($missing) <= 1 && ! in_array($system['provider'], ['manual', 'crypto', 'coinpayments', 'cryptomus', 'stripe', 'wayforpay', 'paypal', 'freedompay_kz', 'freedompay_kg', 'freedompay_uz', 'yoomoney', 'robokassa_kz'], true)) {
            if ($missing !== []) {
                $this->appendPaymentSystemCurrency($system, $missing[0]);
            }
            $this->paymentSystemCard($user, $id);

            return;
        }
        if ($missing === []) {
            $this->paymentSystemCard($user, $id);

            return;
        }
        $buttons = array_chunk(array_map(
            fn (string $code): array => $this->button($this->paymentSystemCurrencyLabel($code), "ps_cur_add_pick:{$id}.{$code}"),
            $missing,
        ), 4);
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "ps_view:{$id}")];
        $this->send($user, $this->adminUi($user, 'pay_ps_cur_add_title'), $buttons);
    }

    private function pickAddPaymentSystemCurrency(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([A-Z]{2,12})$/D', $argument, $match)) {
            return;
        }
        $id = (int) $match[1];
        $system = $this->paymentSystemById($id);
        if (! $system) {
            return;
        }
        $supported = self::PAYMENT_SYSTEM_TYPES[$system['provider']]['currencies'] ?? [];
        if (in_array($match[2], $supported, true)) {
            $this->appendPaymentSystemCurrency($system, $match[2]);
        }
        $this->paymentSystemCard($user, $id);
    }

    private function deletePaymentSystem(int $user, int $id, bool $confirmed): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system) {
            $this->checkoutSettings($user);

            return;
        }
        if (! $confirmed) {
            $this->send($user, $this->adminUi($user, 'pay_ps_delete_confirm', ['title' => $system['title']]), [
                [$this->button($this->adminUi($user, 'btn_confirm_delete'), "ps_del_yes:{$id}")],
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), "ps_view:{$id}")],
            ]);

            return;
        }
        $this->transaction(function () use ($id): void {
            $this->query('DELETE FROM bot_tariff_payment_systems WHERE {{store}} = store_id AND payment_system_id = ?', [$id]);
            $this->query('DELETE FROM bot_payment_systems WHERE {{store}} = store_id AND id = ?', [$id]);
        });
        if (in_array($system['provider'], ['crypto', 'coinpayments', 'stripe', 'wayforpay', 'paypal', 'freedompay_kz', 'freedompay_kg', 'freedompay_uz', 'yoomoney', 'robokassa_kz'], true)
            && $this->checkout !== null
            && ! $this->hasAnyPaymentSystem($system['provider'])) {
            $this->checkout->setProviderEnabled($system['provider'], false);
        }
        $this->checkoutSettings($user);
    }

    /** Build the currency add/remove button row shared across multi-currency payment systems. */
    private function paymentSystemCurrencyRow(int $user, int $id, array $active, array $missing): array
    {
        $row = [];
        if ($missing !== []) {
            $row[] = $this->button($this->adminUi($user, 'btn_ps_add_currency'), "ps_cur_add:{$id}");
        }
        if ($active !== []) {
            $row[] = $this->button($this->adminUi($user, 'btn_ps_del_currency'), "ps_cur_del:{$id}");
        }

        return $row;
    }

    private function hasAnyPaymentSystem(string $provider): bool
    {
        return (bool) $this->row('SELECT 1 FROM {{read:payment_systems}} WHERE provider = ? LIMIT 1', [$provider]);
    }

    /**
     * Resolve payable currency and minor-unit amount for a payment system, converting via stored FX rates when needed.
     *
     * @return ?array{currency: string, amount: int, converted: bool}
     */
    private function resolveConvertedChargeForSystem(array $system, string $tariffCurrency, int $tariffAmount, int $minAmount = 1): ?array
    {
        $currencies = $this->paymentSystemCurrencies($system);
        if ($tariffCurrency === '' || $tariffCurrency === 'FREE' || $currencies === [] || $tariffAmount <= 0) {
            return null;
        }
        if (in_array($tariffCurrency, $currencies, true)) {
            return $tariffAmount >= $minAmount
                ? ['currency' => $tariffCurrency, 'amount' => $tariffAmount, 'converted' => false]
                : null;
        }
        $targetCurrency = trim((string) ($system['default_currency'] ?? '')) ?: $currencies[0];
        if ($targetCurrency === '' || $tariffCurrency === 'XTR' || $targetCurrency === 'XTR' || $targetCurrency === 'FREE') {
            return null;
        }
        $converted = CurrencyConverter::convertMinor($tariffAmount, $tariffCurrency, $targetCurrency);
        if ($converted === null || $converted < $minAmount) {
            return null;
        }

        return ['currency' => $targetCurrency, 'amount' => $converted, 'converted' => true];
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function manualPaymentChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if (trim((string) ($system['details'] ?? '')) === '') {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function coinpaymentsChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealCoinPaymentsCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function cryptomusChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealCryptomusCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function stripeChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealStripeCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount, 50);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function wayforpayChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealWayForPayCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function paypalChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealPayPalCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function freedompayKzChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealFreedomPayKzCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function freedompayKgChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealFreedomPayKgCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function freedompayUzChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealFreedomPayUzCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function yoomoneyChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealYooMoneyCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    /** @return ?array{currency: string, amount: int, converted: bool} */
    private function robokassaKzChargeForTariff(array $system, string $tariffCurrency, int $tariffAmount): ?array
    {
        if ($this->unsealRobokassaKzCredentials($system) === null) {
            return null;
        }

        return $this->resolveConvertedChargeForSystem($system, $tariffCurrency, $tariffAmount);
    }

    private function formatConvertedChargeLabel(array $charge, string $sourceCurrency, int $sourceAmount): string
    {
        $payableText = $this->formatMoneyAmount($charge['currency'], $charge['amount']);

        return $charge['converted']
            ? $payableText.' ('.$this->formatMoneyAmount($sourceCurrency, $sourceAmount).')'
            : $payableText;
    }

    /** Determine whether a configured payment system can process checkout in the tariff currency. */
    private function isPaymentSystemReadyForTariffCurrency(array $system, string $currency, int $referenceAmount = 100): bool
    {
        $currencies = $this->paymentSystemCurrencies($system);
        if ($currency === '' || $currency === 'FREE' || $currencies === []) {
            return false;
        }

        return match ($system['provider']) {
            'manual' => $this->manualPaymentChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'crypto' => $this->unsealPaymentSystemToken($system) !== null && in_array($currency, self::CRYPTO_CURRENCIES, true),
            'coinpayments' => $this->coinpaymentsChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'cryptomus' => $this->cryptomusChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'stripe' => $this->stripeChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'wayforpay' => $this->wayforpayChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'paypal' => $this->paypalChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'freedompay_kz' => $this->freedompayKzChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'freedompay_kg' => $this->freedompayKgChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'freedompay_uz' => $this->freedompayUzChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'yoomoney' => $this->yoomoneyChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'robokassa_kz' => $this->robokassaKzChargeForTariff($system, $currency, max(1, $referenceAmount)) !== null,
            'stars' => $this->starsPaymentAmountForTariffCurrency($system, $currency, max(1, $referenceAmount)) !== null,
            default => in_array($currency, $currencies, true),
        };
    }

    private function starsRateX1000(?array $system = null): int
    {
        $override = is_array($system) && isset($system['stars_usd_rate_x1000']) && (int) $system['stars_usd_rate_x1000'] > 0
            ? (int) $system['stars_usd_rate_x1000']
            : null;

        return CurrencyConverter::starsUsdRateX1000($override);
    }

    private function starsPaymentAmountForTariffCurrency(array $system, string $tariffCurrency, int $tariffAmount): ?int
    {
        $currencies = $this->paymentSystemCurrencies($system);
        if ($tariffAmount <= 0 || $tariffCurrency === '' || $tariffCurrency === 'FREE' || ! in_array('XTR', $currencies, true)) {
            return null;
        }
        if ($tariffCurrency === 'XTR') {
            return $tariffAmount;
        }

        return CurrencyConverter::convertMinorToStars($tariffAmount, $tariffCurrency, $this->starsRateX1000($system));
    }

    /** Return all configured payment systems compatible with the given tariff currency. */
    private function activePaymentSystemsForCurrency(string $currency, int $referenceAmount = 100): array
    {
        if ($currency === '' || $currency === 'FREE') {
            return [];
        }
        $matched = [];
        foreach ($this->paymentSystems() as $system) {
            if ($this->isPaymentSystemReadyForTariffCurrency($system, $currency, $referenceAmount)) {
                $matched[] = $system;
            }
        }

        return $matched;
    }

    private function cryptoAcceptedAssets(array $system): string
    {
        $assets = array_values(array_intersect(
            $this->paymentSystemCurrencies($system),
            CryptoBotGateway::ASSETS,
        ));

        return $assets !== []
            ? implode(',', $assets)
            : 'USDT,USDC,BTC,TON,ETH,LTC,BNB';
    }

    private function tariffSelectedPaymentSystemIds(int $tariffId): array
    {
        return array_map('intval', $this->query(
            'SELECT payment_system_id FROM {{read:tariff_payment_systems}} WHERE tariff_id = ? ORDER BY payment_system_id',
            [$tariffId],
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Resolve compatible payment systems enabled for a tariff (all compatible by default). */
    private function tariffAllowedPaymentSystems(array $tariff): array
    {
        $payable = ($tariff['kind'] ?? 'regular') === 'trial'
            ? (int) ($tariff['trial_amount'] ?? 0)
            : (int) ($tariff['amount'] ?? 0);
        $compatible = $this->activePaymentSystemsForCurrency((string) ($tariff['currency'] ?? ''), $payable > 0 ? $payable : 100);
        if (! ($tariff['restrict_payments'] ?? false)) {
            return $compatible;
        }
        $allowedIds = array_flip($this->tariffSelectedPaymentSystemIds((int) $tariff['id']));

        return array_values(array_filter(
            $compatible,
            static fn (array $system): bool => isset($allowedIds[(int) $system['id']]),
        ));
    }

    private function isPaymentSystemAllowedForTariff(array $tariff, int $paymentSystemId): bool
    {
        foreach ($this->tariffAllowedPaymentSystems($tariff) as $system) {
            if ((int) $system['id'] === $paymentSystemId) {
                return true;
            }
        }

        return false;
    }

    private function tariffStarsPaymentSystem(array $tariff): ?array
    {
        foreach ($this->tariffAllowedPaymentSystems($tariff) as $system) {
            if ($system['provider'] === 'stars') {
                return $system;
            }
        }

        return null;
    }

    private function tariffAllowsStars(array $tariff): bool
    {
        return $this->tariffStarsPaymentSystem($tariff) !== null;
    }

    private function tariffStarsAmount(array $tariff, ?array $promo = null, ?array $starsSystem = null): ?int
    {
        $sourceAmount = $this->tariffFinalAmount($tariff, $promo);
        if ($sourceAmount <= 0 || ($tariff['currency'] ?? '') === 'FREE') {
            return 0;
        }
        $starsSystem ??= $this->tariffStarsPaymentSystem($tariff);
        if ($starsSystem === null) {
            return null;
        }

        return $this->starsPaymentAmountForTariffCurrency($starsSystem, (string) ($tariff['currency'] ?? ''), $sourceAmount);
    }

    private function cryptoProjectKey(): ?string
    {
        $raw = (string) config('bot.project_key', '');
        if ($raw === '' || ! function_exists('sodium_crypto_secretbox') || ! preg_match('/^[a-f0-9]{64}$/iD', $raw)) {
            return null;
        }
        $key = hex2bin($raw);

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $key : null;
    }

    private function sealPaymentSystemToken(string $token): string
    {
        $key = $this->cryptoProjectKey();
        if ($key === null) {
            throw new RuntimeException('Настройте PROJECT_KEY для хранения токена CryptoBot.');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($token, $nonce, $key));
    }

    private function unsealPaymentSystemToken(array $system): ?string
    {
        $encoded = (string) ($system['credentials'] ?? '');
        if ($encoded === '' || ! function_exists('sodium_crypto_secretbox_open')) {
            return null;
        }
        $key = $this->cryptoProjectKey();
        if ($key === null) {
            return null;
        }
        $packed = base64_decode($encoded, true);
        if ($packed === false || strlen($packed) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $nonce = substr($packed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($packed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);

        return is_string($plain) && $plain !== '' ? $plain : null;
    }

    private function sealJsonCredentials(array $credentials): string
    {
        return $this->sealPaymentSystemToken(json_encode($credentials, JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<string> $requiredKeys
     *
     * @return ?array<string, string>
     */
    private function unsealJsonCredentials(array $system, array $requiredKeys): ?array
    {
        $raw = $this->unsealPaymentSystemToken($system);
        if ($raw === null) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return null;
        }
        $result = [];
        foreach ($requiredKeys as $field) {
            $value = $decoded[$field] ?? null;
            if (! is_string($value) || $value === '') {
                return null;
            }
            $result[$field] = $value;
        }

        return $result;
    }

    /** @param array{apiKey: string, secret: string} $credentials */
    private function sealCoinPaymentsCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string} */
    private function unsealCoinPaymentsCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret']);
    }

    /** @param array{apiKey: string, secret: string} $credentials */
    private function sealCryptomusCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string} */
    private function unsealCryptomusCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret']);
    }

    /** @param array{apiKey: string, secret: string} $credentials */
    private function sealStripeCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string} */
    private function unsealStripeCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret']);
    }

    /** @param array{apiKey: string, secret: string, domain: string} $credentials */
    private function sealWayForPayCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
            'domain' => $credentials['domain'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string, domain: string} */
    private function unsealWayForPayCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret', 'domain']);
    }

    /** @param array{apiKey: string, secret: string} $credentials */
    private function sealPayPalCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string} */
    private function unsealPayPalCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret']);
    }

    /** @param array{apiKey: string, secret: string} $credentials */
    private function sealFreedomPayKzCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string} */
    private function unsealFreedomPayKzCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret']);
    }

    /** @param array{apiKey: string, secret: string} $credentials */
    private function sealFreedomPayKgCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string} */
    private function unsealFreedomPayKgCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret']);
    }

    /** @param array{apiKey: string, secret: string} $credentials */
    private function sealFreedomPayUzCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string} */
    private function unsealFreedomPayUzCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret']);
    }

    /** @param array{apiKey: string, secret: string} $credentials */
    private function sealYooMoneyCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string} */
    private function unsealYooMoneyCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret']);
    }

    /** @param array{apiKey: string, secret: string, extra1: string} $credentials */
    private function sealRobokassaKzCredentials(array $credentials): string
    {
        return $this->sealJsonCredentials([
            'apiKey' => $credentials['apiKey'],
            'secret' => $credentials['secret'],
            'extra1' => $credentials['extra1'],
        ]);
    }

    /** @return ?array{apiKey: string, secret: string, extra1: string} */
    private function unsealRobokassaKzCredentials(array $system): ?array
    {
        return $this->unsealJsonCredentials($system, ['apiKey', 'secret', 'extra1']);
    }

    private function providerWebhookUrl(string $segment): string
    {
        $base = BotConfig::webhookUrl() ?: (string) config('app.url', '');
        $parts = $base !== '' ? parse_url($base) : false;
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $storeId = $this->project ?? ($this->projectMeta['id'] ?? ($this->database->storeId > 0 ? $this->database->storeId : null));
        $store = $storeId !== null && (string) $storeId !== '' && (string) $storeId !== '0'
            ? (string) $storeId
            : 'main';

        return "{$parts['scheme']}://{$parts['host']}{$port}/api/webhooks/{$segment}/{$store}";
    }

    private function cryptoBotWebhookUrl(): string
    {
        return $this->providerWebhookUrl('cryptobot');
    }

    private function coinpaymentsWebhookUrl(): string
    {
        return $this->providerWebhookUrl('coinpayments');
    }

    private function cryptomusWebhookUrl(): string
    {
        return $this->providerWebhookUrl('cryptomus');
    }

    private function stripeWebhookUrl(): string
    {
        return $this->providerWebhookUrl('stripe');
    }

    private function wayforpayWebhookUrl(): string
    {
        return $this->providerWebhookUrl('wayforpay');
    }

    private function paypalWebhookUrl(): string
    {
        return $this->providerWebhookUrl('paypal');
    }

    private function freedompayKzWebhookUrl(): string
    {
        return $this->providerWebhookUrl('freedompay_kz');
    }

    private function freedompayKgWebhookUrl(): string
    {
        return $this->providerWebhookUrl('freedompay_kg');
    }

    private function freedompayUzWebhookUrl(): string
    {
        return $this->providerWebhookUrl('freedompay_uz');
    }

    private function yoomoneyWebhookUrl(): string
    {
        return $this->providerWebhookUrl('yoomoney');
    }

    private function robokassaKzWebhookUrl(): string
    {
        return $this->providerWebhookUrl('robokassa_kz');
    }

    private function cryptoSupportUrl(): string
    {
        $handle = ltrim($this->support !== '' ? $this->support : (string) config('bot.support', 'jogos360bot'), '@');

        return $handle !== '' ? "https://t.me/{$handle}" : 'https://t.me/jogos360bot';
    }

    private function paymentHttpRequest(): Closure
    {
        return static function (string $url, array $headers, string $data = '', string $method = 'POST', bool $xml = false): array {
            $headerMap = [];
            foreach ($headers as $line) {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headerMap[trim($name)] = trim($value);
                }
            }
            try {
                $response = Http::connectTimeout(4)->timeout(12)->withoutRedirecting()
                    ->withHeaders($headerMap)
                    ->send($method, $url, strtoupper($method) === 'GET' ? [] : ['body' => $data]);
            } catch (Throwable) {
                return [];
            }

            if (! $response->successful()) {
                return [];
            }
            if ($xml) {
                try {
                    return PaymentGateways::readXml($response->body());
                } catch (Throwable) {
                    return [];
                }
            }
            $json = $response->json();

            return is_array($json) ? $json : [];
        };
    }

    private function requireProjectKey(int $user, string $backAction): bool
    {
        if ($this->cryptoProjectKey() !== null) {
            return true;
        }
        $this->saveSession($user, null);
        $this->send($user, $this->adminUi($user, 'pay_need_project_key'), [
            [$this->button($this->adminUi($user, 'btn_back'), $backAction)],
        ]);

        return false;
    }

    private function beginCryptoBotCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:crypto')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_crypto_token', 'mode' => 'create']);
        $this->sendCryptoBotInstructionPrompt($user, 0, 'ps_cat:crypto');
    }

    private function beginCryptoBotTokenEdit(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system || $system['provider'] !== 'crypto') {
            $this->checkoutSettings($user);

            return;
        }
        if (! $this->requireProjectKey($user, "ps_view:{$id}")) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_crypto_token', 'mode' => 'edit', 'id' => $id]);
        $this->sendCryptoBotInstructionPrompt($user, $id, "ps_view:{$id}");
    }

    /** Send the step-by-step connection guide with clickable provider/support links and bold labels. */
    private function sendProviderGuide(
        int $user,
        string $bodyKey,
        string $boldTermsKey,
        string $webhookUrl,
        string $providerLinkText,
        string $providerUrl,
        string $cancelAction,
        ?string $quoteBlock = null,
        array $extraLinks = [],
    ): void {
        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        $supportWord = $this->adminUi($user, 'pay_crypto_support_word');
        $botUser = $this->botUsername();
        $botUrl = $botUser !== '' ? "https://t.me/{$botUser}" : 'https://t.me';
        $text = $header.$this->adminUi($user, $bodyKey, [
            'webhook_url' => $webhookUrl,
            'support_word' => $supportWord,
            'bot_url' => $botUrl,
        ]);
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📁', '💳', '🆕', '🔑']);
        foreach (explode('|', $this->adminUi($user, $boldTermsKey)) as $term) {
            $entity = TelegramApi::inlineEntity($text, trim($term));
            if ($entity !== null) {
                $entities[] = $entity;
            }
        }
        $providerLink = TelegramApi::inlineEntity($text, $providerLinkText, 'text_link', $providerUrl, 2)
            ?? TelegramApi::inlineEntity($text, $providerLinkText, 'text_link', $providerUrl);
        if ($providerLink !== null) {
            $entities[] = $providerLink;
        }
        foreach ($extraLinks as $linkText => $linkUrl) {
            if ($linkText === '' || $linkUrl === '') {
                continue;
            }
            $extraEntity = TelegramApi::inlineEntity($text, $linkText, 'text_link', $linkUrl);
            if ($extraEntity !== null) {
                $entities[] = $extraEntity;
            }
        }
        $supportLink = TelegramApi::inlineEntity($text, $supportWord, 'text_link', $this->cryptoSupportUrl());
        if ($supportLink !== null) {
            $entities[] = $supportLink;
        }
        if ($quoteBlock !== null && $quoteBlock !== '') {
            $quoteEntity = TelegramApi::inlineEntity($text, $quoteBlock, 'blockquote');
            if ($quoteEntity !== null) {
                $entities[] = $quoteEntity;
            }
        }
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
        ], entities: $entities ?: null);
    }

    private function sendCryptoBotInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_crypto_step_token_edit' : 'pay_crypto_step_token',
            'pay_crypto_bold_terms',
            $this->cryptoBotWebhookUrl(),
            'CryptoBot',
            'https://t.me/CryptoBot',
            $cancelAction,
        );
    }

    private function deleteAdminCredentialMessage(int $user, array $message, string $text): void
    {
        if (! is_int($message['message_id'] ?? null) || $text === '') {
            return;
        }
        try {
            ($this->control ?? $this->api)('deleteMessage', [
                'chat_id' => $user,
                'message_id' => $message['message_id'],
            ]);
        } catch (TelegramError) {
        }
    }

    private function persistEncryptedPaymentSystem(
        int $user,
        array $session,
        string $provider,
        string $sealed,
        string $checkoutKey,
        string $checkoutSecret = '',
        array $checkoutExtra = [],
    ): void {
        if (($session['mode'] ?? 'create') === 'edit') {
            $id = (int) ($session['id'] ?? 0);
            $system = $this->paymentSystemById($id);
            if (! $system || $system['provider'] !== $provider) {
                $this->saveSession($user, null);
                $this->checkoutSettings($user);

                return;
            }
            $this->query('UPDATE bot_payment_systems SET credentials = ? WHERE {{store}} = store_id AND id = ?', [$sealed, $id]);
        } else {
            $meta = self::PAYMENT_SYSTEM_TYPES[$provider];
            $id = $this->transaction(function () use ($provider, $meta, $sealed): int {
                $publicId = $this->generatePublicId('ps_', 'payment_systems');
                $this->query(
                    'INSERT INTO bot_payment_systems (store_id, id, public_id, provider, title, default_currency, currencies, credentials, created_at)
                     VALUES ({{store}}, {{next:payment_systems}}, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $publicId,
                        $provider,
                        $meta['default_title'],
                        $meta['default_currency'],
                        json_encode([$meta['default_currency']], JSON_THROW_ON_ERROR),
                        $sealed,
                        time(),
                    ],
                );

                return (int) $this->database->lastInsertId();
            });
        }
        if ($this->checkout !== null) {
            $this->checkout->saveProvider($provider, $checkoutKey, $checkoutSecret, $checkoutExtra);
        }
        $this->paymentSystemCard($user, $id);
    }

    private function saveCryptoBotToken(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $token = trim($text);
        if (! preg_match('/^[0-9]{1,18}:[A-Za-z0-9_-]{20,128}$/D', $token)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:crypto';
            $this->send($user, $this->adminUi($user, 'pay_crypto_token_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $this->persistEncryptedPaymentSystem($user, $session, 'crypto', $this->sealPaymentSystemToken($token), $token);
    }

    private function beginCoinPaymentsCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:crypto')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_coinpayments_keys', 'mode' => 'create']);
        $this->sendCoinPaymentsInstructionPrompt($user, 0, 'ps_cat:crypto');
    }

    private function sendCoinPaymentsInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $kycWord = $this->adminUi($user, 'pay_coinpayments_kyc_link_text');
        $integrationsWord = $this->adminUi($user, 'pay_coinpayments_integrations_link_text');
        $extraLinks = [];
        if ($kycWord !== '') {
            $extraLinks[$kycWord] = 'https://dash.coinpayments.net';
        }
        if ($integrationsWord !== '') {
            $extraLinks[$integrationsWord] = 'https://dash.coinpayments.net';
        }

        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_coinpayments_step_keys_edit' : 'pay_coinpayments_step_keys',
            'pay_coinpayments_bold_terms',
            $this->coinpaymentsWebhookUrl(),
            'CoinPayments',
            'https://www.coinpayments.net',
            $cancelAction,
            '4f8b9d2e-1234-5678-9abc-def012345678:Xk8qV2mL9pT4rZ7wYc3NfH6sJb1Dg5Ua',
            $extraLinks,
        );
    }

    private function saveCoinPaymentsCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $raw = trim($text);
        $parts = explode(':', $raw);
        $clientId = isset($parts[0]) ? trim($parts[0]) : '';
        $secret = isset($parts[1]) ? trim($parts[1]) : '';
        $validClientId = preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $clientId) === 1
            || preg_match('/^[A-Za-z0-9_-]{12,128}$/D', $clientId) === 1;
        if (count($parts) !== 2
            || str_contains($raw, "\n")
            || ! $validClientId
            || ! preg_match('/^[^\s:]{12,255}$/D', $secret)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:crypto';
            $this->send($user, $this->adminUi($user, 'pay_coinpayments_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $sealed = $this->sealCoinPaymentsCredentials(['apiKey' => $clientId, 'secret' => $secret]);
        $this->persistEncryptedPaymentSystem($user, $session, 'coinpayments', $sealed, $clientId, $secret);
    }

    private function beginCryptomusCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:crypto')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_cryptomus_keys', 'mode' => 'create']);
        $this->sendCryptomusInstructionPrompt($user, 0, 'ps_cat:crypto');
    }

    private function sendCryptomusInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_cryptomus_step_keys_edit' : 'pay_cryptomus_step_keys',
            'pay_cryptomus_bold_terms',
            $this->cryptomusWebhookUrl(),
            'Cryptomus',
            'https://cryptomus.com/',
            $cancelAction,
            'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx:xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
        );
    }

    private function saveCryptomusCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $raw = trim($text);
        $parts = explode(':', $raw, 2);
        $merchantId = isset($parts[0]) ? trim($parts[0]) : '';
        $apiKey = isset($parts[1]) ? trim($parts[1]) : '';
        $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
            ? 'ps_view:'.(int) $session['id']
            : 'ps_cat:crypto';

        if (count($parts) !== 2
            || str_contains($raw, "\n")
            || ! CryptomusGateway::isValidMerchantId($merchantId)
            || ! preg_match('/^[^\s:]{16,255}$/D', $apiKey)) {
            $this->send($user, $this->adminUi($user, 'pay_cryptomus_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }

        // Validate credentials via read-only POST /v1/payment/services before saving/activating.
        $check = CryptomusGateway::validateCredentials(
            ['apiKey' => $merchantId, 'secret' => $apiKey],
            $this->paymentHttpRequest(),
        );
        if (! $check['ok']) {
            $this->send($user, $this->adminUi($user, 'pay_cryptomus_validate_failed', [
                'error' => (string) ($check['error'] ?? 'Invalid credentials'),
            ]), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }

        $sealed = $this->sealCryptomusCredentials(['apiKey' => $merchantId, 'secret' => $apiKey]);
        $this->persistEncryptedPaymentSystem($user, $session, 'cryptomus', $sealed, $merchantId, $apiKey);
    }

    private function beginProviderKeysEdit(int $user, int $id): void
    {
        $system = $this->paymentSystemById($id);
        if (! $system || ! in_array($system['provider'], ['coinpayments', 'cryptomus', 'stripe', 'wayforpay', 'paypal', 'freedompay_kz', 'freedompay_kg', 'freedompay_uz', 'yoomoney', 'robokassa_kz'], true)) {
            $this->checkoutSettings($user);

            return;
        }
        if (! $this->requireProjectKey($user, "ps_view:{$id}")) {
            return;
        }
        if ($system['provider'] === 'coinpayments') {
            $this->saveSession($user, ['type' => 'ps_coinpayments_keys', 'mode' => 'edit', 'id' => $id]);
            $this->sendCoinPaymentsInstructionPrompt($user, $id, "ps_view:{$id}");

            return;
        }
        if ($system['provider'] === 'cryptomus') {
            $this->saveSession($user, ['type' => 'ps_cryptomus_keys', 'mode' => 'edit', 'id' => $id]);
            $this->sendCryptomusInstructionPrompt($user, $id, "ps_view:{$id}");

            return;
        }
        if ($system['provider'] === 'wayforpay') {
            $this->saveSession($user, ['type' => 'ps_wayforpay_keys', 'mode' => 'edit', 'id' => $id]);
            $this->sendWayForPayInstructionPrompt($user, $id, "ps_view:{$id}");

            return;
        }
        if ($system['provider'] === 'paypal') {
            $this->saveSession($user, ['type' => 'ps_paypal_keys', 'mode' => 'edit', 'id' => $id]);
            $this->sendPayPalInstructionPrompt($user, $id, "ps_view:{$id}");

            return;
        }
        if ($system['provider'] === 'freedompay_kz') {
            $this->saveSession($user, ['type' => 'ps_freedompay_kz_keys', 'mode' => 'edit', 'id' => $id]);
            $this->sendFreedomPayKzInstructionPrompt($user, $id, "ps_view:{$id}");

            return;
        }
        if ($system['provider'] === 'freedompay_kg') {
            $this->saveSession($user, ['type' => 'ps_freedompay_kg_keys', 'mode' => 'edit', 'id' => $id]);
            $this->sendFreedomPayKgInstructionPrompt($user, $id, "ps_view:{$id}");

            return;
        }
        if ($system['provider'] === 'freedompay_uz') {
            $this->saveSession($user, ['type' => 'ps_freedompay_uz_keys', 'mode' => 'edit', 'id' => $id]);
            $this->sendFreedomPayUzInstructionPrompt($user, $id, "ps_view:{$id}");

            return;
        }
        if ($system['provider'] === 'yoomoney') {
            $this->saveSession($user, ['type' => 'ps_yoomoney_keys', 'mode' => 'edit', 'id' => $id]);
            $this->sendYooMoneyInstructionPrompt($user, $id, "ps_view:{$id}");

            return;
        }
        if ($system['provider'] === 'robokassa_kz') {
            $this->saveSession($user, ['type' => 'ps_robokassa_kz_keys', 'mode' => 'edit', 'id' => $id]);
            $this->sendRobokassaKzInstructionPrompt($user, $id, "ps_view:{$id}");

            return;
        }
        $this->saveSession($user, ['type' => 'ps_stripe_keys', 'mode' => 'edit', 'id' => $id]);
        $this->sendStripeInstructionPrompt($user, $id, "ps_view:{$id}");
    }

    private function beginStripeCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:services')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_stripe_keys', 'mode' => 'create']);
        $this->sendStripeInstructionPrompt($user, 0, 'ps_cat:services');
    }

    private function sendStripeInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_stripe_step_keys_edit' : 'pay_stripe_step_keys',
            'pay_stripe_bold_terms',
            $this->stripeWebhookUrl(),
            'Stripe',
            'https://dashboard.stripe.com',
            $cancelAction,
            "sk_live_51ExampleKey1234567890\nwhsec_ExampleSecret1234567890",
        );
    }

    private function saveStripeCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R+/', trim($text)) ?: []), static fn (string $line): bool => $line !== ''));
        $apiKey = $lines[0] ?? '';
        $whsec = $lines[1] ?? '';
        if (count($lines) !== 2
            || ! preg_match('/\A(?:sk|rk)_live_[A-Za-z0-9_]{6,255}\z/D', $apiKey)
            || ! preg_match('/\Awhsec_[A-Za-z0-9_]{6,255}\z/D', $whsec)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:services';
            $this->send($user, $this->adminUi($user, 'pay_stripe_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $sealed = $this->sealStripeCredentials(['apiKey' => $apiKey, 'secret' => $whsec]);
        $this->persistEncryptedPaymentSystem($user, $session, 'stripe', $sealed, $apiKey, $whsec);
    }

    private function beginWayForPayCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:services')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_wayforpay_keys', 'mode' => 'create']);
        $this->sendWayForPayInstructionPrompt($user, 0, 'ps_cat:services');
    }

    private function sendWayForPayInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_wayforpay_step_keys_edit' : 'pay_wayforpay_step_keys',
            'pay_wayforpay_bold_terms',
            $this->wayforpayWebhookUrl(),
            'WayForPay',
            'https://wayforpay.com',
            $cancelAction,
            'fitness24x7.ua:fitness24x7_ua:4e0568fbdc8c87ed2a8a464c771bc3e3e39c290d',
        );
    }

    private function saveWayForPayCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $raw = trim($text);
        if (preg_match('/^https?:\/\/([^\/:\s]+)(?:\/[^:\s]*)?:(.+)$/iD', $raw, $schemeMatch)) {
            $raw = $schemeMatch[1].':'.$schemeMatch[2];
        }
        $parts = explode(':', $raw);
        $domain = isset($parts[0]) ? strtolower(trim($parts[0], "/ \t\n\r")) : '';
        $login = isset($parts[1]) ? trim($parts[1]) : '';
        $secret = isset($parts[2]) ? trim($parts[2]) : '';
        if (count($parts) !== 3
            || str_contains($raw, "\n")
            || ! preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/iD', $domain)
            || ! preg_match('/^[A-Za-z0-9._-]{3,128}$/D', $login)
            || ! preg_match('/^[A-Za-z0-9_-]{8,255}$/D', $secret)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:services';
            $this->send($user, $this->adminUi($user, 'pay_wayforpay_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $sealed = $this->sealWayForPayCredentials(['apiKey' => $login, 'secret' => $secret, 'domain' => $domain]);
        $this->persistEncryptedPaymentSystem($user, $session, 'wayforpay', $sealed, $login, $secret, ['domain' => $domain]);
    }

    private function beginPayPalCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:services')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_paypal_keys', 'mode' => 'create']);
        $this->sendPayPalInstructionPrompt($user, 0, 'ps_cat:services');
    }

    private function sendPayPalInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_paypal_step_keys_edit' : 'pay_paypal_step_keys',
            'pay_paypal_bold_terms',
            $this->paypalWebhookUrl(),
            'PayPal',
            'https://developer.paypal.com/dashboard/applications/live',
            $cancelAction,
            'AbhlelxTb7rOnHLNCdBJbdIEzY5MyKnkSV7rpMipkzGzl3H3JammYUfurspOhfZkOMPsLYK99De5WkD3:MLdfDqcBGWHUF7OGrE6kWegd253003mHafr3KIx4dhj5xeQxCek0Lw5DcturtbHZ0bOzxSTTrGvKhk3O',
        );
    }

    private function savePayPalCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $raw = trim($text);
        $parts = explode(':', $raw);
        $clientId = isset($parts[0]) ? trim($parts[0]) : '';
        $secret = isset($parts[1]) ? trim($parts[1]) : '';
        if (count($parts) !== 2
            || str_contains($raw, "\n")
            || ! preg_match('/^[A-Za-z0-9_-]{10,255}$/D', $clientId)
            || ! preg_match('/^[A-Za-z0-9_-]{10,255}$/D', $secret)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:services';
            $this->send($user, $this->adminUi($user, 'pay_paypal_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $sealed = $this->sealPayPalCredentials(['apiKey' => $clientId, 'secret' => $secret]);
        $this->persistEncryptedPaymentSystem($user, $session, 'paypal', $sealed, $clientId, $secret);
    }

    private function beginFreedomPayKzCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:services')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_freedompay_kz_keys', 'mode' => 'create']);
        $this->sendFreedomPayKzInstructionPrompt($user, 0, 'ps_cat:services');
    }

    private function sendFreedomPayKzInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_freedompay_kz_step_keys_edit' : 'pay_freedompay_kz_step_keys',
            'pay_freedompay_kz_bold_terms',
            $this->freedompayKzWebhookUrl(),
            'FreedomPay KZ',
            'https://my.freedompay.kz',
            $cancelAction,
            '548712:Xk8qV2mL9pT4rZ7w',
        );
    }

    private function saveFreedomPayKzCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $raw = trim($text);
        $parts = explode(':', $raw);
        $merchantId = isset($parts[0]) ? ltrim(trim($parts[0]), '#') : '';
        $secret = isset($parts[1]) ? trim($parts[1]) : '';
        if (count($parts) !== 2
            || str_contains($raw, "\n")
            || ! preg_match('/^[0-9]{1,20}$/D', $merchantId)
            || ! preg_match('/^[A-Za-z0-9_-]{8,255}$/D', $secret)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:services';
            $this->send($user, $this->adminUi($user, 'pay_freedompay_kz_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $sealed = $this->sealFreedomPayKzCredentials(['apiKey' => $merchantId, 'secret' => $secret]);
        $this->persistEncryptedPaymentSystem($user, $session, 'freedompay_kz', $sealed, $merchantId, $secret);
    }

    private function beginFreedomPayKgCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:services')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_freedompay_kg_keys', 'mode' => 'create']);
        $this->sendFreedomPayKgInstructionPrompt($user, 0, 'ps_cat:services');
    }

    private function sendFreedomPayKgInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_freedompay_kg_step_keys_edit' : 'pay_freedompay_kg_step_keys',
            'pay_freedompay_kg_bold_terms',
            $this->freedompayKgWebhookUrl(),
            'FreedomPay KG',
            'https://my.freedompay.kg',
            $cancelAction,
            '548712:Xk8qV2mL9pT4rZ7w',
        );
    }

    private function saveFreedomPayKgCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $raw = trim($text);
        $parts = explode(':', $raw);
        $merchantId = isset($parts[0]) ? ltrim(trim($parts[0]), '#') : '';
        $secret = isset($parts[1]) ? trim($parts[1]) : '';
        if (count($parts) !== 2
            || str_contains($raw, "\n")
            || ! preg_match('/^[0-9]{1,20}$/D', $merchantId)
            || ! preg_match('/^[A-Za-z0-9_-]{8,255}$/D', $secret)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:services';
            $this->send($user, $this->adminUi($user, 'pay_freedompay_kg_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $sealed = $this->sealFreedomPayKgCredentials(['apiKey' => $merchantId, 'secret' => $secret]);
        $this->persistEncryptedPaymentSystem($user, $session, 'freedompay_kg', $sealed, $merchantId, $secret);
    }

    private function beginFreedomPayUzCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:services')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_freedompay_uz_keys', 'mode' => 'create']);
        $this->sendFreedomPayUzInstructionPrompt($user, 0, 'ps_cat:services');
    }

    private function sendFreedomPayUzInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_freedompay_uz_step_keys_edit' : 'pay_freedompay_uz_step_keys',
            'pay_freedompay_uz_bold_terms',
            $this->freedompayUzWebhookUrl(),
            'FreedomPay UZ',
            'https://my.freedompay.uz',
            $cancelAction,
            '548712:Xk8qV2mL9pT4rZ7w',
        );
    }

    private function saveFreedomPayUzCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $raw = trim($text);
        $parts = explode(':', $raw);
        $merchantId = isset($parts[0]) ? ltrim(trim($parts[0]), '#') : '';
        $secret = isset($parts[1]) ? trim($parts[1]) : '';
        if (count($parts) !== 2
            || str_contains($raw, "\n")
            || ! preg_match('/^[0-9]{1,20}$/D', $merchantId)
            || ! preg_match('/^[A-Za-z0-9_-]{8,255}$/D', $secret)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:services';
            $this->send($user, $this->adminUi($user, 'pay_freedompay_uz_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $sealed = $this->sealFreedomPayUzCredentials(['apiKey' => $merchantId, 'secret' => $secret]);
        $this->persistEncryptedPaymentSystem($user, $session, 'freedompay_uz', $sealed, $merchantId, $secret);
    }

    private function beginYooMoneyCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:services')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_yoomoney_keys', 'mode' => 'create']);
        $this->sendYooMoneyInstructionPrompt($user, 0, 'ps_cat:services');
    }

    private function sendYooMoneyInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_yoomoney_step_keys_edit' : 'pay_yoomoney_step_keys',
            'pay_yoomoney_bold_terms',
            $this->yoomoneyWebhookUrl(),
            'ЮMoney',
            'https://yoomoney.ru',
            $cancelAction,
            '4111116744723509:tKuSM410BmG97Qp3gl7G6HJ3',
            [
                $this->adminUi($user, 'pay_yoomoney_notifications_link_text') => 'https://yoomoney.ru/transfer/myservices/http-notification',
            ],
        );
    }

    private function saveYooMoneyCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $raw = trim($text);
        $parts = explode(':', $raw);
        $wallet = isset($parts[0]) ? trim($parts[0]) : '';
        $secret = isset($parts[1]) ? trim($parts[1]) : '';
        if (count($parts) !== 2
            || str_contains($raw, "\n")
            || ! preg_match('/^[0-9]{11,20}$/D', $wallet)
            || ! preg_match('/^[A-Za-z0-9+\/=_-]{8,255}$/D', $secret)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:services';
            $this->send($user, $this->adminUi($user, 'pay_yoomoney_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $sealed = $this->sealYooMoneyCredentials(['apiKey' => $wallet, 'secret' => $secret]);
        $this->persistEncryptedPaymentSystem($user, $session, 'yoomoney', $sealed, $wallet, $secret);
    }

    private function beginRobokassaKzCreate(int $user): void
    {
        if (! $this->requireProjectKey($user, 'ps_cat:services')) {
            return;
        }
        $this->saveSession($user, ['type' => 'ps_robokassa_kz_keys', 'mode' => 'create']);
        $this->sendRobokassaKzInstructionPrompt($user, 0, 'ps_cat:services');
    }

    private function sendRobokassaKzInstructionPrompt(int $user, int $id, string $cancelAction): void
    {
        $this->sendProviderGuide(
            $user,
            $id > 0 ? 'pay_robokassa_kz_step_keys_edit' : 'pay_robokassa_kz_step_keys',
            'pay_robokassa_kz_bold_terms',
            $this->robokassaKzWebhookUrl(),
            'Robokassa KZ',
            'https://robokassa.kz',
            $cancelAction,
            'fitness24x7:mWEE8kjUMQSI6Ts9b92L:t1rjI0YUCGX01FA5eXaZ',
        );
    }

    private function saveRobokassaKzCredentials(int $user, array $session, array $message, string $text): void
    {
        $this->deleteAdminCredentialMessage($user, $message, $text);
        if ($this->cryptoProjectKey() === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_need_project_key'));

            return;
        }
        $raw = trim($text);
        $parts = explode(':', $raw);
        $login = isset($parts[0]) ? trim($parts[0]) : '';
        $password1 = isset($parts[1]) ? trim($parts[1]) : '';
        $password2 = isset($parts[2]) ? trim($parts[2]) : '';
        if (count($parts) !== 3
            || str_contains($raw, "\n")
            || ! preg_match('/^[A-Za-z0-9._-]{2,128}$/D', $login)
            || ! preg_match('/^\S{6,255}$/D', $password1)
            || ! preg_match('/^\S{6,255}$/D', $password2)) {
            $cancelAction = ($session['mode'] ?? 'create') === 'edit' && ! empty($session['id'])
                ? 'ps_view:'.(int) $session['id']
                : 'ps_cat:services';
            $this->send($user, $this->adminUi($user, 'pay_robokassa_kz_keys_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancelAction)],
            ]);

            return;
        }
        $sealed = $this->sealRobokassaKzCredentials(['apiKey' => $login, 'secret' => $password1, 'extra1' => $password2]);
        $this->persistEncryptedPaymentSystem($user, $session, 'robokassa_kz', $sealed, $login, $password1, ['extra1' => $password2]);
    }

    private function manualOpenChatButton(int $adminUser, int $buyerId, ?string $username): array
    {
        $clean = trim((string) $username, "@ \t\n\r");
        $url = $clean !== '' ? "https://t.me/{$clean}" : "tg://user?id={$buyerId}";

        return ['text' => $this->adminUi($adminUser, 'btn_manual_open_chat'), 'url' => $url];
    }

    private function updateManualReviewMessage(int $user, string $statusLine, array $openChatRow): void
    {
        $msg = $this->callbackMessage;
        $msgId = is_array($msg) && is_int($msg['message_id'] ?? null) ? $msg['message_id'] : null;
        if ($msgId === null) {
            $this->send($user, $statusLine, $openChatRow);

            return;
        }
        $isCaption = array_key_exists('caption', $msg)
            || isset($msg['photo'])
            || isset($msg['document'])
            || isset($msg['video'])
            || isset($msg['animation'])
            || isset($msg['audio'])
            || isset($msg['voice']);
        $baseText = (string) ($isCaption ? ($msg['caption'] ?? '') : ($msg['text'] ?? ''));
        $updatedText = $baseText !== '' ? "{$baseText}\n\n{$statusLine}" : $statusLine;
        $limit = $isCaption ? 1024 : 4096;
        if (mb_strlen($updatedText) > $limit) {
            $updatedText = mb_substr($updatedText, 0, $limit);
        }
        $params = [
            'chat_id' => $user,
            'message_id' => $msgId,
            ($isCaption ? 'caption' : 'text') => $updatedText,
            'reply_markup' => ['inline_keyboard' => $openChatRow],
        ];
        $entitiesKey = $isCaption ? 'caption_entities' : 'entities';
        if (is_array($msg[$entitiesKey] ?? null) && $msg[$entitiesKey] !== []) {
            $params[$entitiesKey] = $msg[$entitiesKey];
        }
        try {
            ($this->control ?? $this->api)($isCaption ? 'editMessageCaption' : 'editMessageText', $params);
        } catch (TelegramError $exception) {
            if (! in_array($exception->getCode(), [400, 403], true)) {
                throw $exception;
            }
        }
    }

    private function reviewManualOrder(int $user, int $orderId, bool $approve): void
    {
        $result = $this->transaction(function () use ($user, $orderId, $approve): array {
            $order = $this->row('SELECT * FROM {{read:manual_orders}} WHERE id = ?', [$orderId]);
            if (! $order) {
                return ['status' => 'missing'];
            }
            if ($order['state'] !== 'pending') {
                return ['status' => 'already', 'order' => $order];
            }
            $now = time();
            $newState = $approve ? 'paid' : 'rejected';
            $this->query(
                "UPDATE bot_manual_orders SET state = ?, reviewed_at = ?, reviewed_by = ?
                 WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                [$newState, $now, $user, $orderId],
            );
            $order['state'] = $newState;
            if ($approve) {
                \App\Services\Bot\Platform\RevenueLimitService::recordPaid(
                    $this->database->storeId ?? 0,
                    'manual_orders',
                    (string) $orderId,
                    (int) $order['amount'],
                    (string) $order['currency'],
                    $now,
                );
                if (! empty($order['promo_id'])) {
                    $this->query(
                        'UPDATE bot_promo_codes SET uses = uses + 1 WHERE {{store}} = store_id AND id = ?',
                        [(int) $order['promo_id']],
                    );
                }
                $product = $this->getProduct((int) $order['product_id']);
                $tariff = $this->getTariff((int) $order['tariff_id']);
                if ($product !== null) {
                    $this->grantProductAccess(
                        (int) $order['user_id'],
                        $product,
                        $tariff,
                        "manual_order:{$orderId}",
                        $now,
                        (int) $order['days'],
                        'purchase',
                        "manual_purchase:{$orderId}",
                    );
                }
                $courseId = $product !== null
                    ? ($this->tariffEffectiveCourseIds((int) $product['id'], (int) $order['tariff_id'])[0] ?? 0)
                    : 0;
                $buyerRow = $this->row('SELECT email FROM {{read:subscribers}} WHERE user_id = ?', [(int) $order['user_id']]);
                ServiceNotifications::coursePaid(
                    $this->database->storeId ?? 0,
                    $orderId,
                    $courseId,
                    'manual',
                    $buyerRow['email'] ?? null,
                    (int) $order['amount'],
                    (string) $order['currency'],
                    'manual_bot',
                );
            }

            return ['status' => $newState, 'order' => $order];
        });

        if ($result['status'] === 'missing') {
            $this->answerCallbackAlert($this->adminUi($user, 'manual_order_not_found'), true);

            return;
        }
        $order = $result['order'];
        $buyerId = (int) $order['user_id'];
        $openChatRow = [[$this->manualOpenChatButton($user, $buyerId, $order['username'] ?? null)]];

        if ($result['status'] === 'already') {
            $statusKey = $order['state'] === 'paid' ? 'manual_order_already_paid' : 'manual_order_already_rejected';
            $statusLine = $this->adminUi($user, $statusKey, ['id' => $orderId]);
            $this->answerCallbackAlert($statusLine, true);
            $this->updateManualReviewMessage($user, $statusLine, $openChatRow);

            return;
        }

        if ($result['status'] === 'paid') {
            $statusLine = $this->adminUi($user, 'manual_order_approved_alert', ['id' => $orderId]);
            $this->answerCallbackAlert($statusLine);
            $this->updateManualReviewMessage($user, $statusLine, $openChatRow);
            if ($this->hasBot()) {
                try {
                    $this->asBuyerBot(function () use ($buyerId): void {
                        $this->sendSlot($buyerId, 'payment_received', $this->ui($buyerId, 'payment_received'), $this->afterProductAccessButtons($buyerId));
                    });
                } catch (TelegramError $exception) {
                    if (! in_array($exception->getCode(), [400, 403], true)) {
                        throw $exception;
                    }
                }
            }

            return;
        }

        $statusLine = $this->adminUi($user, 'manual_order_rejected_alert', ['id' => $orderId]);
        $this->answerCallbackAlert($statusLine);
        $this->updateManualReviewMessage($user, $statusLine, $openChatRow);
        if ($this->hasBot()) {
            $product = $this->getProduct((int) $order['product_id']);
            $tariff = $this->getTariff((int) $order['tariff_id']);
            $amountText = $this->formatMoneyAmount((string) $order['currency'], (int) $order['amount']);
            try {
                $this->asBuyerBot(function () use ($buyerId, $order, $product, $tariff, $amountText): void {
                    $buttons = [];
                    if ($tariff && $product && $product['published'] && $tariff['enabled']) {
                        $buttons[] = [$this->button($this->ui($buyerId, 'manual_btn_retry'), "tariff:{$order['tariff_id']}")];
                    }
                    $buttons[] = [$this->button($this->ui($buyerId, 'support'), 'support')];
                    $this->send($buyerId, $this->ui($buyerId, 'manual_payment_rejected', [
                        'product' => $product['title'] ?? ('#'.$order['product_id']),
                        'tariff' => $tariff['title'] ?? ('#'.$order['tariff_id']),
                        'payment' => (string) $order['payment_title'],
                        'amount' => $amountText,
                    ]), $buttons);
                });
            } catch (TelegramError $exception) {
                if (! in_array($exception->getCode(), [400, 403], true)) {
                    throw $exception;
                }
            }
        }
    }

    private function manualOrderCard(int $user, int $orderId): void
    {
        $order = $this->row('SELECT * FROM {{read:manual_orders}} WHERE id = ?', [$orderId]);
        if (! $order) {
            return;
        }
        $product = $this->getProduct((int) $order['product_id']);
        $tariff = $this->getTariff((int) $order['tariff_id']);
        $stateLabel = $order['state'] === 'pending'
            ? $this->adminUi($user, 'order_manual_review')
            : $this->externalState($user, $order['state']);
        $paymentText = $order['payment_title'].' · '.$this->formatMoneyAmount((string) $order['currency'], (int) $order['amount']);
        $title = trim(($product['title'] ?? ('#'.$order['product_id'])).' — '.($tariff['title'] ?? ('#'.$order['tariff_id'])));
        $text = $this->adminUi($user, 'ext_order_card', [
            'id' => $orderId,
            'title' => $title,
            'payment' => $paymentText,
            'state' => $stateLabel,
        ]).$this->adminUi($user, 'ext_claimed_by', ['user' => $order['user_id']]);
        if (($order['receipt_text'] ?? '') !== '') {
            $text .= "\n".$this->adminUi($user, 'manual_admin_receipt_note', ['note' => $order['receipt_text']]);
        }
        $buttons = [[$this->manualOpenChatButton($user, (int) $order['user_id'], $order['username'] ?? null)]];
        if ($order['state'] === 'pending') {
            $buttons[] = [
                $this->button($this->adminUi($user, 'btn_manual_confirm_pay'), "manual_ok:{$orderId}"),
                $this->button($this->adminUi($user, 'btn_manual_decline_pay'), "manual_no:{$orderId}"),
            ];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_to_orders'), "tariff_orders:{$order['tariff_id']}.0")];
        $this->send($user, $text, $buttons);
    }

    private function providerOrderCard(int $user, string $table, int $orderId): void
    {
        $order = $this->row("SELECT * FROM {{read:{$table}}} WHERE id = ?", [$orderId]);
        if (! $order) {
            return;
        }
        $product = $this->getProduct((int) $order['product_id']);
        $tariff = $this->getTariff((int) $order['tariff_id']);
        $subscriber = $this->row('SELECT username FROM {{read:subscribers}} WHERE user_id = ?', [(int) $order['user_id']]);
        $amountText = $this->formatMoneyAmount((string) $order['currency'], (int) $order['amount']);
        if (! empty($order['source_currency']) && ! empty($order['source_amount']) && $order['source_currency'] !== $order['currency']) {
            $amountText .= ' ('.$this->formatMoneyAmount((string) $order['source_currency'], (int) $order['source_amount']).')';
        }
        $paymentText = $order['payment_title'].' · '.$amountText;
        $title = trim(($product['title'] ?? ('#'.$order['product_id'])).' — '.($tariff['title'] ?? ('#'.$order['tariff_id'])));
        $text = $this->adminUi($user, 'ext_order_card', [
            'id' => $orderId,
            'title' => $title,
            'payment' => $paymentText,
            'state' => $this->externalState($user, (string) $order['state']),
        ]).$this->adminUi($user, 'ext_claimed_by', ['user' => $order['user_id']]);
        $buttons = [
            [$this->manualOpenChatButton($user, (int) $order['user_id'], $subscriber['username'] ?? null)],
            [$this->button($this->adminUi($user, 'btn_to_orders'), "tariff_orders:{$order['tariff_id']}.0")],
        ];
        $this->send($user, $text, $buttons);
    }

    private function cryptoOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'crypto_orders', $orderId);
    }

    private function coinpaymentsOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'coinpayments_orders', $orderId);
    }

    private function cryptomusOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'cryptomus_orders', $orderId);
    }

    private function stripeOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'stripe_orders', $orderId);
    }

    private function wayforpayOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'wayforpay_orders', $orderId);
    }

    private function paypalOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'paypal_orders', $orderId);
    }

    private function freedompayKzOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'freedompay_kz_orders', $orderId);
    }

    private function freedompayKgOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'freedompay_kg_orders', $orderId);
    }

    private function freedompayUzOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'freedompay_uz_orders', $orderId);
    }

    private function yoomoneyOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'yoomoney_orders', $orderId);
    }

    private function robokassaKzOrderCard(int $user, int $orderId): void
    {
        $this->providerOrderCard($user, 'robokassa_kz_orders', $orderId);
    }

    private function externalState(int $user, string $state): string
    {
        return $this->adminUi($user, match ($state) {
            'paid', 'refunded', 'revoked', 'expired', 'rejected' => 'order_'.$state,
            default => 'order_pending',
        });
    }

    private function externalOrders(int $user, int $course, int $page): void
    {
        if (! $this->checkout || ! $this->getCourse($course)) {
            return;
        }
        $limit = BotConfig::PAGE + 1;
        $orders = $this->checkout->orders($course, $limit, $page * BotConfig::PAGE);
        $buttons = [];
        foreach (array_slice($orders, 0, BotConfig::PAGE) as $order) {
            $state = $order['state'] === 'pending' && $order['transfer_reference'] !== null
                ? $this->adminUi($user, 'order_manual_review') : $this->externalState($user, $order['state']);
            $label = match ($order['provider']) {
                'promo' => $this->adminUi($user, 'order_promo_provider'),
                default => CheckoutService::PROVIDERS[$order['provider']],
            };
            $buttons[] = [$this->button("#{$order['id']} · {$label} · {$state}", "ext_order:{$order['id']}")];
        }
        $back = [$this->button($this->adminUi($user, 'btn_to_ext_course'), "ext_course:{$course}")];
        $this->send($user, $this->adminUi($user, $orders ? 'ext_orders_title' : 'ext_orders_empty'),
            $this->pages($user, $buttons, "ext_orders:{$course}.", $page, count($orders) === $limit, $back, true));
    }

    private function externalOrder(int $user, int $id, string $action): void
    {
        $order = $this->checkout?->order($id);
        if (! $order) {
            return;
        }
        $back = ! empty($order['tariff_id'])
            ? [$this->button($this->adminUi($user, 'btn_to_orders'), "tariff_orders:{$order['tariff_id']}.0")]
            : [$this->button($this->adminUi($user, 'btn_to_orders'), "ext_orders:{$order['course_id']}.0")];
        if ($action === 'ext_revoke' && $order['state'] === 'paid') {
            $this->send($user, $this->adminUi($user, 'ext_revoke_prompt', ['id' => $id]), [
                [$this->button($this->adminUi($user, 'btn_confirm_revoke'), "ext_confirm:{$id}")], $back,
            ]);

            return;
        }
        if ($action === 'ext_confirm') {
            $this->transaction(function () use ($id): void {
                $revoked = $this->checkout->revoke($id);
                if ($revoked) {
                    $this->revokeExternalAccess($revoked, false);
                }
            });
            $order = $this->checkout->order($id);
        }
        if ($order['provider'] === 'manual' && $order['state'] === 'pending' && $order['transfer_reference'] !== null) {
            if (in_array($action, ['ext_manual_ok', 'ext_manual_no'], true)) {
                $approve = $action === 'ext_manual_ok';
                $message = $this->adminUi($user, $approve ? 'ext_manual_ok_q' : 'ext_manual_no_q');
                $confirm = $approve ? "ext_manual_paid:{$id}" : "ext_manual_reject:{$id}";
                $this->send($user, $message, [[$this->button($this->adminUi($user, 'btn_confirm_yes'), $confirm)], $back]);

                return;
            }
            if (in_array($action, ['ext_manual_paid', 'ext_manual_reject'], true)) {
                $this->checkout->reviewTransfer($id, $action === 'ext_manual_paid');
                $order = $this->checkout->order($id);
            }
        }
        $payment = match ($order['provider']) {
            'test' => CheckoutService::PROVIDERS['test'],
            'promo' => $this->adminUi($user, 'order_promo_provider'),
            default => CheckoutService::PROVIDERS[$order['provider']].' · '.CheckoutService::textAmount($order['cents']).' '.$order['currency'],
        };
        $text = $this->adminUi($user, 'ext_order_card', [
            'id' => $id,
            'title' => $order['course_title'],
            'payment' => $payment,
            'state' => $this->externalState($user, $order['state']),
        ]);
        $text .= $order['claimed_by'] === null
            ? $this->adminUi($user, 'ext_not_claimed')
            : $this->adminUi($user, 'ext_claimed_by', ['user' => $order['claimed_by']]);
        $buttons = $order['state'] === 'paid' ? [[$this->button($this->adminUi($user, 'btn_revoke_access'), "ext_revoke:{$id}")]] : [];
        if ($order['transfer_reference'] !== null) {
            $text .= $this->adminUi($user, 'ext_transfer_ref', ['ref' => $order['transfer_reference']]);
            if ($order['state'] === 'pending') {
                $buttons[] = [
                    $this->button($this->adminUi($user, 'btn_manual_approve'), "ext_manual_ok:{$id}"),
                    $this->button($this->adminUi($user, 'btn_manual_reject'), "ext_manual_no:{$id}"),
                ];
            }
        }
        $this->send($user, $text, [...$buttons, $back]);
    }

    private function claimExternalOrder(int $user, string $code): void
    {
        $result = $this->transaction(function () use ($user, $code): ?array {
            $order = $this->checkout?->orderByCode($code);
            if (! $order || $order['state'] !== 'paid' || ($order['claimed_by'] !== null && $order['claimed_by'] !== $user)) {
                return null;
            }

            $course = (int) $order['course_id'];
            $productId = $order['product_id'] !== null ? (int) $order['product_id'] : null;
            if ($order['claimed_by'] === null) {
                $now = time();
                $source = "external:{$order['id']}";
                if ($productId !== null && $product = $this->getProduct($productId)) {
                    $tariff = ! empty($order['tariff_id']) ? $this->getTariff((int) $order['tariff_id']) : null;
                    $this->grantProductAccess($user, $product, $tariff, $source, $now, (int) $order['days'], 'purchase', "external_purchase:{$order['id']}");
                } else {
                    $existing = $this->access($user, $course);
                    $start = max($now, $existing['expires_at'] ?? $now);
                    $this->grant($user, $course, $source, $start, $order['days']);
                    $this->enqueue('purchase', "external_purchase:{$order['id']}", $user, $course, $now);
                }
                $this->checkout->recordClaim($order['id'], $user, $now);
            }

            return ['course' => $course, 'product' => $productId];
        });
        if ($result === null) {
            $this->send($user, $this->ui($user, 'claim_failed'), [
                    [$this->button($this->ui($user, 'support'), 'support')],
                ]);

            return;
        }
        if ($result['product'] !== null) {
            $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), $this->afterProductAccessButtons($user));

            return;
        }
        $this->course($user, $result['course']);
    }

    private function revokeExternalAccess(array $order, bool $refunded): void
    {
        if ($order['gift_id'] !== null) {
            $this->query('DELETE FROM bot_access_grants WHERE {{store}} = store_id AND source = ?', ["gift:{$order['gift_id']}"]);
            $this->query('UPDATE bot_product_subscriptions SET revoked = 1 WHERE {{store}} = store_id AND source = ?', ["gift:{$order['gift_id']}"]);
        }
        if ($order['claimed_by'] === null) {
            return;
        }
        $source = "external:{$order['id']}";
        $this->query('DELETE FROM bot_access_grants WHERE {{store}} = store_id AND user_id = ? AND source = ?',
            [$order['claimed_by'], $source]);
        $this->query('UPDATE bot_product_subscriptions SET revoked = 1 WHERE {{store}} = store_id AND user_id = ? AND source = ?',
            [$order['claimed_by'], $source]);
        if ($refunded) {
            if ($order['product_id'] !== null) {
                foreach ($this->productResourceCourseIds((int) $order['product_id']) as $cId) {
                    $this->enqueue('refund', "external_refund:{$order['id']}:c{$cId}", $order['claimed_by'], $cId, time());
                }
            } else {
                $this->enqueue('refund', "external_refund:{$order['id']}", $order['claimed_by'], $order['course_id'], time());
            }
        }
    }
}
