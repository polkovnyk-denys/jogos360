<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Payments\PaymentGateways;

trait ProductTariffs
{
    private const TARIFF_VISIBILITIES = ['all', 'new', 'purchased', 'active', 'inactive', 'tag'];

    private const TARIFF_CURRENCIES = [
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
        'SOL', 'BLKSWN', 'XTR', 'FREE',
    ];

    private function getTariff(int $id): ?array
    {
        return $this->row('SELECT * FROM {{read:tariffs}} WHERE id = ?', [$id]);
    }

    private function getTariffFolder(int $id): ?array
    {
        return $this->row('SELECT * FROM {{read:tariff_folders}} WHERE id = ?', [$id]);
    }

    private function tariffResourceIds(int $tariffId): array
    {
        return array_map('intval', $this->query(
            'SELECT course_id FROM {{read:tariff_resources}} WHERE tariff_id = ? ORDER BY course_id',
            [$tariffId],
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function tariffEffectiveCourseIds(int $productId, int $tariffId): array
    {
        $specific = array_map('intval', $this->query(
            'SELECT tr.course_id
             FROM {{read:tariff_resources:tr}}
             JOIN {{read:product_resources:pr}} ON pr.course_id = tr.course_id AND pr.product_id = ?
             WHERE tr.tariff_id = ?
             ORDER BY tr.course_id',
            [$productId, $tariffId],
        )->fetchAll(\PDO::FETCH_COLUMN));

        return $specific !== [] ? $specific : $this->productResourceCourseIds($productId);
    }

    private function formatMoneyAmount(string $currency, int $amount): string
    {
        if ($currency === 'FREE' || $amount <= 0) {
            return '';
        }
        if ($currency === 'XTR') {
            return $amount.' ⭐';
        }
        if ($amount % 100 === 0) {
            return intdiv($amount, 100).' '.$currency;
        }

        return CheckoutService::textAmount($amount).' '.$currency;
    }

    private function formatTariffPriceLabel(string $locale, string $currency, int $amount, bool $admin = false): string
    {
        $formatted = $this->formatMoneyAmount($currency, $amount);
        if ($formatted !== '') {
            return $formatted;
        }

        return $admin
            ? BotLocale::adminText($locale, 'tariff_free')
            : BotLocale::text($locale, 'unlimited');
    }

    private function tariffSummaryButtonLabel(string $locale, array $tariff): string
    {
        $days = (int) $tariff['days'];
        $formatted = $this->formatMoneyAmount($tariff['currency'], (int) $tariff['amount']);
        $price = $formatted !== '' ? $formatted : BotLocale::adminText($locale, 'tariff_free');
        $mainTail = $days > 0
            ? BotLocale::duration($locale, $days)." | {$price}"
            : $price;
        if ($tariff['kind'] === 'trial') {
            $trialDays = (int) $tariff['trial_days'];
            $trialFormatted = $this->formatMoneyAmount($tariff['currency'], (int) $tariff['trial_amount']);
            $trialPrice = $trialFormatted !== '' ? $trialFormatted : BotLocale::adminText($locale, 'tariff_free');
            $trialPart = $trialDays > 0
                ? BotLocale::duration($locale, $trialDays)." ({$trialPrice})"
                : $trialPrice;

            return "{$tariff['title']} | {$trialPart} → {$mainTail}";
        }

        return "{$tariff['title']} | {$mainTail}";
    }

    private function availableTariffCurrencies(): array
    {
        return self::TARIFF_CURRENCIES;
    }

    private function tariffCurrencyOptions(bool $forAdmin = true): array
    {
        $items = [];
        foreach ($this->availableTariffCurrencies() as $currency) {
            $items[] = match ($currency) {
                'FREE' => [$forAdmin ? '🎁 Бесплатно' : 'FREE', 'FREE'],
                default => [$this->paymentSystemCurrencyLabel($currency), $currency],
            };
        }

        return array_chunk($items, 4);
    }

    private function productTariffs(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,18})\.([0-9]{1,6})$/D', $argument, $match)) {
            return;
        }
        $this->showProductTariffs($user, (int) $match[1], (int) $match[2], (int) $match[3]);
    }

