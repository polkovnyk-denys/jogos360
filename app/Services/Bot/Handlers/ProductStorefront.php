<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Payments\CheckoutService;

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
            if ($this->checkout !== null && $this->checkout->hasActiveProductPromos($id)) {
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

    private function buyerTariffButtonLabel(string $locale, array $tariff, ?array $promo = null): string
    {
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
        $amount = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
        if ($promo !== null && $amount > 0 && $tariff['currency'] !== 'FREE') {
            $amount = $tariff['currency'] === 'XTR'
                ? CheckoutService::discountedAmount($amount, (int) $promo['percent'])
                : CheckoutService::discountedProviderPrice($tariff['currency'], $amount, (int) $promo['percent']);
        }
        $period = BotLocale::duration($locale, $days);
        $price = $amount <= 0 || $tariff['currency'] === 'FREE'
            ? BotLocale::text($locale, 'free_badge')
            : $this->formatMoneyAmount($tariff['currency'], $amount);

        return "{$tariff['title']} · {$period} · {$price}";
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
        $amount = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
        if ($promo !== null && $amount > 0 && $tariff['currency'] !== 'FREE') {
            $amount = $tariff['currency'] === 'XTR'
                ? CheckoutService::discountedAmount($amount, (int) $promo['percent'])
                : CheckoutService::discountedProviderPrice($tariff['currency'], $amount, (int) $promo['percent']);
        }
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
        } elseif ($tariff['currency'] === 'XTR') {
            if ($this->paymentsEnabled()) {
                $buttons[] = [$this->button($this->ui($user, 'buy', ['amount' => $amount]), "buy_tariff:{$tariffId}{$suffix}")];
            }
        } elseif ($this->checkout !== null) {
            $available = $this->checkout->availableForTariff($tariffId, $tariff['currency'], (int) ($tariff['kind'] === 'trial' ? $tariff['trial_amount'] : $tariff['amount']));
            unset($available['test']);
            if ($available !== []) {
                $urlParams = ['product' => $product['id'], 'tariff' => $tariffId, 'lang' => $locale];
                if ($promo !== null) {
                    $urlParams['promo'] = $promo['code'];
                }
                $buttons[] = [['text' => $this->ui($user, 'go_to_payment'), 'url' => $this->checkout->link('product', $urlParams)]];
            }
        }
        if ($this->isTestPaymentEnabled()) {
            $buttons[] = [$this->button($this->ui($user, 'test_enroll'), "test_buy_tariff:{$tariffId}")];
        }
        if ($buttons === [] && ! ($tariff['currency'] === 'XTR' && $this->paymentsEnabled())) {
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
        $baseAmount = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
        $amount = ($promo !== null && $baseAmount > 0 && $tariff['currency'] === 'XTR')
            ? CheckoutService::discountedAmount($baseAmount, (int) $promo['percent'])
            : $baseAmount;
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];

        if ($amount <= 0 || $tariff['currency'] === 'FREE') {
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

        if ($tariff['currency'] !== 'XTR' || ! $this->paymentsEnabled()) {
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
            'INSERT INTO bot_orders (store_id, payload, user_id, course_id, product_id, tariff_id, stars, days, issued_at, promo_id, promo_code)
             VALUES ({{store}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$payload, $user, $firstCourse, $product['id'], $tariff['id'], $amount, $days, time(), $promo['id'] ?? null, $promo['code'] ?? null],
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
