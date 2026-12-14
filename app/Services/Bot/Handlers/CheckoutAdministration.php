<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Telegram\TelegramError;
use PDO;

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

    private function activePaymentSystemCurrencies(): array
    {
        $currencies = [];
        foreach ($this->paymentSystems() as $system) {
            foreach ($this->paymentSystemCurrencies($system) as $currency) {
                if (! in_array($currency, $currencies, true)) {
                    $currencies[] = $currency;
                }
            }
        }

        return $currencies;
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
            [$this->button($this->adminUi($user, 'btn_back'), 'ext_cfg')],
        ];

        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        $text = $header.$this->adminUi($user, 'pay_ps_add_title');
        $this->send($user, $text, $buttons, entities: $this->boldEntitiesForLines($text, ['🗂', '📁', '💳', '🆕']) ?: null);
    }

    private function createPaymentSystem(int $user, string $provider): void
    {
        if ($provider === 'manual') {
            $this->beginManualPaymentCreate($user);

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
            $currencyRow = [];
            if ($missing !== []) {
                $currencyRow[] = $this->button($this->adminUi($user, 'btn_ps_add_currency'), "ps_cur_add:{$id}");
            }
            if ($active !== []) {
                $currencyRow[] = $this->button($this->adminUi($user, 'btn_ps_del_currency'), "ps_cur_del:{$id}");
            }
            if ($currencyRow !== []) {
                $buttons[] = $currencyRow;
            }
            $buttons[] = [
                $hasMedia
                    ? $this->button($this->adminUi($user, 'btn_prod_media_del'), "ps_media_del:{$id}")
                    : $this->button($this->adminUi($user, 'btn_prod_media_add'), "ps_media_add:{$id}"),
            ];
            $buttons[] = [$this->button($this->adminUi($user, 'btn_prod_preview'), "ps_preview:{$id}")];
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
                if ($amount > 0 && in_array($tariff['currency'], $active, true)) {
                    $matched = $tariff;
                    break;
                }
            }
        }
        if ($matched !== null) {
            $productTitle = (string) $matched['product_title'];
            $tariffTitle = (string) $matched['title'];
            $rawAmount = $matched['kind'] === 'trial' ? (int) $matched['trial_amount'] : (int) $matched['amount'];
            $amountText = $this->formatMoneyAmount((string) $matched['currency'], $rawAmount);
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
        if (count($active) <= 1 && $system['provider'] !== 'manual') {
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
        if (count($missing) <= 1 && $system['provider'] !== 'manual') {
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
        $this->query('DELETE FROM bot_payment_systems WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->checkoutSettings($user);
    }

    private function manualPaymentSystemsForCurrency(string $currency): array
    {
        $matched = [];
        foreach ($this->paymentSystems() as $system) {
            if ($system['provider'] !== 'manual') {
                continue;
            }
            if (in_array($currency, $this->paymentSystemCurrencies($system), true)) {
                $matched[] = $system;
            }
        }

        return $matched;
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