    private function showProductTariffs(int $user, int $productId, int $folderId, int $page): void
    {
        $this->saveSession($user, null);
        $product = $this->getProduct($productId);
        if (! $product) {
            $this->productsList($user, 0);

            return;
        }
        $folder = $folderId > 0 ? $this->getTariffFolder($folderId) : null;
        if ($folderId > 0 && (! $folder || (int) $folder['product_id'] !== $productId)) {
            $folderId = 0;
            $folder = null;
        }

        $locale = $this->adminLocale($user);
        $buttons = [];
        if ($folderId === 0) {
            $folders = $this->query(
                'SELECT * FROM {{read:tariff_folders}} WHERE product_id = ? ORDER BY sort_order, id',
                [$productId],
            )->fetchAll();
            foreach ($folders as $f) {
                $buttons[] = [$this->button('📁 '.$f['title'], "prod_tariffs:{$productId}.{$f['id']}.0")];
            }
        }

        $limit = BotConfig::PAGE + 1;
        $tariffs = $folderId > 0
            ? $this->query(
                'SELECT * FROM {{read:tariffs}} WHERE product_id = ? AND folder_id = ? ORDER BY sort_order, id DESC LIMIT ? OFFSET ?',
                [$productId, $folderId, $limit, $page * BotConfig::PAGE],
            )->fetchAll()
            : $this->query(
                'SELECT * FROM {{read:tariffs}} WHERE product_id = ? AND folder_id IS NULL ORDER BY sort_order, id DESC LIMIT ? OFFSET ?',
                [$productId, $limit, $page * BotConfig::PAGE],
            )->fetchAll();

        foreach (array_slice($tariffs, 0, BotConfig::PAGE) as $tariff) {
            $prefix = $tariff['enabled'] ? '' : '⏸ ';
            $buttons[] = [$this->button($prefix.$this->tariffSummaryButtonLabel($locale, $tariff), "prod_tariff:{$tariff['id']}")];
        }

        $controlRow = [$this->button($this->adminUi($user, 'btn_add_tariff'), "prod_tariff_new:{$productId}.{$folderId}")];
        if ($folderId === 0) {
            $controlRow[] = $this->button($this->adminUi($user, 'btn_create_folder'), "prod_folder_new:{$productId}");
        }
        $buttons[] = $controlRow;

        if ($folderId > 0) {
            $buttons[] = [
                $this->button($this->adminUi($user, 'btn_rename_folder'), "prod_folder_rename:{$folderId}"),
                $this->button($this->adminUi($user, 'btn_delete_folder'), "prod_folder_del:{$folderId}"),
            ];
        }

        $backTarget = $folderId > 0 ? "prod_tariffs:{$productId}.0.0" : "admin_product:{$productId}";
        $header = $this->productHeader($user, $product);
        $sectionTitle = $folder !== null
            ? $this->adminUi($user, 'tariffs_folder_heading', ['folder' => $folder['title']])
            : $this->adminUi($user, 'tariffs_heading');
        $text = $header."\n\n".$sectionTitle."\n\n".$this->adminUi($user, 'tariffs_intro');
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '🗓', '📁']);

        $this->send(
            $user,
            $text,
            $this->pages($user, $buttons, "prod_tariffs:{$productId}.{$folderId}.", $page, count($tariffs) === $limit, [$this->button($this->adminUi($user, 'btn_back'), $backTarget)], true),
            entities: $entities ?: null,
        );
    }

    private function beginTariffCreate(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,18})$/D', $argument, $match)) {
            return;
        }
        $productId = (int) $match[1];
        $folderId = (int) $match[2];
        $product = $this->getProduct($productId);
        if (! $product) {
            return;
        }
        $this->saveSession($user, null);
        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'tariff_new_heading')
            ."\n\n".$this->adminUi($user, 'tariff_choose_type');
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '🆕']);
        $this->send($user, $text, [
            [
                $this->button($this->adminUi($user, 'btn_tariff_regular'), "prod_tariff_kind:{$productId}.{$folderId}.regular"),
                $this->button($this->adminUi($user, 'btn_tariff_trial'), "prod_tariff_kind:{$productId}.{$folderId}.trial"),
            ],
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariffs:{$productId}.{$folderId}.0")],
        ], entities: $entities ?: null);
    }

    private function chooseTariffKind(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,18})\.(regular|trial)$/D', $argument, $match)) {
            return;
        }
        $productId = (int) $match[1];
        $folderId = (int) $match[2];
        $kind = $match[3];
        $product = $this->getProduct($productId);
        if (! $product) {
            return;
        }
        $this->saveSession($user, [
            'type' => 'tariff_create',
            'step' => 'title',
            'product_id' => $productId,
            'folder_id' => $folderId,
            'kind' => $kind,
        ]);
        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'tariff_new_heading')
            ."\n\n".$this->adminUi($user, 'tariff_prompt_title');
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '🆕']);
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariffs:{$productId}.{$folderId}.0")],
        ], entities: $entities ?: null);
    }

    private function chooseTariffCurrency(int $user, string $currency): void
    {
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'tariff_create' || ($session['step'] ?? '') !== 'currency'
            || ! in_array($currency, $this->availableTariffCurrencies(), true)) {
            return;
        }
        $productId = (int) $session['product_id'];
        $folderId = (int) $session['folder_id'];
        $product = $this->getProduct($productId);
        if (! $product) {
            $this->saveSession($user, null);

            return;
        }

        if ($currency === 'FREE') {
            $nextStep = $session['kind'] === 'trial' ? 'trial_days' : 'days';
            $this->saveSession($user, [...$session, 'step' => $nextStep, 'currency' => 'FREE', 'amount' => 0, 'trial_amount' => 0]);
            if ($nextStep === 'trial_days') {
                $this->promptTariffTrialDays($user, $product, $folderId);
            } else {
                $this->promptTariffDays($user, $product, $folderId);
            }

            return;
        }

        $this->saveSession($user, [...$session, 'step' => 'price', 'currency' => $currency]);
        $prompt = $currency === 'XTR'
            ? $this->adminUi($user, 'tariff_prompt_price_stars')
            : $this->adminUi($user, 'tariff_prompt_price_fiat', ['currency' => $currency]);
        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'tariff_new_heading')
            ."\n\n".$prompt;
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariffs:{$productId}.{$folderId}.0")],
        ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚', '🆕']) ?: null);
    }

    private function chooseTariffDaysPreset(int $user, string $argument): void
    {
        if (! ctype_digit($argument)) {
            return;
        }
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') === 'tariff_create' && in_array($session['step'] ?? '', ['days', 'trial_days'], true)) {
            $this->tariffInput($user, $session, $argument);
        } elseif (($session['type'] ?? '') === 'tariff_edit' && in_array($session['field'] ?? '', ['days', 'trial_days'], true)) {
            $this->tariffEditInput($user, $session, $argument);
        }
    }

    private function promptTariffCurrency(int $user, array $product, int $folderId): void
    {
        $buttons = [];
        foreach ($this->tariffCurrencyOptions() as $row) {
            $buttons[] = array_map(
                fn (array $pair): array => $this->button($pair[0], 'prod_tariff_cur:'.$pair[1]),
                $row,
            );
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariffs:{$product['id']}.{$folderId}.0")];
        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'tariff_new_heading')
            ."\n\n".$this->adminUi($user, 'tariff_choose_currency');
        $this->send($user, $text, $buttons, entities: $this->boldEntitiesForLines($text, ['🗂', '📚', '🆕']) ?: null);
    }

    private function promptTariffTrialDays(int $user, array $product, int $folderId): void
    {
        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'tariff_new_heading')
            ."\n\n".$this->adminUi($user, 'tariff_prompt_trial_days');
        $this->send($user, $text, [
            [
                $this->button('3 '.BotLocale::adminText($this->adminLocale($user), 'unit_days_short'), 'prod_tariff_days:3'),
                $this->button('7 '.BotLocale::adminText($this->adminLocale($user), 'unit_days_short'), 'prod_tariff_days:7'),
                $this->button('14 '.BotLocale::adminText($this->adminLocale($user), 'unit_days_short'), 'prod_tariff_days:14'),
            ],
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariffs:{$product['id']}.{$folderId}.0")],
        ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚', '🆕']) ?: null);
    }

    private function promptTariffDays(int $user, array $product, int $folderId, string $cancelAction = ''): void
    {
        $locale = $this->adminLocale($user);
        $cancel = $cancelAction !== '' ? $cancelAction : "prod_tariffs:{$product['id']}.{$folderId}.0";
        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'tariff_prompt_days');
        $this->send($user, $text, [
            [
                $this->button(BotLocale::duration($locale, 1), 'prod_tariff_days:1'),
                $this->button(BotLocale::duration($locale, 7), 'prod_tariff_days:7'),
            ],
            [
                $this->button(BotLocale::duration($locale, 30), 'prod_tariff_days:30'),
                $this->button(BotLocale::duration($locale, 365), 'prod_tariff_days:365'),
            ],
            [$this->button(BotLocale::duration($locale, 0), 'prod_tariff_days:0')],
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), $cancel)],
        ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚']) ?: null);
    }

    private function parseTariffAmount(string $currency, string $text): ?int
    {
        if ($currency === 'XTR') {
            $value = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 25000]]);

            return $value === false ? null : $value;
        }
        $cents = CheckoutService::cents($text);
        if ($cents === null) {
            return null;
        }
        if ($currency === 'USD' && $cents > 0 && $cents < 50) {
            return null;
        }

        return $cents;
    }

    private function tariffInput(int $user, array $session, string $text): void
    {
        $productId = (int) ($session['product_id'] ?? 0);
        $folderId = (int) ($session['folder_id'] ?? 0);
        $product = $this->getProduct($productId);
        if (! $product) {
            $this->saveSession($user, null);

            return;
        }
        $step = $session['step'] ?? '';

        if ($step === 'title') {
            if ($text === '' || mb_strlen($text) > 60 || str_contains($text, "\n")) {
                $this->send($user, $this->adminUi($user, 'tariff_title_invalid'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'currency', 'title' => $text]);
            $this->promptTariffCurrency($user, $product, $folderId);

            return;
        }

        if ($step === 'price') {
            $currency = (string) ($session['currency'] ?? 'XTR');
            $amount = $this->parseTariffAmount($currency, $text);
            if ($amount === null) {
                $this->send($user, $currency === 'XTR'
                    ? $this->adminUi($user, 'course_price_invalid')
                    : $this->adminUi($user, 'ext_price_invalid', ['currency' => $currency]));

                return;
            }
            $nextStep = $session['kind'] === 'trial' ? 'trial_days' : 'days';
            $this->saveSession($user, [...$session, 'step' => $nextStep, 'amount' => $amount]);
            if ($nextStep === 'trial_days') {
                $this->promptTariffTrialDays($user, $product, $folderId);
            } else {
                $this->promptTariffDays($user, $product, $folderId);
            }

            return;
        }

        if ($step === 'trial_days') {
            $days = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
            if ($days === false) {
                $this->send($user, $this->adminUi($user, 'tariff_trial_days_invalid'));

                return;
            }
            if (($session['currency'] ?? '') === 'FREE') {
                $this->saveSession($user, [...$session, 'step' => 'days', 'trial_days' => $days, 'trial_amount' => 0]);
                $this->promptTariffDays($user, $product, $folderId);

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'trial_amount', 'trial_days' => $days]);
            $prompt = $session['currency'] === 'XTR'
                ? $this->adminUi($user, 'tariff_prompt_trial_price_stars')
                : $this->adminUi($user, 'tariff_prompt_trial_price_fiat', ['currency' => $session['currency']]);
            $this->send($user, $prompt, [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariffs:{$productId}.{$folderId}.0")],
            ]);

            return;
        }

        if ($step === 'trial_amount') {
            $currency = (string) ($session['currency'] ?? 'XTR');
            $amount = $this->parseTariffAmount($currency, $text);
            if ($amount === null) {
                $this->send($user, $currency === 'XTR'
                    ? $this->adminUi($user, 'course_price_invalid')
                    : $this->adminUi($user, 'ext_price_invalid', ['currency' => $currency]));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'days', 'trial_amount' => $amount]);
            $this->promptTariffDays($user, $product, $folderId);

            return;
        }

        if ($step === 'days') {
            $days = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
            if ($days === false) {
                $this->send($user, $this->adminUi($user, 'course_days_invalid'));

                return;
            }
            $tariffId = $this->transaction(function () use ($session, $productId, $folderId, $days): int {
                $this->query(
                    'INSERT INTO bot_tariffs (store_id, id, product_id, folder_id, kind, title, currency, amount, days, trial_days, trial_amount, enabled, sort_order, created_at)
                     VALUES ({{store}}, {{next:tariffs}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, ?)',
                    [
                        $productId,
                        $folderId > 0 ? $folderId : null,
                        $session['kind'],
                        $session['title'],
                        $session['currency'],
                        (int) ($session['amount'] ?? 0),
                        $days,
                        (int) ($session['trial_days'] ?? 0),
                        (int) ($session['trial_amount'] ?? 0),
                        time(),
                    ],
                );

                return (int) $this->database->lastInsertId();
            });
            $this->saveSession($user, null);
            $this->tariffCard($user, $tariffId);
        }
    }

    private function tariffCard(int $user, int $id): void
    {
        $this->saveSession($user, null);
        $tariff = $this->getTariff($id);
        if (! $tariff) {
            $this->productsList($user, 0);

            return;
        }
        $product = $this->getProduct((int) $tariff['product_id']);
        if (! $product) {
            $this->productsList($user, 0);

            return;
        }
        $locale = $this->adminLocale($user);
        $folderId = (int) ($tariff['folder_id'] ?? 0);
        $folder = $folderId > 0 ? ($this->getTariffFolder($folderId)['title'] ?? $this->adminUi($user, 'tariff_folder_none')) : $this->adminUi($user, 'tariff_folder_none');
        $typeLabel = $this->adminUi($user, $tariff['kind'] === 'trial' ? 'tariff_type_trial' : 'tariff_type_regular');
        $priceLabel = $this->formatTariffPriceLabel($locale, $tariff['currency'], (int) $tariff['amount'], true);
        if ($tariff['amount'] === 0 || $tariff['currency'] === 'FREE') {
            $priceLabel = $this->adminUi($user, 'tariff_free');
        }
        $termLabel = BotLocale::duration($locale, (int) $tariff['days']);
        $statusLabel = $this->adminUi($user, $tariff['enabled'] ? 'tariff_status_on' : 'tariff_status_off');
        $trialLine = '';
        if ($tariff['kind'] === 'trial') {
            $trialPrice = (int) $tariff['trial_amount'] > 0
                ? $this->formatMoneyAmount($tariff['currency'], (int) $tariff['trial_amount'])
                : $this->adminUi($user, 'tariff_free');
            $trialLine = "\n".$this->adminUi($user, 'tariff_trial_line', [
                'days' => BotLocale::duration($locale, (int) $tariff['trial_days']),
                'price' => $trialPrice,
            ]);
        }

        $allCourseIds = $this->productResourceCourseIds((int) $product['id']);
        $allResourcesCount = count($allCourseIds);
        $selectedResourcesCount = count(array_intersect($this->tariffResourceIds($id), $allCourseIds));
        $resourcesLabel = ($selectedResourcesCount > 0 && $selectedResourcesCount < $allResourcesCount)
            ? $this->adminUi($user, 'tariff_res_selected_of', ['selected' => $selectedResourcesCount, 'total' => $allResourcesCount])
            : $this->adminUi($user, 'tariff_res_all_count', ['total' => $allResourcesCount]);

        $isFreeTariff = $tariff['currency'] === 'FREE'
            || ($tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] === 0 : (int) $tariff['amount'] === 0);
        if ($isFreeTariff) {
            $paymentsLabel = $this->adminUi($user, 'tariff_pay_not_required');
        } else {
            $payable = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
            $compatibleCount = count($this->activePaymentSystemsForCurrency((string) $tariff['currency'], $payable > 0 ? $payable : 100));
            $allowedCount = count($this->tariffAllowedPaymentSystems($tariff));
            if ($compatibleCount === 0) {
                $paymentsLabel = $this->adminUi($user, 'tariff_pay_none');
            } elseif ($allowedCount === $compatibleCount) {
                $paymentsLabel = $this->adminUi($user, 'tariff_res_all_count', ['total' => $compatibleCount]);
            } else {
                $paymentsLabel = $this->adminUi($user, 'tariff_res_selected_of', ['selected' => $allowedCount, 'total' => $compatibleCount]);
            }
        }

        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'tariff_card_body', [
                'title' => $tariff['title'],
                'type' => $typeLabel,
                'currency' => $tariff['currency'],
                'price' => $priceLabel,
                'term' => $termLabel,
                'resources' => $resourcesLabel,
                'payments' => $paymentsLabel,
                'folder' => $folder,
                'visibility' => $this->tariffVisibilityLabel($user, $tariff, includeTag: true),
                'status' => $statusLabel,
                'trial' => $trialLine,
            ]);
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '🗓']);

        $buttons = [
            [
                $this->button($this->adminUi($user, 'btn_prod_rename'), "tariff_edit:{$id}.title"),
                $this->button($this->adminUi($user, 'btn_tariff_price'), "tariff_edit:{$id}.price"),
            ],
            [
                $this->button($this->adminUi($user, 'btn_tariff_currency'), "tariff_cur:{$id}"),
                $this->button($this->adminUi($user, 'btn_tariff_days'), "tariff_edit:{$id}.days"),
            ],
        ];
        if ($tariff['kind'] === 'trial') {
            $buttons[] = [
                $this->button($this->adminUi($user, 'btn_tariff_trial_days'), "tariff_edit:{$id}.trial_days"),
                $this->button($this->adminUi($user, 'btn_tariff_trial_price'), "tariff_edit:{$id}.trial_price"),
            ];
        }
        $buttons[] = [
            $this->button($this->adminUi($user, 'btn_tariff_resources'), "tariff_res:{$id}.0"),
            $this->button($this->adminUi($user, 'btn_tariff_folder'), "tariff_folder:{$id}"),
        ];
        $buttons[] = [
            $this->button($this->adminUi($user, 'btn_tariff_payment_methods'), "tariff_pay:{$id}.0"),
            $this->button($this->adminUi($user, 'btn_tariff_orders'), "tariff_orders:{$id}.0"),
        ];
        $buttons[] = [
            $this->button($this->adminUi($user, 'btn_tariff_visibility', ['mode' => $this->tariffVisibilityLabel($user, $tariff)]), "tariff_vis:{$id}"),
        ];
        if ($this->checkout !== null && $tariff['currency'] === 'USD') {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_tariff_ext_catalog'), "tariff_ext:{$id}")];
        }
        $buttons[] = [
            $this->button($this->adminUi($user, $tariff['enabled'] ? 'btn_disable' : 'btn_enable'), "tariff_toggle:{$id}"),
            $this->button($this->adminUi($user, 'btn_prod_delete'), "tariff_del:{$id}"),
        ];
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "prod_tariffs:{$tariff['product_id']}.{$folderId}.0")];

        $this->send($user, $text, $buttons, entities: $entities ?: null);
    }

    private function beginTariffEdit(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.(title|price|days|trial_days|trial_price)$/D', $argument, $match)) {
            return;
        }
        $id = (int) $match[1];
        $field = $match[2];
        $tariff = $this->getTariff($id);
        if (! $tariff) {
            return;
        }
        $product = $this->getProduct((int) $tariff['product_id']);
        $this->saveSession($user, ['type' => 'tariff_edit', 'tariff_id' => $id, 'field' => $field]);

        if ($field === 'days' && $product) {
            $this->promptTariffDays($user, $product, (int) ($tariff['folder_id'] ?? 0), "prod_tariff:{$id}");

            return;
        }

        if (($field === 'price' || $field === 'trial_price') && $this->resolveEditableTariffCurrency($tariff['currency']) === null) {
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'tariff_choose_currency_empty'), [
                [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$id}")],
            ]);

            return;
        }

        $prompt = match ($field) {
            'title' => $this->adminUi($user, 'tariff_prompt_title'),
            'price' => $this->tariffPricePrompt($user, $tariff['currency'], false),
            'trial_days' => $this->adminUi($user, 'tariff_prompt_trial_days'),
            'trial_price' => $this->tariffPricePrompt($user, $tariff['currency'], true),
            default => $this->adminUi($user, 'tariff_prompt_days'),
        };
        $this->send($user, $prompt, [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariff:{$id}")],
        ]);
    }

    private function tariffEditInput(int $user, array $session, string $text): void
    {
        $id = (int) ($session['tariff_id'] ?? 0);
        $field = (string) ($session['field'] ?? '');
        $tariff = $this->getTariff($id);
        if (! $tariff) {
            $this->saveSession($user, null);

            return;
        }

        if ($field === 'title') {
            if ($text === '' || mb_strlen($text) > 60 || str_contains($text, "\n")) {
                $this->send($user, $this->adminUi($user, 'tariff_title_invalid'));

                return;
            }
            $this->query('UPDATE bot_tariffs SET title = ? WHERE {{store}} = store_id AND id = ?', [$text, $id]);
        } elseif ($field === 'price' || $field === 'trial_price') {
            $currency = $this->resolveEditableTariffCurrency($tariff['currency']);
            if ($currency === null) {
                $this->send($user, $this->adminUi($user, 'tariff_choose_currency_empty'), [
                    [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariff:{$id}")],
                ]);

                return;
            }
            $amount = $this->parseTariffAmount($currency, $text);
            if ($amount === null) {
                $this->send($user, $currency === 'XTR'
                    ? $this->adminUi($user, 'course_price_invalid')
                    : $this->adminUi($user, 'ext_price_invalid', ['currency' => $currency]));

                return;
            }
            $col = $field === 'price' ? 'amount' : 'trial_amount';
            $this->query("UPDATE bot_tariffs SET {$col} = ?, currency = ? WHERE {{store}} = store_id AND id = ?", [$amount, $currency, $id]);
        } elseif ($field === 'days') {
            $days = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
            if ($days === false) {
                $this->send($user, $this->adminUi($user, 'course_days_invalid'));

                return;
            }
            $this->query('UPDATE bot_tariffs SET days = ? WHERE {{store}} = store_id AND id = ?', [$days, $id]);
        } elseif ($field === 'trial_days') {
            $days = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
            if ($days === false) {
                $this->send($user, $this->adminUi($user, 'tariff_trial_days_invalid'));

                return;
            }
            $this->query('UPDATE bot_tariffs SET trial_days = ? WHERE {{store}} = store_id AND id = ?', [$days, $id]);
        }

        $this->saveSession($user, null);
        $this->tariffCard($user, $id);
    }

    private function resolveEditableTariffCurrency(string $currentCurrency): ?string
    {
        if ($currentCurrency !== 'FREE') {
            return $currentCurrency;
        }
        $paid = array_values(array_diff($this->availableTariffCurrencies(), ['FREE']));
        if ($paid === []) {
            return null;
        }

        return in_array('USD', $paid, true) ? 'USD' : $paid[0];
    }

    private function tariffPricePrompt(int $user, string $currentCurrency, bool $trial): string
    {
        $resolved = $this->resolveEditableTariffCurrency($currentCurrency);
        if ($resolved === null) {
            return $this->adminUi($user, 'tariff_choose_currency_empty');
        }
        if ($resolved === 'XTR') {
            return $this->adminUi($user, $trial ? 'tariff_prompt_trial_price_stars' : 'tariff_prompt_price_stars');
        }

        return $this->adminUi($user, $trial ? 'tariff_prompt_trial_price_fiat' : 'tariff_prompt_price_fiat', ['currency' => $resolved]);
    }

    private function editTariffCurrencyMenu(int $user, int $id): void
    {
        if (! $this->getTariff($id)) {
            return;
        }
        $buttons = [];
        foreach ($this->tariffCurrencyOptions() as $row) {
            $buttons[] = array_map(
                fn (array $pair): array => $this->button($pair[0], "tariff_cur_set:{$id}.{$pair[1]}"),
                $row,
            );
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$id}")];
        $this->send($user, $this->adminUi($user, 'tariff_choose_currency'), $buttons);
    }

    private function setTariffCurrency(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([A-Z]+)$/D', $argument, $match)
            || ! in_array($match[2], $this->availableTariffCurrencies(), true)) {
            return;
        }
        $id = (int) $match[1];
        $currency = $match[2];
        $tariff = $this->getTariff($id);
        if (! $tariff) {
            return;
        }
        $this->transaction(function () use ($currency, $tariff, $id): void {
            if ($currency === 'FREE') {
                $this->query('UPDATE bot_tariffs SET currency = ?, amount = 0, trial_amount = 0 WHERE {{store}} = store_id AND id = ?', [$currency, $id]);

                return;
            }
            if ($currency !== $tariff['currency']) {
                $this->query('UPDATE bot_tariffs SET currency = ? WHERE {{store}} = store_id AND id = ?', [$currency, $id]);
            }
        });
        $this->tariffCard($user, $id);
    }

    private function tariffFolderMenu(int $user, int $id): void
    {
        $tariff = $this->getTariff($id);
        if (! $tariff) {
            return;
        }
        $folders = $this->query(
            'SELECT * FROM {{read:tariff_folders}} WHERE product_id = ? ORDER BY sort_order, id',
            [$tariff['product_id']],
        )->fetchAll();
        $buttons = [
            [$this->button(($tariff['folder_id'] === null ? '● ' : '').$this->adminUi($user, 'tariff_folder_none'), "tariff_folder_set:{$id}.0")],
        ];
        foreach ($folders as $f) {
            $prefix = (int) $tariff['folder_id'] === (int) $f['id'] ? '● ' : '';
            $buttons[] = [$this->button($prefix.'📁 '.$f['title'], "tariff_folder_set:{$id}.{$f['id']}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$id}")];
        $this->send($user, $this->adminUi($user, 'tariff_folder_choose'), $buttons);
    }

    private function setTariffFolder(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,18})$/D', $argument, $match)) {
            return;
        }
        $id = (int) $match[1];
        $folderId = (int) $match[2];
        $tariff = $this->getTariff($id);
        if (! $tariff) {
            return;
        }
        if ($folderId > 0) {
            $folder = $this->getTariffFolder($folderId);
            if (! $folder || (int) $folder['product_id'] !== (int) $tariff['product_id']) {
                return;
            }
        }
        $this->query('UPDATE bot_tariffs SET folder_id = ? WHERE {{store}} = store_id AND id = ?', [$folderId > 0 ? $folderId : null, $id]);
        $this->tariffCard($user, $id);
    }

    private function tariffVisibilityMode(array $tariff): string
    {
        $mode = (string) ($tariff['visibility'] ?? 'all');

        return in_array($mode, self::TARIFF_VISIBILITIES, true) ? $mode : 'all';
    }

    private function tariffVisibilityLabel(int $user, array $tariff, bool $includeTag = false): string
    {
        $mode = $this->tariffVisibilityMode($tariff);
        $tag = trim((string) ($tariff['visibility_tag'] ?? ''));
        if ($mode === 'tag' && $includeTag && $tag !== '') {
            return $this->adminUi($user, 'tariff_vis_tag_with_name', ['tag' => $tag]);
        }

        return $this->adminUi($user, 'tariff_vis_'.$mode);
    }

    private function tariffVisibilityMenu(int $user, int $id): void
    {
        $this->saveSession($user, null);
        $tariff = $this->getTariff($id);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        if (! $tariff || ! $product) {
            $this->productsList($user, 0);

            return;
        }
        $currentMode = $this->tariffVisibilityMode($tariff);
        $currentLabel = $this->tariffVisibilityLabel($user, $tariff, includeTag: true);
        $text = $this->productHeader($user, $product)
            ."\n".$this->adminUi($user, 'tariff_heading_line', ['title' => $tariff['title']])
            ."\n\n".$this->adminUi($user, 'tariff_vis_choose', ['current' => $currentLabel]);
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '🗓']);

        $modeButtons = [];
        foreach (self::TARIFF_VISIBILITIES as $mode) {
            $prefix = $currentMode === $mode ? '● ' : '';
            $modeButtons[] = $this->button($prefix.$this->adminUi($user, 'tariff_vis_'.$mode), "tariff_vis_set:{$id}.{$mode}");
        }
        $buttons = array_chunk($modeButtons, 2);
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$id}")];

        $this->send($user, $text, $buttons, entities: $entities ?: null);
    }

    private function setTariffVisibility(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([a-z]+)$/D', $argument, $match)) {
            return;
        }
        $id = (int) $match[1];
        $mode = $match[2];
        if (! in_array($mode, self::TARIFF_VISIBILITIES, true)) {
            return;
        }
        $tariff = $this->getTariff($id);
        if (! $tariff) {
            return;
        }
        if ($mode === 'tag') {
            $this->promptTariffVisibilityTag($user, $tariff);

            return;
        }
        $this->query('UPDATE bot_tariffs SET visibility = ?, visibility_tag = NULL WHERE {{store}} = store_id AND id = ?', [$mode, $id]);
        $this->tariffCard($user, $id);
    }

    private function collectStoreSubscriberTags(): array
    {
        $subTags = $this->query("SELECT DISTINCT tag FROM {{read:subscriber_tags}} WHERE tag <> ''")->fetchAll(\PDO::FETCH_COLUMN);
        $ruleTags = $this->query("SELECT DISTINCT value FROM {{read:automation_rules}} WHERE kind = ? AND value <> ''", ['tag'])->fetchAll(\PDO::FETCH_COLUMN);
        $tariffTags = $this->query("SELECT DISTINCT visibility_tag FROM {{read:tariffs}} WHERE visibility = 'tag' AND visibility_tag IS NOT NULL AND visibility_tag <> ''")->fetchAll(\PDO::FETCH_COLUMN);
        $unique = [];
        foreach (array_merge($subTags, $ruleTags, $tariffTags) as $raw) {
            $tag = trim((string) $raw);
            if ($tag !== '') {
                $unique[$tag] = true;
            }
        }
        $tags = array_keys($unique);
        sort($tags, SORT_STRING);

        return array_slice($tags, 0, 24);
    }

    private function promptTariffVisibilityTag(int $user, array $tariff): void
    {
        $id = (int) $tariff['id'];
        $product = $this->getProduct((int) $tariff['product_id']);
        if (! $product) {
            $this->productsList($user, 0);

            return;
        }
        $tags = $this->collectStoreSubscriberTags();
        $this->saveSession($user, [
            'type' => 'tariff_vis_tag',
            'tariff_id' => $id,
            'tags' => $tags,
        ]);

        $currentTag = trim((string) ($tariff['visibility_tag'] ?? ''));
        $prompt = $tags !== []
            ? $this->adminUi($user, 'tariff_vis_tag_pick_prompt')
            : $this->adminUi($user, 'tariff_vis_tag_prompt');
        if ($currentTag !== '') {
            $prompt .= "\n\n".$this->adminUi($user, 'tariff_vis_tag_current', ['tag' => $currentTag]);
        }

        $text = $this->productHeader($user, $product)
            ."\n".$this->adminUi($user, 'tariff_heading_line', ['title' => $tariff['title']])
            ."\n\n".$prompt;
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '🗓']);

        $tagButtons = [];
        foreach ($tags as $index => $tag) {
            $prefix = $currentTag === $tag ? '● ' : '';
            $tagButtons[] = $this->button($prefix.$tag, "tariff_vis_tag:{$id}.{$index}");
        }
        $buttons = array_chunk($tagButtons, 2);
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "tariff_vis:{$id}")];

        $this->send($user, $text, $buttons, entities: $entities ?: null);
    }

    private function selectTariffVisibilityTag(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,4})$/D', $argument, $match)) {
            return;
        }
        $id = (int) $match[1];
        $index = (int) $match[2];
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'tariff_vis_tag' || (int) ($session['tariff_id'] ?? 0) !== $id) {
            return;
        }
        $tags = $session['tags'] ?? [];
        $tag = is_array($tags) && isset($tags[$index]) ? trim((string) $tags[$index]) : '';
        if ($tag === '' || ! $this->getTariff($id)) {
            return;
        }
        $this->applyTariffVisibilityTag($user, $id, $tag);
    }

    private function saveTariffVisibilityTagInput(int $user, array $session, string $text): void
    {
        $id = (int) ($session['tariff_id'] ?? 0);
        if (! $this->getTariff($id)) {
            $this->saveSession($user, null);
            $this->productsList($user, 0);

            return;
        }
        $tag = trim($text);
        if ($tag === '' || mb_strlen($tag) > 64 || str_contains($tag, "\n")) {
            $this->send($user, $this->adminUi($user, 'tariff_vis_tag_invalid'));

            return;
        }
        $this->applyTariffVisibilityTag($user, $id, $tag);
    }

    private function applyTariffVisibilityTag(int $user, int $id, string $tag): void
    {
        $this->query(
            'UPDATE bot_tariffs SET visibility = ?, visibility_tag = ? WHERE {{store}} = store_id AND id = ?',
            ['tag', $tag, $id],
        );
        $this->saveSession($user, null);
        $this->tariffCard($user, $id);
    }

    private function toggleTariffEnabled(int $user, int $id): void
    {
        $this->query('UPDATE bot_tariffs SET enabled = 1 - enabled WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->tariffCard($user, $id);
    }

    private function confirmTariffDelete(int $user, int $id, bool $confirmed): void
    {
        $tariff = $this->getTariff($id);
        if (! $tariff) {
            return;
        }
        if (! $confirmed) {
            $this->send($user, $this->adminUi($user, 'tariff_delete_confirm', ['title' => $tariff['title']]), [
                [$this->button($this->adminUi($user, 'btn_confirm_delete'), "tariff_del_yes:{$id}")],
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariff:{$id}")],
            ]);

            return;
        }
        $productId = (int) $tariff['product_id'];
        $folderId = (int) ($tariff['folder_id'] ?? 0);
        $this->transaction(function () use ($id): void {
            $this->query('DELETE FROM bot_promo_tariffs WHERE {{store}} = store_id AND tariff_id = ?', [$id]);
            $this->query('DELETE FROM bot_tariff_payment_systems WHERE {{store}} = store_id AND tariff_id = ?', [$id]);
            $this->query('DELETE FROM bot_tariff_resources WHERE {{store}} = store_id AND tariff_id = ?', [$id]);
            $this->query('DELETE FROM bot_external_tariff_products WHERE {{store}} = store_id AND tariff_id = ?', [$id]);
            $this->query('DELETE FROM bot_tariffs WHERE {{store}} = store_id AND id = ?', [$id]);
        });
        $this->showProductTariffs($user, $productId, $folderId, 0);
    }

    private function tariffResources(int $user, int $tariffId, int $page): void
    {
        $this->saveSession($user, null);
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        if (! $tariff || ! $product) {
            $this->productsList($user, 0);

            return;
        }
        $productId = (int) $product['id'];
        $productCourseIds = $this->productResourceCourseIds($productId);
        $totalCount = count($productCourseIds);
        $selected = array_flip(array_intersect($this->tariffResourceIds($tariffId), $productCourseIds));
        $limit = BotConfig::PAGE + 1;
        $resources = $this->query(
            'SELECT c.* FROM {{read:courses:c}}
             JOIN {{read:product_resources:r}} ON r.course_id = c.id
             WHERE r.product_id = ?
             ORDER BY c.id ASC LIMIT ? OFFSET ?',
            [$productId, $limit, $page * BotConfig::PAGE],
        )->fetchAll();

        $buttons = [];
        foreach (array_slice($resources, 0, BotConfig::PAGE) as $res) {
            $prefix = isset($selected[(int) $res['id']]) ? '✅ ' : '';
            $buttons[] = [$this->button($prefix.$this->resourceButtonLabel($res, false, false), "tariff_res_toggle:{$tariffId}.{$res['id']}.{$page}")];
        }
        if ($resources === [] && $page === 0) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_prod_resources'), "prod_resources:{$productId}.0")];
        } elseif ($totalCount > 1 && count($selected) < $totalCount) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_tariff_res_all'), "tariff_res_all:{$tariffId}")];
        }

        $header = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'tariff_resources_heading', ['title' => $tariff['title']]);
        if ($resources === [] && $page === 0) {
            $prompt = $this->adminUi($user, 'tariff_resources_empty');
        } elseif ($selected === []) {
            $prompt = $this->adminUi($user, 'tariff_resources_mode_all');
        } else {
            $prompt = $this->adminUi($user, 'tariff_resources_mode_custom', [
                'selected' => count($selected),
                'total' => $totalCount,
            ]);
        }
        $text = $header."\n\n".$prompt;
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '📁']);

        $this->send(
            $user,
            $text,
            $this->pages($user, $buttons, "tariff_res:{$tariffId}.", $page, count($resources) === $limit, [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$tariffId}")], true),
            entities: $entities ?: null,
        );
    }

    private function toggleTariffResource(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            return;
        }
        $tariffId = (int) $match[1];
        $courseId = (int) $match[2];
        $page = (int) $match[3];
        $tariff = $this->getTariff($tariffId);
        if (! $tariff || ! $this->row('SELECT 1 FROM {{read:product_resources}} WHERE product_id = ? AND course_id = ?', [$tariff['product_id'], $courseId])) {
            return;
        }
        $exists = $this->row(
            'SELECT 1 FROM {{read:tariff_resources}} WHERE tariff_id = ? AND course_id = ?',
            [$tariffId, $courseId],
        );
        if ($exists) {
            $this->query('DELETE FROM bot_tariff_resources WHERE {{store}} = store_id AND tariff_id = ? AND course_id = ?', [$tariffId, $courseId]);
        } else {
            $this->query('INSERT OR IGNORE INTO bot_tariff_resources (store_id, tariff_id, course_id) VALUES ({{store}}, ?, ?)', [$tariffId, $courseId]);
        }
        $this->tariffResources($user, $tariffId, $page);
    }

    private function resetTariffResources(int $user, int $tariffId): void
    {
        $tariff = $this->getTariff($tariffId);
        if (! $tariff) {
            return;
        }
        $courseIds = $this->productResourceCourseIds((int) $tariff['product_id']);
        $this->transaction(function () use ($tariffId, $courseIds): void {
            foreach ($courseIds as $courseId) {
                $this->query(
                    'INSERT OR IGNORE INTO bot_tariff_resources (store_id, tariff_id, course_id) VALUES ({{store}}, ?, ?)',
                    [$tariffId, $courseId],
                );
            }
        });
        $this->tariffResources($user, $tariffId, 0);
    }

    /** Show per-tariff payment method toggles compatible with the tariff currency. */
    private function tariffPayments(int $user, int $tariffId, int $page): void
    {
        $this->saveSession($user, null);
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        if (! $tariff || ! $product) {
            $this->productsList($user, 0);

            return;
        }
        $header = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'tariff_payments_heading', ['title' => $tariff['title']]);
        $isFreeTariff = $tariff['currency'] === 'FREE'
            || ($tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] === 0 : (int) $tariff['amount'] === 0);
        if ($isFreeTariff) {
            $text = $header."\n\n".$this->adminUi($user, 'tariff_payments_free_note');
            $this->send($user, $text, [
                [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$tariffId}")],
            ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚', '📝']) ?: null);

            return;
        }

        $payable = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
        $compatible = $this->activePaymentSystemsForCurrency((string) $tariff['currency'], $payable > 0 ? $payable : 100);
        if ($compatible === []) {
            $text = $header."\n\n".$this->adminUi($user, 'tariff_payments_empty', ['currency' => $tariff['currency']]);
            $this->send($user, $text, [
                [$this->button($this->adminUi($user, 'btn_payment_systems'), 'ext_cfg')],
                [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$tariffId}")],
            ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚', '📝']) ?: null);

            return;
        }

        $allowedIds = array_flip(array_map(
            static fn (array $system): int => (int) $system['id'],
            $this->tariffAllowedPaymentSystems($tariff),
        ));
        $limit = BotConfig::PAGE + 1;
        $slice = array_slice($compatible, $page * BotConfig::PAGE, $limit);
        $buttons = [];
        foreach (array_slice($slice, 0, BotConfig::PAGE) as $system) {
            $prefix = isset($allowedIds[(int) $system['id']]) ? '✅ ' : '';
            $buttons[] = [$this->button($prefix.$system['title'], "tariff_pay_toggle:{$tariffId}.{$system['id']}.{$page}")];
        }

        $text = $header."\n\n".$this->adminUi($user, 'tariff_payments_prompt');
        if (count($this->paymentSystems()) > count($compatible)) {
            $text .= "\n\n".$this->adminUi($user, 'tariff_payments_currency_hint', ['currency' => $tariff['currency']]);
        }
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '📝']);

        $this->send(
            $user,
            $text,
            $this->pages($user, $buttons, "tariff_pay:{$tariffId}.", $page, count($slice) === $limit, [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$tariffId}")], true),
            entities: $entities ?: null,
        );
    }

    private function toggleTariffPaymentMethod(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            return;
        }
        $tariffId = (int) $match[1];
        $psId = (int) $match[2];
        $page = (int) $match[3];

        $ok = $this->transaction(function () use ($tariffId, $psId): bool {
            $tariff = $this->getTariff($tariffId);
            if (! $tariff) {
                return false;
            }
            $compatibleIds = array_map(
                static fn (array $system): int => (int) $system['id'],
                $this->activePaymentSystemsForCurrency((string) $tariff['currency']),
            );
            if (! in_array($psId, $compatibleIds, true)) {
                return false;
            }
            if (! ($tariff['restrict_payments'] ?? false)) {
                $this->query('UPDATE bot_tariffs SET restrict_payments = 1 WHERE {{store}} = store_id AND id = ?', [$tariffId]);
                foreach ($compatibleIds as $id) {
                    if ($id !== $psId) {
                        $this->query(
                            'INSERT OR IGNORE INTO bot_tariff_payment_systems (store_id, tariff_id, payment_system_id) VALUES ({{store}}, ?, ?)',
                            [$tariffId, $id],
                        );
                    }
                }

                return true;
            }
            $exists = $this->row(
                'SELECT 1 FROM {{read:tariff_payment_systems}} WHERE tariff_id = ? AND payment_system_id = ?',
                [$tariffId, $psId],
            );
            if ($exists) {
                $this->query(
                    'DELETE FROM bot_tariff_payment_systems WHERE {{store}} = store_id AND tariff_id = ? AND payment_system_id = ?',
                    [$tariffId, $psId],
                );
            } else {
                $this->query(
                    'INSERT OR IGNORE INTO bot_tariff_payment_systems (store_id, tariff_id, payment_system_id) VALUES ({{store}}, ?, ?)',
                    [$tariffId, $psId],
                );
            }

            return true;
        });

        if ($ok) {
            $this->tariffPayments($user, $tariffId, $page);
        }
    }

    private function tariffExternalCatalogMenu(int $user, int $id): void
    {
        $tariff = $this->getTariff($id);
        if (! $tariff || ! $this->checkout) {
            return;
        }
        $buttons = [];
        foreach (PaymentGateways::CATALOG as $provider => $field) {
            $linked = $this->checkout->tariffProduct($id, $provider) !== null;
            $label = CheckoutService::PROVIDERS[$provider].' · '.$this->adminUi($user, $linked ? 'prod_linked' : 'prod_link');
            $buttons[] = [$this->button($label, "tariff_ext_set:{$id}.{$provider}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$id}")];
        $this->send($user, $this->adminUi($user, 'tariff_ext_title', ['title' => $tariff['title']]), $buttons);
    }

    private function beginTariffExternalProduct(int $user, string $argument): void
    {
        if (! $this->checkout || ! preg_match('/^([1-9][0-9]{0,17})\.([a-z]+)$/D', $argument, $match)
            || ! isset(PaymentGateways::CATALOG[$match[2]]) || ! $this->getTariff((int) $match[1])) {
            return;
        }
        $tariffId = (int) $match[1];
        $provider = $match[2];
        $saved = $this->checkout->tariffProduct($tariffId, $provider);
        $current = $saved === null ? '' : $this->adminUi($user, 'ext_prod_current', ['saved' => $saved]);
        $this->saveSession($user, ['type' => 'tariff_ext_product', 'tariff_id' => $tariffId, 'provider' => $provider]);
        $this->send($user, $this->adminUi($user, 'ext_prod_prompt', ['field' => PaymentGateways::CATALOG[$provider]]).$current, [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "tariff_ext:{$tariffId}")],
        ]);
    }

    private function saveTariffExternalProduct(int $user, array $session, string $value): void
    {
        $tariffId = (int) ($session['tariff_id'] ?? 0);
        $provider = (string) ($session['provider'] ?? '');
        if (! $this->checkout || ! $this->getTariff($tariffId)) {
            $this->saveSession($user, null);

            return;
        }
        if ($value !== '0' && ! PaymentGateways::validProduct($provider, $value)) {
            $this->send($user, $this->adminUi($user, 'ext_prod_invalid'));

            return;
        }
        $this->checkout->setTariffProduct($tariffId, $provider, $value === '0' ? null : $value);
        $this->saveSession($user, null);
        $this->tariffExternalCatalogMenu($user, $tariffId);
    }

    private function tariffOrders(int $user, int $tariffId, int $page): void
    {
        $tariff = $this->getTariff($tariffId);
        if (! $tariff) {
            return;
        }
        $limit = BotConfig::PAGE + 1;
        $buttons = [];
        if ($tariff['currency'] === 'XTR') {
            $payments = $this->query(
                'SELECT p.id, p.refunded_at, o.user_id, o.stars FROM {{read:payments:p}}
                 JOIN {{read:orders:o}} USING (payload) WHERE o.tariff_id = ? ORDER BY p.id DESC LIMIT ? OFFSET ?',
                [$tariffId, $limit, $page * BotConfig::PAGE],
            )->fetchAll();
            if ($payments !== []) {
                foreach (array_slice($payments, 0, BotConfig::PAGE) as $p) {
                    $status = $p['refunded_at'] ? $this->adminUi($user, 'sales_refunded_tag') : "{$p['stars']} ⭐";
                    $buttons[] = [$this->button("#{$p['id']} · {$p['user_id']} · {$status}", "refund_info:{$p['id']}")];
                }
                $hasNext = count($payments) === $limit;
            } else {
                $manualOrders = $this->query(
                    'SELECT * FROM {{read:manual_orders}} WHERE tariff_id = ? ORDER BY id DESC LIMIT ? OFFSET ?',
                    [$tariffId, $limit, $page * BotConfig::PAGE],
                )->fetchAll();
                foreach (array_slice($manualOrders, 0, BotConfig::PAGE) as $o) {
                    $state = $o['state'] === 'pending'
                        ? $this->adminUi($user, 'order_manual_review')
                        : $this->externalState($user, $o['state']);
                    $buttons[] = [$this->button("#{$o['id']} · {$o['payment_title']} · {$state}", "manual_order:{$o['id']}")];
                }
                $hasNext = count($manualOrders) === $limit;
            }
        } else {
            $items = [];
            foreach ($this->query(
                'SELECT p.id, p.paid_at, p.refunded_at, o.user_id, o.stars FROM {{read:payments:p}}
                 JOIN {{read:orders:o}} USING (payload) WHERE o.tariff_id = ?',
                [$tariffId],
            )->fetchAll() as $p) {
                $status = $p['refunded_at'] ? $this->adminUi($user, 'sales_refunded_tag') : "{$p['stars']} ⭐";
                $items[] = [
                    'ts' => (int) ($p['paid_at'] ?? 0),
                    'sort_id' => (int) $p['id'],
                    'label' => "#{$p['id']} · {$p['user_id']} · {$status}",
                    'action' => "refund_info:{$p['id']}",
                ];
            }
            foreach ($this->query('SELECT * FROM {{read:manual_orders}} WHERE tariff_id = ?', [$tariffId])->fetchAll() as $o) {
                $state = $o['state'] === 'pending'
                    ? $this->adminUi($user, 'order_manual_review')
                    : $this->externalState($user, (string) $o['state']);
                $items[] = [
                    'ts' => (int) ($o['created_at'] ?? 0),
                    'sort_id' => (int) $o['id'],
                    'label' => "#{$o['id']} · {$o['payment_title']} · {$state}",
                    'action' => "manual_order:{$o['id']}",
                ];
            }
            foreach (['crypto_orders' => 'crypto_order', 'coinpayments_orders' => 'coinpayments_order', 'cryptomus_orders' => 'cryptomus_order', 'stripe_orders' => 'stripe_order', 'wayforpay_orders' => 'wayforpay_order', 'paypal_orders' => 'paypal_order', 'freedompay_kz_orders' => 'freedompay_kz_order', 'freedompay_kg_orders' => 'freedompay_kg_order', 'freedompay_uz_orders' => 'freedompay_uz_order', 'yoomoney_orders' => 'yoomoney_order', 'robokassa_kz_orders' => 'robokassa_kz_order'] as $table => $action) {
                foreach ($this->query("SELECT * FROM {{read:{$table}}} WHERE tariff_id = ?", [$tariffId])->fetchAll() as $o) {
                    $state = $this->externalState($user, (string) $o['state']);
                    $items[] = [
                        'ts' => (int) ($o['created_at'] ?? 0),
                        'sort_id' => (int) $o['id'],
                        'label' => "#{$o['id']} · {$o['payment_title']} · {$state}",
                        'action' => "{$action}:{$o['id']}",
                    ];
                }
            }
            if ($this->checkout !== null) {
                foreach ($this->checkout->tariffOrders($tariffId, 500, 0) as $o) {
                    $state = $o['state'] === 'pending' && $o['transfer_reference'] !== null
                        ? $this->adminUi($user, 'order_manual_review')
                        : $this->externalState($user, (string) $o['state']);
                    $label = $o['provider'] === 'promo'
                        ? $this->adminUi($user, 'order_promo_provider')
                        : (CheckoutService::PROVIDERS[$o['provider']] ?? $o['provider']);
                    $items[] = [
                        'ts' => (int) ($o['created_at'] ?? 0),
                        'sort_id' => (int) $o['id'],
                        'label' => "#{$o['id']} · {$label} · {$state}",
                        'action' => "ext_order:{$o['id']}",
                    ];
                }
            }
            usort($items, static fn (array $a, array $b): int => [$b['ts'], $b['sort_id']] <=> [$a['ts'], $a['sort_id']]);
            $slice = array_slice($items, $page * BotConfig::PAGE, $limit);
            foreach (array_slice($slice, 0, BotConfig::PAGE) as $item) {
                $buttons[] = [$this->button($item['label'], $item['action'])];
            }
            $hasNext = count($slice) === $limit;
        }

        $text = $buttons === [] ? $this->adminUi($user, 'ext_orders_empty') : $this->adminUi($user, 'ext_orders_title');
        $this->send($user, $text, $this->pages(
            $user, $buttons, "tariff_orders:{$tariffId}.", $page, $hasNext, [$this->button($this->adminUi($user, 'btn_back'), "prod_tariff:{$tariffId}")], true,
        ));
    }

    private function beginFolderCreate(int $user, int $productId): void
    {
        $product = $this->getProduct($productId);
        if (! $product) {
            return;
        }
        $this->saveSession($user, ['type' => 'folder_create', 'product_id' => $productId]);
        $this->send($user, $this->adminUi($user, 'folder_prompt_title'), [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariffs:{$productId}.0.0")],
        ]);
    }

    private function beginFolderRename(int $user, int $folderId): void
    {
        $folder = $this->getTariffFolder($folderId);
        if (! $folder) {
            return;
        }
        $this->saveSession($user, ['type' => 'folder_rename', 'folder_id' => $folderId]);
        $this->send($user, $this->adminUi($user, 'folder_prompt_title'), [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_tariffs:{$folder['product_id']}.{$folderId}.0")],
        ]);
    }

    private function saveFolderTitle(int $user, array $session, string $text): void
    {
        if ($text === '' || mb_strlen($text) > 40 || str_contains($text, "\n")) {
            $this->send($user, $this->adminUi($user, 'prompt_title_invalid'));

            return;
        }
        if (($session['type'] ?? '') === 'folder_create') {
            $productId = (int) $session['product_id'];
            if (! $this->getProduct($productId)) {
                $this->saveSession($user, null);

                return;
            }
            $folderId = $this->transaction(function () use ($productId, $text): int {
                $this->query(
                    'INSERT INTO bot_tariff_folders (store_id, id, product_id, title, sort_order) VALUES ({{store}}, {{next:tariff_folders}}, ?, ?, 0)',
                    [$productId, $text],
                );

                return (int) $this->database->lastInsertId();
            });
            $this->saveSession($user, null);
            $this->showProductTariffs($user, $productId, $folderId, 0);

            return;
        }
        if (($session['type'] ?? '') === 'folder_rename') {
            $folderId = (int) $session['folder_id'];
            $folder = $this->getTariffFolder($folderId);
            $this->saveSession($user, null);
            if (! $folder) {
                return;
            }
            $this->query('UPDATE bot_tariff_folders SET title = ? WHERE {{store}} = store_id AND id = ?', [$text, $folderId]);
            $this->showProductTariffs($user, (int) $folder['product_id'], $folderId, 0);
        }
    }

    private function deleteTariffFolder(int $user, int $folderId): void
    {
        $folder = $this->getTariffFolder($folderId);
        if (! $folder) {
            return;
        }
        $productId = (int) $folder['product_id'];
        $this->transaction(function () use ($folderId): void {
            $this->query('UPDATE bot_tariffs SET folder_id = NULL WHERE {{store}} = store_id AND folder_id = ?', [$folderId]);
            $this->query('DELETE FROM bot_tariff_folders WHERE {{store}} = store_id AND id = ?', [$folderId]);
        });
        $this->showProductTariffs($user, $productId, 0, 0);
    }
}
