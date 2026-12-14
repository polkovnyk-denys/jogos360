<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Payments\Gateways\CryptoBotGateway;
use App\Services\Bot\Telegram\TelegramError;

trait ProductStorefront
{
    private function isPreviewingProduct(int $user, int $productId): bool
    {
        if (! in_array($user, $this->admins, true)) {
            return false;
        }
        $decoded = json_decode($this->setting("preview_product_{$user}"), true);

        return is_array($decoded)
            && (int) ($decoded['product_id'] ?? 0) === $productId
            && (int) ($decoded['expires_at'] ?? 0) >= time();
    }

    private function hasMultipleCatalogItems(): bool
    {
        $products = (int) ($this->row('SELECT COUNT(*) AS count FROM {{read:products}} WHERE published = 1')['count'] ?? 0);
        $courses = (int) ($this->row('SELECT COUNT(*) AS count FROM {{read:courses}} WHERE published = 1')['count'] ?? 0);

        return ($products + $courses) > 1;
    }

    private function sendProductClosed(int $user): void
    {
        $buttons = [[$this->button($this->ui($user, 'catalog'), 'catalog:0')]];
        if ($this->allowProjects) {
            $buttons[] = [$this->button($this->ui($user, 'home'), 'menu')];
        }
        $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'product_closed'), $buttons);
    }

    private function openProductByPublicId(int $user, string $publicId, bool $preview = false): void
    {
        $product = $this->getProductByPublicId($publicId);
        $allowDraft = $preview && in_array($user, $this->admins, true);
        if (! $product || (! $allowDraft && ! $product['published'])) {
            $this->sendProductClosed($user);

            return;
        }
        if ($allowDraft) {
            $this->setSetting("preview_product_{$user}", json_encode([
                'product_id' => (int) $product['id'],
                'expires_at' => time() + 3600,
            ], JSON_THROW_ON_ERROR));
        } else {
            $this->query('DELETE FROM bot_bot_settings WHERE {{store}} = store_id AND name = ?', ["preview_product_{$user}"]);
        }
        $this->product($user, (int) $product['id'], allowDraft: $allowDraft);
    }

    private function product(int $user, int $id, int $folderId = 0, bool $preview = false, ?array $promo = null, bool $allowDraft = false): void
    {
        $product = $this->getProduct($id);
        $allowUnpublished = $preview || $allowDraft || $this->isPreviewingProduct($user, $id);
        if (! $product || (! $allowUnpublished && ! $product['published'])) {
            $this->sendProductClosed($user);

            return;
        }
        $this->sendProductOffer($user, $product, $folderId, $preview, $promo);
    }

    private function productFolder(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,18})$/D', $argument, $match)) {
            $this->product($user, (int) $match[1], (int) $match[2]);
        }
    }

    private function sendProductOffer(int $user, array $product, int $folderId = 0, bool $preview = false, ?array $promo = null): void
    {
        $id = (int) $product['id'];
        $locale = $preview ? $this->adminLocale($user) : $this->language($user);
        $tariffSlot = (! $preview && $folderId === 0) ? $this->botMessageSlot($locale, 'tariff_plans') : null;
        $hasCustomBody = $tariffSlot !== null && ($tariffSlot['body'] ?? '') !== '';
        if ($hasCustomBody) {
            $text = (string) $tariffSlot['body'];
        } else {
            $text = $product['title'];
            $description = trim((string) ($product['description'] ?? ''));
            $text .= "\n\n".($description !== '' ? $description : BotLocale::text($locale, 'product_default_desc'));
        }
        if ($promo !== null) {
            $text .= "\n\n".BotLocale::text($locale, 'promo_applied', ['code' => $promo['code'], 'percent' => $promo['percent']]);
        }

        $buttons = [];
        if ($folderId === 0) {
            $folders = $this->query(
                'SELECT DISTINCT f.id, f.title, f.sort_order FROM {{read:tariff_folders:f}}
                 JOIN {{read:tariffs:t}} ON t.folder_id = f.id AND t.enabled = 1
                 WHERE f.product_id = ? ORDER BY f.sort_order, f.id',
                [$id],
            )->fetchAll();
            foreach ($folders as $folder) {
                $buttons[] = [$this->button('📁 '.$folder['title'], "prod_folder:{$id}.{$folder['id']}")];
            }
            $tariffs = $this->query(
                'SELECT * FROM {{read:tariffs}} WHERE product_id = ? AND folder_id IS NULL AND enabled = 1 ORDER BY sort_order, id DESC',
                [$id],
            )->fetchAll();
        } else {
            $folder = $this->getTariffFolder($folderId);
            if ($folder && (int) $folder['product_id'] === $id) {
                $text .= "\n\n📁 ".$folder['title'];
            }
            $tariffs = $this->query(
                'SELECT * FROM {{read:tariffs}} WHERE product_id = ? AND folder_id = ? AND enabled = 1 ORDER BY sort_order, id DESC',
                [$id, $folderId],
            )->fetchAll();
        }

        foreach ($tariffs as $tariff) {
            $suffix = $promo !== null ? ".{$promo['code']}" : '';
            $buttons[] = [$this->button($this->buyerTariffButtonLabel($locale, $tariff, $promo), "tariff:{$tariff['id']}{$suffix}")];
        }

        if (! $preview) {
            if ($this->hasActiveProductPromos($id)) {
                $buttons[] = [$this->button($this->ui($user, 'enter_promo'), "promo_prod:{$id}")];
            }
            if ($this->giftsEnabled()) {
                $buttons[] = [$this->button($this->ui($user, 'gift_button'), "gift_prod:{$id}")];
            }
        }

        if ($preview) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "admin_product:{$id}")];
        } elseif ($folderId > 0) {
            $buttons[] = [$this->button($this->ui($user, 'back'), "product:{$id}")];
        } else {
            $row = [];
            if ($this->hasMultipleCatalogItems()) {
                $row[] = $this->button($this->ui($user, 'catalog'), 'catalog:0');
            }
            if ($this->allowProjects) {
                $row[] = $this->button($this->ui($user, 'home'), 'menu');
            }
            if ($row !== []) {
                $buttons[] = $row;
            }
        }

        if ($tariffSlot !== null && ($tariffSlot['url'] ?? '') !== '') {
            array_unshift($buttons, [['text' => $this->ui($user, 'open_link'), 'url' => $tariffSlot['url']]]);
        }

        $hasCustomMedia = $tariffSlot !== null && ($tariffSlot['media_kind'] ?? '') !== '' && ($tariffSlot['file_id'] ?? '') !== '';
        $mediaKind = $hasCustomMedia ? $tariffSlot['media_kind'] : ($product['media_kind'] ?? '');
        $fileId = $hasCustomMedia ? $tariffSlot['file_id'] : ($product['file_id'] ?? '');
        if ($mediaKind !== '' && $fileId !== '' && $this->hasBot()) {
            $this->sendMaterial($user, $mediaKind, $fileId, $text, $buttons, ! $preview && $this->protectContentEnabled());

            return;
        }
        $this->send($user, $text, $buttons, protected: ! $preview && $this->protectContentEnabled(), boldHeading: ! $hasCustomBody);
    }

    private function tariffFinalAmount(array $tariff, ?array $promo): int
    {
        $baseAmount = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
        if ($promo === null || $baseAmount <= 0 || $tariff['currency'] === 'FREE') {
            return $baseAmount;
        }

        return $tariff['currency'] === 'XTR'
            ? CheckoutService::discountedAmount($baseAmount, (int) $promo['percent'])
            : CheckoutService::discountedProviderPrice($tariff['currency'], $baseAmount, (int) $promo['percent']);
    }

    private function buyerTariffButtonLabel(string $locale, array $tariff, ?array $promo = null): string
    {
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
        $amount = $this->tariffFinalAmount($tariff, $promo);
        $price = $amount <= 0 || $tariff['currency'] === 'FREE'
            ? BotLocale::text($locale, 'free_badge')
            : $this->formatMoneyAmount($tariff['currency'], $amount);

        return $days > 0
            ? "{$tariff['title']} · ".BotLocale::duration($locale, $days)." · {$price}"
            : "{$tariff['title']} · {$price}";
    }

    private function parseTariffArgument(string $argument): array
    {
        [$idPart, $promoCode] = array_pad(explode('.', $argument, 2), 2, '');

        return [ctype_digit($idPart) ? (int) $idPart : 0, $promoCode];
    }

    private function customerTariff(int $user, string $argument): void
    {
        [$tariffId, $promoCode] = $this->parseTariffArgument($argument);
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        $allowUnpublished = $product && $this->isPreviewingProduct($user, (int) $product['id']);
        if (! $product || (! $allowUnpublished && ! $product['published']) || ! $tariff['enabled']) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'product_closed'), [
                [$this->button($this->ui($user, 'catalog'), 'catalog:0')],
            ]);

            return;
        }

        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id']) : null;
        $locale = $this->language($user);
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
        $amount = $this->tariffFinalAmount($tariff, $promo);
        $period = BotLocale::duration($locale, $days);
        $price = $amount <= 0 || $tariff['currency'] === 'FREE'
            ? BotLocale::text($locale, 'free_badge')
            : $this->formatMoneyAmount($tariff['currency'], $amount);

        $text = "{$product['title']} — {$tariff['title']}\n\n"
            .$this->ui($user, 'access_period')."{$period}\n"
            .$this->ui($user, 'tariff_price_line', ['price' => $price]);
        if ($promo !== null) {
            $text .= "\n".BotLocale::text($locale, 'promo_applied', ['code' => $promo['code'], 'percent' => $promo['percent']]);
        }
        if ($tariff['kind'] === 'trial') {
            $mainPeriod = BotLocale::duration($locale, (int) $tariff['days']);
            $mainPrice = (int) $tariff['amount'] > 0
                ? $this->formatMoneyAmount($tariff['currency'], (int) $tariff['amount'])
                : BotLocale::text($locale, 'free_badge');
            $text .= "\n".$this->ui($user, 'tariff_after_trial', ['period' => $mainPeriod, 'price' => $mainPrice]);
        }
        $text .= $this->formatCourseListSection($user, $this->tariffEffectiveCourseIds((int) $product['id'], $tariffId));

        $suffix = $promo !== null ? ".{$promo['code']}" : '';
        $buttons = [];
        if ($amount === 0 || $tariff['currency'] === 'FREE') {
            $buttons[] = [$this->button($this->ui($user, $promo !== null ? 'promo_free_checkout' : 'enroll_free'), "buy_tariff:{$tariffId}{$suffix}")];
        } else {
            $starsAdded = false;
            foreach ($this->tariffAllowedPaymentSystems($tariff) as $system) {
                if ($system['provider'] === 'stars' && ! $starsAdded) {
                    $starsAmount = $this->tariffStarsAmount($tariff, $promo, $system);
                    if ($starsAmount !== null && $starsAmount > 0) {
                        $buttons[] = [$this->button($this->ui($user, 'buy', ['amount' => $starsAmount]), "buy_tariff:{$tariffId}{$suffix}")];
                        $starsAdded = true;
                    }
                } elseif ($system['provider'] === 'manual') {
                    $buttons[] = [$this->button($system['title'], "buy_manual:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'crypto') {
                    $buttons[] = [$this->button($system['title'], "buy_crypto:{$tariffId}.{$system['id']}{$suffix}")];
                }
            }
            if ($tariff['currency'] !== 'XTR' && $this->checkout !== null) {
                $available = $this->checkout->availableForTariff($tariffId, $tariff['currency'], (int) ($tariff['kind'] === 'trial' ? $tariff['trial_amount'] : $tariff['amount']));
                unset($available['test']);
                if ($this->hasActivePaymentSystem('crypto') && in_array($tariff['currency'], self::CRYPTO_CURRENCIES, true)) {
                    unset($available['crypto']);
                }
                if ($available !== []) {
                    $urlParams = ['product' => $product['id'], 'tariff' => $tariffId, 'lang' => $locale];
                    if ($promo !== null) {
                        $urlParams['promo'] = $promo['code'];
                    }
                    $buttons[] = [['text' => $this->ui($user, 'go_to_payment'), 'url' => $this->checkout->link('product', $urlParams)]];
                }
            }
        }
        if ($this->isTestPaymentEnabled()) {
            $buttons[] = [$this->button($this->ui($user, 'test_enroll'), "test_buy_tariff:{$tariffId}")];
        }
        if ($buttons === []) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [
                [$this->button($this->ui($user, 'back'), "product:{$product['id']}")],
            ]);

            return;
        }
        $buttons[] = [$this->button($this->ui($user, 'back'), "product:{$product['id']}")];

        $this->send($user, $text, $buttons);
    }

    private function tariffPurchaseTerms(int $user, string $argument, bool $accepted = false): void
    {
        [$tariffId, $promoCode] = $this->parseTariffArgument($argument);
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        $allowUnpublished = $product && $this->isPreviewingProduct($user, (int) $product['id']);
        if (! $product || (! $allowUnpublished && ! $product['published']) || ! $tariff['enabled']) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'product_closed'), [
                [$this->button($this->ui($user, 'catalog'), 'catalog:0')],
            ]);

            return;
        }

        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id']) : null;
        $sourceAmount = $this->tariffFinalAmount($tariff, $promo);
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];

        if ($sourceAmount <= 0 || $tariff['currency'] === 'FREE') {
            $this->transaction(function () use ($user, $product, $tariff, $days, $promo): void {
                $now = time();
                if ($promo !== null) {
                    $this->query('UPDATE bot_promo_codes SET uses = uses + 1 WHERE {{store}} = store_id AND id = ?', [$promo['id']]);
                }
                $this->grantProductAccess($user, $product, $tariff, "tariff:{$tariff['id']}:{$now}", $now, $days, 'enroll', "tariff_enroll:{$tariff['id']}:{$now}");
            });
            $this->send($user, $this->ui($user, 'product_enrolled'), $this->afterProductAccessButtons($user));

            return;
        }

        $starsSystem = $this->tariffStarsPaymentSystem($tariff);
        $amount = $this->tariffStarsAmount($tariff, $promo, $starsSystem);
        if ($starsSystem === null || $amount === null || $amount <= 0) {
            $this->customerTariff($user, $argument);

            return;
        }

        $suffix = $promo !== null ? ".{$promo['code']}" : '';
        if (! $accepted) {
            $buttons = $this->legalDocumentButtons($user);
            $buttons[] = [$this->button($this->ui($user, 'accept_invoice'), "tariff_terms:{$tariffId}{$suffix}")];
            $buttons[] = [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")];
            $term = BotLocale::duration($this->language($user), $days);
            $this->sendSlot($user, 'stars_offer', $this->ui($user, 'stars_offer', ['amount' => $amount, 'term' => $term]), $buttons, replace: [
                'amount' => $amount, 'term' => $term,
            ]);

            return;
        }

        $firstCourse = $this->tariffEffectiveCourseIds((int) $product['id'], (int) $tariff['id'])[0] ?? 0;
        $payload = bin2hex(random_bytes(16));
        $this->query(
            'INSERT INTO bot_orders (store_id, payload, user_id, course_id, product_id, tariff_id, stars, quote_currency, quote_amount, days, issued_at, promo_id, promo_code)
             VALUES ({{store}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $payload,
                $user,
                $firstCourse,
                $product['id'],
                $tariff['id'],
                $amount,
                $tariff['currency'] !== 'XTR' ? $tariff['currency'] : null,
                $tariff['currency'] !== 'XTR' ? $sourceAmount : null,
                $days,
                time(),
                $promo['id'] ?? null,
                $promo['code'] ?? null,
            ],
        );
        $this->invoice($user, $payload);
    }

    private function submitTariffStarsEmail(int $user, int $tariffId, string $email): void
    {
        $this->tariffPurchaseTerms($user, $tariffId, true);
    }

    private function testTariffPurchase(int $user, int $tariffId): void
    {
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        if (! $product || ! $product['published'] || ! $tariff['enabled'] || ! $this->isTestPaymentEnabled()) {
            return;
        }
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
        $this->transaction(function () use ($user, $product, $tariff, $days): void {
            $now = time();
            $this->grantProductAccess($user, $product, $tariff, "test:{$now}", $now, $days, 'purchase', "test_purchase:{$user}:{$now}");
        });
        $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), $this->afterProductAccessButtons($user));
    }

    private function grantProductAccess(
        int $user,
        array $product,
        ?array $tariff,
        string $source,
        int $startTimestamp,
        int $days,
        string $event = 'purchase',
        string $eventKey = '',
    ): void {
        $productId = (int) $product['id'];
        $courseIds = $tariff !== null
            ? $this->tariffEffectiveCourseIds($productId, (int) $tariff['id'])
            : $this->productResourceCourseIds($productId);
        $latestExpiry = $this->row(
            'SELECT MAX(expires_at) AS expires_at FROM {{read:product_subscriptions}} WHERE user_id = ? AND product_id = ? AND revoked = 0 AND (expires_at IS NULL OR expires_at > ?)',
            [$user, $productId, $startTimestamp],
        );
        $subStart = max($startTimestamp, (int) ($latestExpiry['expires_at'] ?? $startTimestamp));
        $hasUnlimited = $this->row(
            'SELECT 1 FROM {{read:product_subscriptions}} WHERE user_id = ? AND product_id = ? AND revoked = 0 AND expires_at IS NULL LIMIT 1',
            [$user, $productId],
        ) !== null;
        $subExpires = ($days === 0 || $hasUnlimited) ? null : ($subStart + $days * BotConfig::DAY);

        $this->query(
            'INSERT INTO bot_product_subscriptions (store_id, id, user_id, product_id, tariff_id, source, started_at, expires_at, revoked)
             VALUES ({{store}}, {{next:product_subscriptions}}, ?, ?, ?, ?, ?, ?, 0)',
            [$user, $productId, $tariff ? (int) $tariff['id'] : null, $source, $startTimestamp, $subExpires],
        );

        foreach ($courseIds as $courseId) {
            $existing = $this->access($user, $courseId);
            $courseStart = max($startTimestamp, (int) ($existing['expires_at'] ?? $startTimestamp));
            $this->grant($user, $courseId, $source, $courseStart, $days);
            if ($event !== '' && $eventKey !== '') {
                $this->enqueue($event, "{$eventKey}:c{$courseId}", $user, $courseId, $startTimestamp);
            }
        }
    }

    private function beginManualTariffCheckout(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})(?:\.([A-Z0-9_-]{1,32}))?$/iD', $argument, $match)) {
            return;
        }
        $tariffId = (int) $match[1];
        $psId = (int) $match[2];
        $promoCode = $match[3] ?? '';
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        $allowUnpublished = $product && $this->isPreviewingProduct($user, (int) $product['id']);
        if (! $product || (! $allowUnpublished && ! $product['published']) || ! $tariff['enabled']) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'product_closed'), [
                [$this->button($this->ui($user, 'catalog'), 'catalog:0')],
            ]);

            return;
        }
        $system = $this->paymentSystemById($psId);
        $details = trim((string) ($system['details'] ?? ''));
        if (! $system
            || $system['provider'] !== 'manual'
            || ! $this->isPaymentSystemReadyForTariffCurrency($system, (string) $tariff['currency'])
            || ! $this->isPaymentSystemAllowedForTariff($tariff, $psId)) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [
                [$this->button($this->ui($user, 'back'), "product:{$product['id']}")],
            ]);

            return;
        }

        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id']) : null;
        $amount = $this->tariffFinalAmount($tariff, $promo);
        if ($amount <= 0 || $tariff['currency'] === 'FREE') {
            $this->tariffPurchaseTerms($user, $tariffId.($promo !== null ? ".{$promo['code']}" : ''));

            return;
        }
        $charge = $this->manualPaymentChargeForTariff($system, (string) $tariff['currency'], $amount);
        if ($charge === null) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [
                [$this->button($this->ui($user, 'back'), "product:{$product['id']}")],
            ]);

            return;
        }

        $this->saveSubscriberState($user, [
            'type' => 'manual_receipt',
            'tariff_id' => $tariffId,
            'ps_id' => $psId,
            'promo_id' => $promo ? (int) $promo['id'] : null,
            'promo_code' => $promo['code'] ?? null,
            'pay_currency' => $charge['currency'],
            'pay_amount' => $charge['amount'],
        ]);

        $cancelAction = "buy_manual_cancel:{$tariffId}".($promo !== null ? ".{$promo['code']}" : '');
        $priceText = $this->formatManualChargeLabel($charge, (string) $tariff['currency'], $amount);
        $instructionsText = $this->ui($user, 'manual_buyer_instructions', [
            'payment' => $system['title'],
            'product' => $product['title'],
            'tariff' => $tariff['title'],
            'amount' => $priceText,
            'details' => $details,
        ]);
        $buttons = [
            [$this->button($this->ui($user, 'manual_btn_cancel'), $cancelAction)],
        ];
        $mediaKind = (string) ($system['media_kind'] ?? '');
        $fileId = (string) ($system['file_id'] ?? '');
        if ($mediaKind !== '' && $fileId !== '' && $this->hasBot()) {
            if ($mediaKind !== 'video_note' && mb_strlen($instructionsText) <= 1024) {
                $this->sendMaterial($user, $mediaKind, $fileId, $instructionsText, $buttons, protected: false);

                return;
            }
            $this->withVanishingAnchor(fn () => $this->sendMaterial($user, $mediaKind, $fileId, '', [], protected: false));
        }
        $this->send($user, $instructionsText, $buttons);
    }

    private function submitManualReceipt(int $user, array $message, int $updateId): bool
    {
        $state = $this->subscriberState($user);
        if (! is_array($state) || ($state['type'] ?? '') !== 'manual_receipt') {
            return false;
        }

        $tariffId = (int) ($state['tariff_id'] ?? 0);
        $psId = (int) ($state['ps_id'] ?? 0);
        $promoCode = (string) ($state['promo_code'] ?? '');
        $content = $this->lessonContent($message);
        if ($content === null) {
            $cancelAction = "buy_manual_cancel:{$tariffId}".($promoCode !== '' ? ".{$promoCode}" : '');
            $this->send($user, $this->ui($user, 'manual_receipt_invalid'), [
                [$this->button($this->ui($user, 'manual_btn_cancel'), $cancelAction)],
            ]);

            return true;
        }

        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        $allowUnpublished = $product && $this->isPreviewingProduct($user, (int) $product['id']);
        $system = $this->paymentSystemById($psId);
        if (! $product
            || (! $allowUnpublished && ! $product['published'])
            || ! $tariff['enabled']
            || ! $system
            || $system['provider'] !== 'manual'
            || ! $this->isPaymentSystemReadyForTariffCurrency($system, (string) $tariff['currency'])
            || ! $this->isPaymentSystemAllowedForTariff($tariff, $psId)) {
            $this->clearSubscriberState($user);
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [
                [$this->button($this->ui($user, 'catalog'), 'catalog:0')],
            ]);

            return true;
        }

        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id']) : null;
        $amount = $this->tariffFinalAmount($tariff, $promo);
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];

        if ($amount <= 0 || $tariff['currency'] === 'FREE') {
            $this->clearSubscriberState($user);
            $this->tariffPurchaseTerms($user, $tariffId.($promo !== null ? ".{$promo['code']}" : ''));

            return true;
        }
        $charge = $this->manualPaymentChargeForTariff($system, (string) $tariff['currency'], $amount);
        if ($charge === null) {
            $this->clearSubscriberState($user);
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [
                [$this->button($this->ui($user, 'catalog'), 'catalog:0')],
            ]);

            return true;
        }
        $payCurrency = is_string($state['pay_currency'] ?? null) && $state['pay_currency'] === $charge['currency']
            ? $state['pay_currency']
            : $charge['currency'];
        $payAmount = is_int($state['pay_amount'] ?? null) && $state['pay_amount'] > 0 && $payCurrency === $charge['currency']
            ? $state['pay_amount']
            : $charge['amount'];

        [$kind, $fileId, $body] = $content;
        $fileName = ($kind !== 'text' && is_string($message[$kind]['file_name'] ?? null))
            ? basename($message[$kind]['file_name'])
            : null;
        $receiptText = trim((string) $body);

        $subscriber = $this->row('SELECT username, first_name FROM {{read:subscribers}} WHERE user_id = ?', [$user]);
        $username = $this->actorProfile['username'] ?? ($subscriber['username'] ?? null);
        $firstName = $this->actorProfile['first_name'] ?? ($subscriber['first_name'] ?? null);

        $orderId = $this->transaction(function () use (
            $user, $username, $firstName, $product, $tariff, $system, $payCurrency, $payAmount, $days,
            $promo, $kind, $fileId, $receiptText, $updateId,
        ): int {
            $now = time();
            $this->query(
                'INSERT INTO bot_subscribers (store_id, user_id, username, first_name) VALUES ({{store}}, ?, ?, ?)
                 ON CONFLICT(store_id, user_id) DO UPDATE SET username = COALESCE(excluded.username, username), first_name = COALESCE(excluded.first_name, first_name)',
                [$user, $username, $firstName],
            );
            $this->query(
                "INSERT INTO bot_manual_orders (
                    store_id, id, user_id, username, first_name, product_id, tariff_id,
                    payment_system_id, payment_title, currency, amount, days, promo_id, promo_code,
                    receipt_kind, receipt_file_id, receipt_text, state, created_at
                ) VALUES ({{store}}, {{next:manual_orders}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)",
                [
                    $user,
                    $username,
                    $firstName,
                    (int) $product['id'],
                    (int) $tariff['id'],
                    (int) $system['id'],
                    (string) $system['title'],
                    $payCurrency,
                    $payAmount,
                    $days,
                    $promo ? (int) $promo['id'] : null,
                    $promo['code'] ?? null,
                    $kind,
                    $fileId,
                    $receiptText !== '' ? $receiptText : null,
                    $now,
                ],
            );
            $id = (int) $this->database->lastInsertId();
            $this->clearSubscriberState($user);
            $this->query('INSERT OR IGNORE INTO bot_processed_updates (store_id, id, received_at) VALUES ({{store}}, ?, ?)', [$updateId, $now]);

            return $id;
        });

        $priceText = $this->formatMoneyAmount($payCurrency, $payAmount);
        $this->send($user, $this->ui($user, 'manual_receipt_sent', [
            'id' => $orderId,
            'payment' => $system['title'],
            'amount' => $priceText,
        ]), [
            [$this->button($this->ui($user, 'back'), "product:{$product['id']}")],
        ]);

        $customerLabel = trim((string) $username, '@ ') !== ''
            ? '@'.ltrim((string) $username, '@')
            : (trim((string) $firstName) !== '' ? trim((string) $firstName) : (string) $user);
        $prefix = $this->projectMeta !== null ? 'p'.$this->projectMeta['id'].'|' : '';
        $projectName = $this->projectMeta !== null ? $this->projectTitle() : ('@'.($this->botUsername() ?: 'Bot'));

        foreach ($this->manualPaymentRecipients() as $recipient) {
            $commentLine = $receiptText !== ''
                ? "\n".$this->adminUi($recipient, 'manual_admin_receipt_note', ['note' => mb_substr($receiptText, 0, 250)])
                : '';
            $cardText = $this->adminUi($recipient, 'manual_admin_confirm_card', [
                'user_id' => $user,
                'customer' => $customerLabel,
                'project' => $projectName,
                'product' => $product['title'],
                'tariff' => $tariff['title'],
                'payment' => $system['title'],
                'amount' => $priceText,
                'comment_line' => $commentLine,
            ]);
            $entities = $this->boldEntitiesForLines($cardText, [
                $this->adminUi($recipient, 'manual_admin_card_hdr'),
                $this->adminUi($recipient, 'manual_admin_client_hdr'),
                $this->adminUi($recipient, 'manual_admin_project_hdr'),
            ]);
            $buttons = [
                [$this->manualOpenChatButton($recipient, $user, $username)],
                [
                    ['text' => $this->adminUi($recipient, 'btn_manual_confirm_pay'), 'callback_data' => "{$prefix}manual_ok:{$orderId}"],
                    ['text' => $this->adminUi($recipient, 'btn_manual_decline_pay'), 'callback_data' => "{$prefix}manual_no:{$orderId}"],
                ],
            ];
            try {
                $this->notifySellerChat($recipient, $kind, $fileId, $cardText, $buttons, $entities ?: null, $fileName);
            } catch (TelegramError $exception) {
                if (! in_array($exception->getCode(), [400, 403], true)) {
                    throw $exception;
                }
            }
        }

        return true;
    }

    /** Create a CryptoBot invoice for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginCryptoTariffCheckout(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})(?:\.([A-Z0-9_-]{1,32}))?$/iD', $argument, $match)) {
            return;
        }
        $tariffId = (int) $match[1];
        $psId = (int) $match[2];
        $promoCode = $match[3] ?? '';
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        $allowUnpublished = $product && $this->isPreviewingProduct($user, (int) $product['id']);
        if (! $product || (! $allowUnpublished && ! $product['published']) || ! $tariff['enabled']) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'product_closed'), [
                [$this->button($this->ui($user, 'catalog'), 'catalog:0')],
            ]);

            return;
        }
        $system = $this->paymentSystemById($psId);
        $token = $system ? $this->unsealPaymentSystemToken($system) : null;
        if (! $system
            || $system['provider'] !== 'crypto'
            || $token === null
            || ! $this->isPaymentSystemReadyForTariffCurrency($system, (string) $tariff['currency'])
            || ! $this->isPaymentSystemAllowedForTariff($tariff, $psId)) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [
                [$this->button($this->ui($user, 'back'), "product:{$product['id']}")],
            ]);

            return;
        }

        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id']) : null;
        $amount = $this->tariffFinalAmount($tariff, $promo);
        if ($amount <= 0 || $tariff['currency'] === 'FREE') {
            $this->tariffPurchaseTerms($user, $tariffId.($promo !== null ? ".{$promo['code']}" : ''));

            return;
        }
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
        $suffix = $promo !== null ? ".{$promo['code']}" : '';
        $reference = 'crp_'.bin2hex(random_bytes(8));
        $botUser = $this->botUsername();
        $gateway = CryptoBotGateway::create(
            'crypto',
            ['apiKey' => $token],
            [
                'cents' => $amount,
                'currency' => (string) $tariff['currency'],
                'accepted_assets' => $this->cryptoAcceptedAssets($system),
                'title' => mb_substr("{$product['title']} — {$tariff['title']}", 0, 128),
                'reference' => $reference,
            ],
            $this->cryptoHttpRequest(),
            ['status' => $botUser !== '' ? "https://t.me/{$botUser}" : ''],
            [],
        );
        $gatewayId = (string) ($gateway['id'] ?? '');
        $payUrl = (string) (($gateway['bot_url'] ?? '') !== '' ? $gateway['bot_url'] : ($gateway['url'] ?? ''));
        if ($gatewayId === '' || $payUrl === '') {
            $this->send($user, $this->ui($user, 'crypto_invoice_failed'), [
                [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")],
            ]);

            return;
        }

        $subscriber = $this->row('SELECT username, first_name FROM {{read:subscribers}} WHERE user_id = ?', [$user]);
        $username = $this->actorProfile['username'] ?? ($subscriber['username'] ?? null);
        $firstName = $this->actorProfile['first_name'] ?? ($subscriber['first_name'] ?? null);

        $orderId = $this->transaction(function () use (
            $user, $username, $firstName, $reference, $product, $tariff, $system,
            $amount, $days, $promo, $gatewayId, $payUrl,
        ): int {
            $now = time();
            $this->query(
                'INSERT INTO bot_subscribers (store_id, user_id, username, first_name) VALUES ({{store}}, ?, ?, ?)
                 ON CONFLICT(store_id, user_id) DO UPDATE SET username = COALESCE(excluded.username, username), first_name = COALESCE(excluded.first_name, first_name)',
                [$user, $username, $firstName],
            );
            $this->query(
                "INSERT INTO bot_crypto_orders (
                    store_id, id, reference, user_id, product_id, tariff_id, payment_system_id,
                    payment_title, currency, amount, days, promo_id, promo_code, gateway_id, pay_url, state, created_at
                ) VALUES ({{store}}, {{next:crypto_orders}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)",
                [
                    $reference,
                    $user,
                    (int) $product['id'],
                    (int) $tariff['id'],
                    (int) $system['id'],
                    (string) $system['title'],
                    (string) $tariff['currency'],
                    $amount,
                    $days,
                    $promo ? (int) $promo['id'] : null,
                    $promo['code'] ?? null,
                    $gatewayId,
                    $payUrl,
                    $now,
                ],
            );

            return (int) $this->database->lastInsertId();
        });

        $priceText = $this->formatMoneyAmount((string) $tariff['currency'], $amount);
        $text = $this->ui($user, 'crypto_buyer_invoice', [
            'payment' => (string) $system['title'],
            'product' => (string) $product['title'],
            'tariff' => (string) $tariff['title'],
            'amount' => $priceText,
        ]);
        $this->send($user, $text, [
            [['text' => $this->ui($user, 'crypto_btn_pay', ['amount' => $priceText]), 'url' => $payUrl]],
            [$this->button($this->ui($user, 'crypto_btn_check'), "crypto_check:{$orderId}")],
            [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")],
        ]);
    }

    private function checkCryptoOrder(int $user, int $orderId): void
    {
        $order = $this->row('SELECT * FROM {{read:crypto_orders}} WHERE id = ? AND user_id = ?', [$orderId, $user]);
        if (! $order) {
            return;
        }
        if ($order['state'] === 'paid') {
            $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), $this->afterProductAccessButtons($user));

            return;
        }
        if ($order['state'] === 'expired') {
            $this->answerCallbackAlert($this->ui($user, 'crypto_order_expired'), true);

            return;
        }
        $system = ! empty($order['payment_system_id']) ? $this->paymentSystemById((int) $order['payment_system_id']) : null;
        $token = $system ? $this->unsealPaymentSystemToken($system) : null;
        if ($token === null || ($order['gateway_id'] ?? '') === '') {
            $this->answerCallbackAlert($this->ui($user, 'crypto_payment_pending'), true);

            return;
        }
        $signal = CryptoBotGateway::status($token, (string) $order['gateway_id'], $this->cryptoHttpRequest());
        if ($signal !== null) {
            $result = $this->applyVerifiedCryptoSignal($signal);
            if ($result['status'] === 'paid') {
                $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), $this->afterProductAccessButtons($user));

                return;
            }
            if ($result['status'] === 'expired') {
                $this->answerCallbackAlert($this->ui($user, 'crypto_order_expired'), true);

                return;
            }
        }

        $this->answerCallbackAlert($this->ui($user, 'crypto_payment_pending'), true);
    }

    /** Atomically settle a verified CryptoBot payment or expiration signal for an in-bot order. */
    private function applyVerifiedCryptoSignal(array $signal): array
    {
        $kind = (string) ($signal['kind'] ?? '');
        $ref = (string) ($signal['ref'] ?? '');
        if ($ref === '' || ! in_array($kind, ['paid', 'expired'], true)) {
            return ['status' => 'ignored'];
        }

        return $this->transaction(function () use ($signal, $kind, $ref): array {
            $order = $this->row('SELECT * FROM {{read:crypto_orders}} WHERE reference = ?', [$ref]);
            if (! $order) {
                return ['status' => 'missing'];
            }
            if ($order['state'] === 'paid') {
                return ['status' => 'already_paid', 'order' => $order];
            }
            if ($kind === 'expired') {
                if ($order['state'] === 'pending') {
                    $this->query(
                        "UPDATE bot_crypto_orders SET state = 'expired' WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                        [(int) $order['id']],
                    );
                }

                return ['status' => 'expired', 'order' => $order];
            }
            if ((int) ($signal['cents'] ?? -1) !== (int) $order['amount']) {
                return ['status' => 'mismatch', 'order' => $order];
            }
            if (($signal['currency'] ?? '') !== '' && strtoupper((string) $signal['currency']) !== strtoupper((string) $order['currency'])) {
                return ['status' => 'mismatch', 'order' => $order];
            }
            if ($order['state'] !== 'pending') {
                return ['status' => 'ignored', 'order' => $order];
            }

            $now = time();
            $updated = $this->query(
                "UPDATE bot_crypto_orders SET state = 'paid', paid_at = ? WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                [$now, (int) $order['id']],
            );
            if ($updated->rowCount() === 0) {
                return ['status' => 'already_paid', 'order' => $order];
            }
            $order['state'] = 'paid';
            $order['paid_at'] = $now;

            if (! empty($order['promo_id'])) {
                $this->query(
                    'UPDATE bot_promo_codes SET uses = uses + 1 WHERE {{store}} = store_id AND id = ?',
                    [(int) $order['promo_id']],
                );
            }
            $product = $this->getProduct((int) $order['product_id']);
            $tariff = $this->getTariff((int) $order['tariff_id']);
            $orderId = (int) $order['id'];
            if ($product !== null) {
                $this->grantProductAccess(
                    (int) $order['user_id'],
                    $product,
                    $tariff,
                    "crypto_order:{$orderId}",
                    $now,
                    (int) $order['days'],
                    'purchase',
                    "crypto_purchase:{$orderId}",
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
                'crypto',
                $buyerRow['email'] ?? null,
                (int) $order['amount'],
                (string) $order['currency'],
                'crypto_bot',
            );

            return ['status' => 'paid', 'order' => $order];
        });
    }

    private function notifyBuyerCryptoPaymentReceived(int $buyerId): void
    {
        if (! $this->hasBot()) {
            return;
        }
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

    private function formatCourseListSection(int $user, array $courseIds): string
    {
        if ($courseIds === []) {
            return '';
        }
        $placeholders = implode(', ', array_fill(0, count($courseIds), '?'));
        $courses = $this->query(
            "SELECT id, title FROM {{read:courses}} WHERE id IN ({$placeholders}) ORDER BY id",
            array_values($courseIds),
        )->fetchAll();
        if ($courses === []) {
            return '';
        }
        $block = "\n\n".$this->ui($user, 'product_resources_header');
        foreach ($courses as $course) {
            $block .= "\n• ".$course['title'];
        }

        return $block;
    }
}
