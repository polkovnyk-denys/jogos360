<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Payments\Gateways\CoinPaymentsGateway;
use App\Services\Bot\Payments\Gateways\CryptomusGateway;
use App\Services\Bot\Payments\Gateways\CryptoBotGateway;
use App\Services\Bot\Payments\Gateways\FreedomPayGateway;
use App\Services\Bot\Payments\Gateways\PayPalGateway;
use App\Services\Bot\Payments\Gateways\RobokassaGateway;
use App\Services\Bot\Payments\Gateways\StripeGateway;
use App\Services\Bot\Payments\Gateways\WayForPayGateway;
use App\Services\Bot\Payments\Gateways\YooMoneyGateway;
use App\Services\Bot\Payments\OrderEmailMode;
use App\Services\Bot\Telegram\TelegramApi;
use App\Services\Bot\Telegram\TelegramError;
use Illuminate\Support\Facades\Cache;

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
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,18})(?:\.([A-Z0-9_-]{1,32}))?$/iD', $argument, $match)) {
            $productId = (int) $match[1];
            $promoCode = $match[3] ?? '';
            $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, $productId) : null;
            $this->product($user, $productId, (int) $match[2], promo: $promo);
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

        $bypassVisibility = $preview || $this->isPreviewingProduct($user, $id);
        $allEnabledTariffs = $this->query(
            'SELECT * FROM {{read:tariffs}} WHERE product_id = ? AND enabled = 1 ORDER BY sort_order, id DESC',
            [$id],
        )->fetchAll();
        $visibleTariffs = $this->filterVisibleTariffsForBuyer($user, $id, $allEnabledTariffs, $bypassVisibility);

        $buttons = [];
        $visibleFolderCount = 0;
        if ($folderId === 0) {
            $folderHasVisible = [];
            foreach ($visibleTariffs as $visibleTariff) {
                if ($visibleTariff['folder_id'] !== null) {
                    $folderHasVisible[(int) $visibleTariff['folder_id']] = true;
                }
            }
            $folders = $this->query(
                'SELECT id, title FROM {{read:tariff_folders}} WHERE product_id = ? ORDER BY sort_order, id',
                [$id],
            )->fetchAll();
            $folderSuffix = $promo !== null ? ".{$promo['code']}" : '';
            foreach ($folders as $folder) {
                if (! isset($folderHasVisible[(int) $folder['id']])) {
                    continue;
                }
                $visibleFolderCount++;
                $buttons[] = [$this->button('📁 '.$folder['title'], "prod_folder:{$id}.{$folder['id']}{$folderSuffix}")];
            }
            $tariffs = array_values(array_filter(
                $visibleTariffs,
                static fn (array $tariff): bool => $tariff['folder_id'] === null,
            ));
        } else {
            $folder = $this->getTariffFolder($folderId);
            if ($folder && (int) $folder['product_id'] === $id) {
                $text .= "\n\n📁 ".$folder['title'];
            }
            $tariffs = array_values(array_filter(
                $visibleTariffs,
                static fn (array $tariff): bool => (int) ($tariff['folder_id'] ?? 0) === $folderId,
            ));
        }

        $hasVisibleOptions = $visibleFolderCount > 0 || $tariffs !== [];
        if (! $bypassVisibility && ! $hasVisibleOptions && ($folderId > 0 || $allEnabledTariffs !== [])) {
            $text .= "\n\n".$this->ui($user, 'no_visible_tariffs');
        }

        $promoTariffIds = $promo !== null ? $this->promoTariffIds((int) $promo['id']) : null;
        $promoEntities = [];
        if ($promo !== null) {
            [$text, $promoEntities] = $this->appendOfferPromoSection(
                $text,
                $locale,
                $promo,
                $folderId === 0 ? $visibleTariffs : $tariffs,
                $promoTariffIds,
            );
        }
        foreach ($tariffs as $tariff) {
            $tariffPromo = ($promo !== null && ($promoTariffIds === null || isset($promoTariffIds[(int) $tariff['id']])))
                ? $promo
                : null;
            $suffix = $tariffPromo !== null ? ".{$tariffPromo['code']}" : '';
            $buttons[] = [$this->button($this->buyerTariffButtonLabel($locale, $tariff, $tariffPromo), "tariff:{$tariff['id']}{$suffix}")];
        }

        if (! $preview) {
            if ($hasVisibleOptions && $this->hasActiveProductPromos($id)) {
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
            $this->sendMaterial(
                $user,
                $mediaKind,
                $fileId,
                $text,
                $buttons,
                ! $preview && $this->protectContentEnabled(),
                $promoEntities !== [] ? $promoEntities : null,
            );

            return;
        }
        $entities = array_merge(! $hasCustomBody ? TelegramApi::boldHeadingEntities($text) : [], $promoEntities);
        $this->send(
            $user,
            $text,
            $buttons,
            protected: ! $preview && $this->protectContentEnabled(),
            boldHeading: ! $hasCustomBody,
            entities: $entities !== [] ? $entities : null,
        );
    }

    private function buyerProductSubscriptionStatus(int $user, int $productId, int $now): array
    {
        $hasPurchased = $this->row(
            'SELECT 1 FROM {{read:product_subscriptions}} WHERE user_id = ? AND product_id = ? AND revoked = 0 LIMIT 1',
            [$user, $productId],
        ) !== null;
        $hasActive = $hasPurchased && $this->row(
            'SELECT 1 FROM {{read:product_subscriptions}} WHERE user_id = ? AND product_id = ? AND revoked = 0 AND (expires_at IS NULL OR expires_at > ?) LIMIT 1',
            [$user, $productId, $now],
        ) !== null;

        return ['purchased' => $hasPurchased, 'active' => $hasActive];
    }

    private function isTariffVisibleToUser(int $user, array $tariff, ?array $subStatus = null, ?array $userTags = null): bool
    {
        $mode = $this->tariffVisibilityMode($tariff);
        if ($mode === 'all') {
            return true;
        }
        $productId = (int) $tariff['product_id'];
        if ($mode === 'tag') {
            $tag = trim((string) ($tariff['visibility_tag'] ?? ''));
            if ($tag === '') {
                return false;
            }
            if ($userTags !== null) {
                return isset($userTags[$tag]);
            }

            return $this->row('SELECT 1 FROM {{read:subscriber_tags}} WHERE user_id = ? AND tag = ? LIMIT 1', [$user, $tag]) !== null;
        }
        $subStatus ??= $this->buyerProductSubscriptionStatus($user, $productId, time());

        return match ($mode) {
            'new' => ! $subStatus['purchased'],
            'purchased' => $subStatus['purchased'],
            'active' => $subStatus['active'],
            'inactive' => $subStatus['purchased'] && ! $subStatus['active'],
            default => true,
        };
    }

    private function filterVisibleTariffsForBuyer(int $user, int $productId, array $tariffs, bool $bypassVisibility = false): array
    {
        if ($bypassVisibility || $tariffs === []) {
            return $tariffs;
        }
        $subStatus = null;
        $userTags = null;
        $visible = [];
        foreach ($tariffs as $tariff) {
            $mode = $this->tariffVisibilityMode($tariff);
            if ($mode === 'tag' && $userTags === null) {
                $tags = $this->query('SELECT tag FROM {{read:subscriber_tags}} WHERE user_id = ?', [$user])->fetchAll(\PDO::FETCH_COLUMN);
                $userTags = array_flip(array_map('strval', $tags));
            } elseif (! in_array($mode, ['all', 'tag'], true) && $subStatus === null) {
                $subStatus = $this->buyerProductSubscriptionStatus($user, $productId, time());
            }
            if ($this->isTariffVisibleToUser($user, $tariff, $subStatus, $userTags)) {
                $visible[] = $tariff;
            }
        }

        return $visible;
    }

    private function resolveAccessibleBuyerTariff(int $user, int $tariffId, bool $respectPreview = true): ?array
    {
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        $allowUnpublished = $respectPreview && $product && $this->isPreviewingProduct($user, (int) $product['id']);
        if (! $product || (! $allowUnpublished && ! $product['published']) || ! $tariff['enabled']) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'product_closed'), [
                [$this->button($this->ui($user, 'catalog'), 'catalog:0')],
            ]);

            return null;
        }
        if (! $allowUnpublished && ! $this->isTariffVisibleToUser($user, $tariff)) {
            $this->send($user, $this->ui($user, 'tariff_visibility_unavailable'), [
                [$this->button($this->ui($user, 'back'), "product:{$product['id']}")],
            ]);

            return null;
        }

        return ['tariff' => $tariff, 'product' => $product];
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

    /**
     * Format the effective tariff price and crossed-out original price when promo lowers a paid amount.
     *
     * @return array{0: string, 1: ?string}
     */
    private function tariffPricePair(string $locale, array $tariff, ?array $promo): array
    {
        $baseAmount = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
        $finalAmount = $this->tariffFinalAmount($tariff, $promo);
        $newPrice = $finalAmount <= 0 || $tariff['currency'] === 'FREE'
            ? BotLocale::text($locale, 'free_badge')
            : $this->formatMoneyAmount($tariff['currency'], $finalAmount);
        if ($promo === null || $baseAmount <= 0 || $tariff['currency'] === 'FREE' || $finalAmount >= $baseAmount) {
            return [$newPrice, null];
        }

        return [$newPrice, $this->formatMoneyAmount($tariff['currency'], $baseAmount)];
    }

    /**
     * Append applied promo tariff list to the offer text and build strikethrough entities for old prices.
     *
     * @return array{0: string, 1: list<array{type: string, offset: int, length: int}>}
     */
    private function appendOfferPromoSection(
        string $text,
        string $locale,
        array $promo,
        array $tariffs,
        ?array $promoTariffIds,
    ): array {
        $lines = [];
        foreach ($tariffs as $tariff) {
            $tariffPromo = ($promoTariffIds === null || isset($promoTariffIds[(int) $tariff['id']]))
                ? $promo
                : null;
            if ($tariffPromo === null) {
                continue;
            }
            [$newPrice, $oldPrice] = $this->tariffPricePair($locale, $tariff, $tariffPromo);
            if ($oldPrice === null) {
                continue;
            }
            $lines[] = [
                'prefix' => "- {$tariff['title']} — {$newPrice} (",
                'old' => $oldPrice,
                'suffix' => ')',
            ];
        }
        if ($lines === []) {
            return [
                $text."\n\n".BotLocale::text($locale, 'promo_applied', ['code' => $promo['code'], 'percent' => $promo['percent']]),
                [],
            ];
        }

        $text .= "\n\n".BotLocale::text($locale, 'promo_applied_for', [
            'code' => $promo['code'],
            'percent' => $promo['percent'],
        ]);
        $entities = [];
        foreach ($lines as $line) {
            $prefix = $text."\n".$line['prefix'];
            $entities[] = [
                'type' => 'strikethrough',
                'offset' => TelegramApi::utf16Length($prefix),
                'length' => TelegramApi::utf16Length($line['old']),
            ];
            $text = $prefix.$line['old'].$line['suffix'];
        }

        return [$text, $entities];
    }

    private function strikeButtonText(string $text): string
    {
        return (string) preg_replace('/[\p{L}\p{N}\p{P}]| (?=[\p{L}\p{N}])/u', "$0\u{0336}", $text);
    }

    private function buyerTariffButtonLabel(string $locale, array $tariff, ?array $promo = null): string
    {
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
        [$price, $oldPrice] = $this->tariffPricePair($locale, $tariff, $promo);
        $priceText = $oldPrice !== null
            ? "{$price} (".$this->strikeButtonText($oldPrice).')'
            : $price;

        return $days > 0
            ? "{$tariff['title']} · ".BotLocale::duration($locale, $days)." · {$priceText}"
            : "{$tariff['title']} · {$priceText}";
    }

    private function parseTariffArgument(string $argument): array
    {
        [$idPart, $promoCode] = array_pad(explode('.', $argument, 2), 2, '');

        return [ctype_digit($idPart) ? (int) $idPart : 0, $promoCode];
    }

    private function customerTariff(int $user, string $argument): void
    {
        [$tariffId, $promoCode] = $this->parseTariffArgument($argument);
        $resolved = $this->resolveAccessibleBuyerTariff($user, $tariffId);
        if ($resolved === null) {
            return;
        }
        ['tariff' => $tariff, 'product' => $product] = $resolved;

        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id'], $tariffId) : null;
        $locale = $this->language($user);
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
        $amount = $this->tariffFinalAmount($tariff, $promo);
        $period = BotLocale::duration($locale, $days);
        [$price, $oldPrice] = $this->tariffPricePair($locale, $tariff, $promo);

        $priceHeader = "{$product['title']} — {$tariff['title']}\n\n"
            .$this->ui($user, 'access_period')."{$period}\n";
        $promoEntities = [];
        if ($oldPrice !== null) {
            $promoEntities[] = [
                'type' => 'strikethrough',
                'offset' => TelegramApi::utf16Length($priceHeader.$this->ui($user, 'tariff_price_line', ['price' => "{$price} ("])),
                'length' => TelegramApi::utf16Length($oldPrice),
            ];
            $priceText = "{$price} ({$oldPrice})";
        } else {
            $priceText = $price;
        }
        $text = $priceHeader.$this->ui($user, 'tariff_price_line', ['price' => $priceText]);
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
                } elseif ($system['provider'] === 'coinpayments') {
                    $buttons[] = [$this->button($system['title'], "buy_coinpayments:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'cryptomus') {
                    $buttons[] = [$this->button('💎 '.$system['title'], "buy_cryptomus:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'stripe') {
                    $buttons[] = [$this->button($system['title'], "buy_stripe:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'wayforpay') {
                    $buttons[] = [$this->button($system['title'], "buy_wayforpay:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'paypal') {
                    $buttons[] = [$this->button($system['title'], "buy_paypal:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'freedompay_kz') {
                    $buttons[] = [$this->button($system['title'], "buy_freedompay_kz:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'freedompay_kg') {
                    $buttons[] = [$this->button($system['title'], "buy_freedompay_kg:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'freedompay_uz') {
                    $buttons[] = [$this->button($system['title'], "buy_freedompay_uz:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'yoomoney') {
                    $buttons[] = [$this->button($system['title'], "buy_yoomoney:{$tariffId}.{$system['id']}{$suffix}")];
                } elseif ($system['provider'] === 'robokassa_kz') {
                    $buttons[] = [$this->button($system['title'], "buy_robokassa_kz:{$tariffId}.{$system['id']}{$suffix}")];
                }
            }
            if ($tariff['currency'] !== 'XTR' && $this->checkout !== null) {
                $payable = (int) ($tariff['kind'] === 'trial' ? $tariff['trial_amount'] : $tariff['amount']);
                $available = $this->checkout->availableForTariff($tariffId, $tariff['currency'], $payable);
                unset($available['test']);
                if ($this->hasActivePaymentSystem('crypto') && in_array($tariff['currency'], self::CRYPTO_CURRENCIES, true)) {
                    unset($available['crypto']);
                }
                foreach (['coinpayments', 'cryptomus', 'stripe', 'wayforpay', 'paypal', 'freedompay_kz', 'freedompay_kg', 'freedompay_uz', 'yoomoney', 'robokassa_kz'] as $hostedProvider) {
                    if ($this->hasProviderSystemForCurrency($hostedProvider, $tariff['currency'], $payable > 0 ? $payable : 100)) {
                        unset($available[$hostedProvider]);
                    }
                }
                if ($available !== []) {
                    $urlParams = ['product' => $product['id'], 'tariff' => $tariffId, 'lang' => $locale];
                    if ($promo !== null) {
                        $urlParams['promo'] = $promo['code'];
                    }
                    $buttons[] = [$this->webTariffButton($user, $this->ui($user, 'go_to_payment'), $urlParams)];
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

        $entities = array_merge(TelegramApi::boldHeadingEntities($text), $promoEntities);
        $this->send($user, $text, $buttons, entities: $entities !== [] ? $entities : null);
    }

    private function webTariffButton(int $user, string $label, array $params, bool $answered = false): array
    {
        $mode = $this->orderEmailMode($params['product']);
        if ($mode !== OrderEmailMode::Disabled) {
            $email = $this->savedOrderEmail($user);
            if ($email === null && (! $answered || $mode === OrderEmailMode::Required)) {
                $action = isset($params['gift']) ? 'gift_web' : 'buy_web';
                $suffix = isset($params['promo']) ? '.'.$params['promo'] : '';

                return $this->button($label, "{$action}:{$params['tariff']}{$suffix}");
            }
            // Keep the address out of URLs and the public checkout HTML.
            $token = bin2hex(random_bytes(16));
            Cache::put($this->checkoutEmailKey($params['product'], $params['tariff'], $token), $email ?? '', 1800);
            $params['email_ref'] = $token;
        }

        return ['text' => $label, 'url' => $this->checkout->link('product', $params)];
    }

    private function beginWebTariffCheckout(int $user, string $argument, bool $gift, bool $skipEmail = false): void
    {
        [$tariffId, $promoCode] = $this->parseTariffArgument($argument);
        if ($this->checkout === null || ($gift && ! $this->giftsEnabled())) {
            return;
        }
        $resolved = $this->resolveAccessibleBuyerTariff($user, $tariffId, respectPreview: false);
        if ($resolved === null) {
            return;
        }
        $productId = $resolved['product']['id'];
        $params = ['product' => $productId, 'tariff' => $tariffId, 'lang' => $this->language($user)];
        if ($gift) {
            $params['gift'] = 1;
        } elseif ($promoCode !== '' && $this->findValidProductPromo($promoCode, $productId, $tariffId)) {
            $params['promo'] = $promoCode;
        }
        $back = $gift ? "gift_prod:{$productId}" : "tariff:{$argument}";
        if ($this->requestOrderEmail($user, $productId, $gift ? 'gift_web' : 'web', $argument, $back, $skipEmail)) {
            return;
        }
        $this->send($user, $resolved['product']['title'].' — '.$resolved['tariff']['title'], [
            [$this->webTariffButton($user, $this->ui($user, 'go_to_payment'), $params, answered: true)],
            [$this->button($this->ui($user, 'back'), $back)],
        ]);
    }

    private function tariffPurchaseTerms(int $user, string $argument, bool $accepted = false, bool $skipEmail = false): void
    {
        [$tariffId, $promoCode] = $this->parseTariffArgument($argument);
        $resolved = $this->resolveAccessibleBuyerTariff($user, $tariffId);
        if ($resolved === null) {
            return;
        }
        ['tariff' => $tariff, 'product' => $product] = $resolved;

        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id'], $tariffId) : null;
        $sourceAmount = $this->tariffFinalAmount($tariff, $promo);
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];

        if ($sourceAmount <= 0 || $tariff['currency'] === 'FREE') {
            if ($this->requestOrderEmail($user, $product['id'], 'free', $argument, "tariff:{$argument}", $skipEmail)) {
                return;
            }
            $this->transaction(function () use ($user, $product, $tariff, $days, $promo): void {
                $now = time();
                if ($promo !== null) {
                    $this->query('UPDATE bot_promo_codes SET uses = uses + 1 WHERE {{store}} = store_id AND id = ?', [$promo['id']]);
                }
                $source = $promo !== null
                    ? "promo:{$promo['code']}:{$tariff['id']}:{$now}"
                    : "tariff:{$tariff['id']}:{$now}";
                $this->grantProductAccess($user, $product, $tariff, $source, $now, $days, 'enroll', "tariff_enroll:{$tariff['id']}:{$now}");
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
        $storeId = $this->database->storeId ?? 0;
        $check = \App\Services\Bot\Platform\RevenueLimitService::checkAndReserve($storeId, 'stars_payment', $payload, $amount, 'XTR');
        if (! $check['allowed']) {
            $this->send($user, $this->ui($user, 'purchases_unavailable'), [
                [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")],
            ]);

            return;
        }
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

    private function testTariffPurchase(int $user, int $tariffId, bool $skipEmail = false): void
    {
        if (! $this->isTestPaymentEnabled()) {
            return;
        }
        $resolved = $this->resolveAccessibleBuyerTariff($user, $tariffId, respectPreview: false);
        if ($resolved === null) {
            return;
        }
        ['tariff' => $tariff, 'product' => $product] = $resolved;
        if ($this->requestOrderEmail($user, $product['id'], 'test', (string) $tariffId, "tariff:{$tariffId}", $skipEmail)) {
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

    private function beginManualTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})(?:\.([A-Z0-9_-]{1,32}))?$/iD', $argument, $match)) {
            return;
        }
        $tariffId = (int) $match[1];
        $psId = (int) $match[2];
        $promoCode = $match[3] ?? '';
        $resolved = $this->resolveAccessibleBuyerTariff($user, $tariffId);
        if ($resolved === null) {
            return;
        }
        ['tariff' => $tariff, 'product' => $product] = $resolved;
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

        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id'], $tariffId) : null;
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

        $back = "tariff:{$tariffId}".($promo !== null ? ".{$promo['code']}" : '');
        if ($this->requestOrderEmail($user, $product['id'], 'manual', $argument, $back, $skipEmail)) {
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
        $priceText = $this->formatConvertedChargeLabel($charge, (string) $tariff['currency'], $amount);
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

        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id'], $tariffId) : null;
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

    private function hasProviderSystemForCurrency(string $provider, string $currency, int $referenceAmount): bool
    {
        foreach ($this->query('SELECT * FROM {{read:payment_systems}} WHERE provider = ?', [$provider])->fetchAll() as $system) {
            if ($this->isPaymentSystemReadyForTariffCurrency($system, $currency, $referenceAmount)) {
                return true;
            }
        }

        return false;
    }

    private function resolveProviderTariffContext(int $user, string $argument, string $provider): ?array
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})(?:\.([A-Z0-9_-]{1,32}))?$/iD', $argument, $match)) {
            return null;
        }
        $tariffId = (int) $match[1];
        $psId = (int) $match[2];
        $promoCode = $match[3] ?? '';
        $resolved = $this->resolveAccessibleBuyerTariff($user, $tariffId);
        if ($resolved === null) {
            return null;
        }
        ['tariff' => $tariff, 'product' => $product] = $resolved;
        $promo = $promoCode !== '' ? $this->findValidProductPromo($promoCode, (int) $product['id'], $tariffId) : null;
        $amount = $this->tariffFinalAmount($tariff, $promo);
        if ($amount <= 0 || $tariff['currency'] === 'FREE') {
            $this->tariffPurchaseTerms($user, $tariffId.($promo !== null ? ".{$promo['code']}" : ''));

            return null;
        }
        $system = $this->paymentSystemById($psId);
        $payable = ($tariff['kind'] ?? 'regular') === 'trial'
            ? (int) ($tariff['trial_amount'] ?? 0)
            : (int) ($tariff['amount'] ?? 0);
        if (! $system
            || $system['provider'] !== $provider
            || ! $this->isPaymentSystemReadyForTariffCurrency($system, (string) $tariff['currency'], $payable > 0 ? $payable : 100)
            || ! $this->isPaymentSystemAllowedForTariff($tariff, $psId)) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [
                [$this->button($this->ui($user, 'back'), "product:{$product['id']}")],
            ]);

            return null;
        }

        return [
            'tariff' => $tariff,
            'product' => $product,
            'system' => $system,
            'promo' => $promo,
            'amount' => $amount,
            'days' => $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'],
            'suffix' => $promo !== null ? ".{$promo['code']}" : '',
        ];
    }

    private function recordPendingProviderOrder(
        string $table,
        int $user,
        array $product,
        array $tariff,
        array $system,
        string $reference,
        string $payCurrency,
        int $payAmount,
        int $days,
        ?array $promo,
        string $gatewayId,
        string $payUrl,
        ?string $sourceCurrency = null,
        ?int $sourceAmount = null,
    ): int {
        $subscriber = $this->row('SELECT username, first_name FROM {{read:subscribers}} WHERE user_id = ?', [$user]);
        $username = $this->actorProfile['username'] ?? ($subscriber['username'] ?? null);
        $firstName = $this->actorProfile['first_name'] ?? ($subscriber['first_name'] ?? null);

        return $this->transaction(function () use (
            $table, $user, $username, $firstName, $reference, $product, $tariff, $system,
            $payCurrency, $payAmount, $days, $promo, $gatewayId, $payUrl, $sourceCurrency, $sourceAmount,
        ): int {
            $now = time();
            $this->query(
                'INSERT INTO bot_subscribers (store_id, user_id, username, first_name) VALUES ({{store}}, ?, ?, ?)
                 ON CONFLICT(store_id, user_id) DO UPDATE SET username = COALESCE(excluded.username, username), first_name = COALESCE(excluded.first_name, first_name)',
                [$user, $username, $firstName],
            );
            $hasSource = $sourceCurrency !== null && $sourceAmount !== null;
            $columns = $hasSource
                ? 'store_id, id, reference, user_id, product_id, tariff_id, payment_system_id, payment_title, currency, amount, source_currency, source_amount, days, promo_id, promo_code, gateway_id, pay_url, state, created_at'
                : 'store_id, id, reference, user_id, product_id, tariff_id, payment_system_id, payment_title, currency, amount, days, promo_id, promo_code, gateway_id, pay_url, state, created_at';
            $placeholders = $hasSource
                ? '{{store}}, {{next:'.$table.'}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', ?'
                : '{{store}}, {{next:'.$table.'}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', ?';
            $params = [
                $reference,
                $user,
                (int) $product['id'],
                (int) $tariff['id'],
                (int) $system['id'],
                (string) $system['title'],
                $payCurrency,
                $payAmount,
            ];
            if ($hasSource) {
                $params[] = $sourceCurrency;
                $params[] = $sourceAmount;
            }
            array_push(
                $params,
                $days,
                $promo ? (int) $promo['id'] : null,
                $promo['code'] ?? null,
                $gatewayId,
                $payUrl,
                $now,
            );
            $this->query("INSERT INTO bot_{$table} ({$columns}) VALUES ({$placeholders})", $params);

            return (int) $this->database->lastInsertId();
        });
    }

    /** Create a CryptoBot invoice for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginCryptoTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $ctx = $this->resolveProviderTariffContext($user, $argument, 'crypto');
        if ($ctx === null) {
            return;
        }
        ['tariff' => $tariff, 'product' => $product, 'system' => $system, 'promo' => $promo, 'amount' => $amount, 'days' => $days, 'suffix' => $suffix] = $ctx;
        $token = $this->unsealPaymentSystemToken($system);
        if ($token === null) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [
                [$this->button($this->ui($user, 'back'), "product:{$product['id']}")],
            ]);

            return;
        }
        $tariffId = (int) $tariff['id'];
        if ($this->requestOrderEmail($user, $product['id'], 'crypto', $argument, "tariff:{$tariffId}{$suffix}", $skipEmail)) {
            return;
        }
        $reference = 'crp_'.bin2hex(random_bytes(8));
        $storeId = $this->database->storeId ?? 0;
        $check = \App\Services\Bot\Platform\RevenueLimitService::checkAndReserve(
            $storeId,
            'crypto_orders',
            $reference,
            $amount,
            (string) $tariff['currency'],
        );
        if (! $check['allowed']) {
            $this->send($user, $this->ui($user, 'purchases_unavailable'), [
                [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")],
            ]);

            return;
        }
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
            $this->paymentHttpRequest(),
            ['status' => $botUser !== '' ? "https://t.me/{$botUser}" : ''],
            [],
        );
        $gatewayId = (string) ($gateway['id'] ?? '');
        $payUrl = (string) (($gateway['bot_url'] ?? '') !== '' ? $gateway['bot_url'] : ($gateway['url'] ?? ''));
        if ($gatewayId === '' || $payUrl === '') {
            \App\Services\Bot\Platform\RevenueLimitService::releaseReservation($storeId, 'crypto_orders', $reference);
            $this->send($user, $this->ui($user, 'crypto_invoice_failed'), [
                [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")],
            ]);

            return;
        }

        $orderId = $this->recordPendingProviderOrder(
            'crypto_orders', $user, $product, $tariff, $system, $reference, (string) $tariff['currency'], $amount, $days, $promo, $gatewayId, $payUrl,
        );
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

    /** Launch hosted checkout for Stripe or WayForPay using shared tariff context, FX conversion, and invoice card rendering. */
    private function beginHostedProviderCheckout(
        int $user,
        string $argument,
        string $provider,
        string $table,
        string $refPrefix,
        callable $resolveCredentials,
        callable $resolveCharge,
        callable $createInvoice,
        string $checkPrefix,
        string $invoiceKey,
        string $payButtonKey,
        string $checkButtonKey,
        string $failedKey,
        bool $skipEmail,
    ): void {
        $ctx = $this->resolveProviderTariffContext($user, $argument, $provider);
        if ($ctx === null) {
            return;
        }
        ['tariff' => $tariff, 'product' => $product, 'system' => $system, 'promo' => $promo, 'amount' => $amount, 'days' => $days, 'suffix' => $suffix] = $ctx;
        $tariffId = (int) $tariff['id'];
        $keys = $resolveCredentials($system);
        $charge = $keys !== null ? $resolveCharge($system, (string) $tariff['currency'], $amount) : null;
        if ($keys === null || $charge === null) {
            $this->send($user, $this->ui($user, $failedKey), [
                [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")],
            ]);

            return;
        }
        if ($this->requestOrderEmail($user, $product['id'], $provider, $argument, "tariff:{$tariffId}{$suffix}", $skipEmail)) {
            return;
        }
        $reference = $refPrefix.bin2hex(random_bytes(8));
        $storeId = $this->database->storeId ?? 0;
        $check = \App\Services\Bot\Platform\RevenueLimitService::checkAndReserve(
            $storeId,
            $table,
            $reference,
            (int) $charge['amount'],
            (string) $charge['currency'],
        );
        if (! $check['allowed']) {
            $this->send($user, $this->ui($user, 'purchases_unavailable'), [
                [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")],
            ]);

            return;
        }
        $gateway = $createInvoice($keys, [
            'cents' => $charge['amount'],
            'currency' => $charge['currency'],
            'title' => mb_substr("{$product['title']} — {$tariff['title']}", 0, 128),
            'reference' => $reference,
        ]);
        $gatewayId = (string) ($gateway['id'] ?? '');
        $payUrl = (string) ($gateway['url'] ?? '');
        if ($gatewayId === '' || $payUrl === '') {
            \App\Services\Bot\Platform\RevenueLimitService::releaseReservation($storeId, $table, $reference);
            $this->send($user, $this->ui($user, $failedKey), [
                [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")],
            ]);

            return;
        }

        $orderId = $this->recordPendingProviderOrder(
            $table, $user, $product, $tariff, $system, $reference, $charge['currency'], $charge['amount'],
            $days, $promo, $gatewayId, $payUrl, (string) $tariff['currency'], $amount,
        );
        $payPriceText = $this->formatMoneyAmount($charge['currency'], $charge['amount']);
        $displayAmount = $this->formatConvertedChargeLabel($charge, (string) $tariff['currency'], $amount);
        $text = $this->ui($user, $invoiceKey, [
            'payment' => (string) $system['title'],
            'product' => (string) $product['title'],
            'tariff' => (string) $tariff['title'],
            'amount' => $displayAmount,
        ]);
        $this->send($user, $text, [
            [['text' => $this->ui($user, $payButtonKey, ['amount' => $payPriceText]), 'url' => $payUrl]],
            [$this->button($this->ui($user, $checkButtonKey), "{$checkPrefix}:{$orderId}")],
            [$this->button($this->ui($user, 'back'), "tariff:{$tariffId}{$suffix}")],
        ]);
    }

    /** Create a Stripe Checkout session for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginStripeTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $botUser = $this->botUsername();
        $returnUrl = $botUser !== '' ? "https://t.me/{$botUser}" : (BotConfig::webhookUrl() ?: (string) config('app.url', 'https://t.me'));

        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'stripe',
            'stripe_orders',
            'strp_',
            fn (array $system): ?array => $this->unsealStripeCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->stripeChargeForTariff($system, $currency, $amount),
            fn (array $keys, array $order): array => StripeGateway::create(
                'stripe',
                $keys,
                $order,
                $this->paymentHttpRequest(),
                ['status' => $returnUrl, 'cancel' => $returnUrl],
                [],
            ),
            'stripe_check',
            'stripe_buyer_invoice',
            'stripe_btn_pay',
            'stripe_btn_check',
            'stripe_invoice_failed',
            $skipEmail,
        );
    }

    /** Create a WayForPay invoice for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginWayForPayTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $botUser = $this->botUsername();
        $returnUrl = $botUser !== '' ? "https://t.me/{$botUser}" : '';
        $locale = $this->language($user);

        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'wayforpay',
            'wayforpay_orders',
            'wfp_',
            fn (array $system): ?array => $this->unsealWayForPayCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->wayforpayChargeForTariff($system, $currency, $amount),
            fn (array $keys, array $order): array => WayForPayGateway::createInvoice(
                $keys,
                $order,
                $this->paymentHttpRequest(),
                $this->wayforpayWebhookUrl(),
                $returnUrl,
                $locale,
            ),
            'wayforpay_check',
            'wayforpay_buyer_invoice',
            'wayforpay_btn_pay',
            'wayforpay_btn_check',
            'wayforpay_invoice_failed',
            $skipEmail,
        );
    }

    /** Create a PayPal checkout order for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginPayPalTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $botUser = $this->botUsername();
        $returnUrl = $botUser !== '' ? "https://t.me/{$botUser}" : (BotConfig::webhookUrl() ?: (string) config('app.url', 'https://t.me'));

        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'paypal',
            'paypal_orders',
            'ppl_',
            fn (array $system): ?array => $this->unsealPayPalCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->paypalChargeForTariff($system, $currency, $amount),
            fn (array $keys, array $order): array => PayPalGateway::createOrder(
                $keys,
                $order,
                $this->paymentHttpRequest(),
                $returnUrl,
                $returnUrl,
            ),
            'paypal_check',
            'paypal_buyer_invoice',
            'paypal_btn_pay',
            'paypal_btn_check',
            'paypal_invoice_failed',
            $skipEmail,
        );
    }

    /** Create a CoinPayments invoice for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginCoinPaymentsTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $botUser = $this->botUsername();
        $returnUrl = $botUser !== '' ? "https://t.me/{$botUser}" : (BotConfig::webhookUrl() ?: (string) config('app.url', 'https://t.me'));

        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'coinpayments',
            'coinpayments_orders',
            'cp_',
            fn (array $system): ?array => $this->unsealCoinPaymentsCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->coinpaymentsChargeForTariff($system, $currency, $amount),
            fn (array $keys, array $order): array => CoinPaymentsGateway::createInvoice(
                $keys,
                $order,
                $this->paymentHttpRequest(),
                $this->coinpaymentsWebhookUrl(),
                $returnUrl,
                $returnUrl,
            ),
            'coinpayments_check',
            'coinpayments_buyer_invoice',
            'coinpayments_btn_pay',
            'coinpayments_btn_check',
            'coinpayments_invoice_failed',
            $skipEmail,
        );
    }

    /** Create a Cryptomus payment for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginCryptomusTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $botUser = $this->botUsername();
        $returnUrl = $botUser !== '' ? "https://t.me/{$botUser}" : (BotConfig::webhookUrl() ?: (string) config('app.url', 'https://t.me'));

        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'cryptomus',
            'cryptomus_orders',
            'cm_',
            fn (array $system): ?array => $this->unsealCryptomusCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->cryptomusChargeForTariff($system, $currency, $amount),
            fn (array $keys, array $order): array => CryptomusGateway::createInvoice(
                $keys,
                $order,
                $this->paymentHttpRequest(),
                $this->cryptomusWebhookUrl(),
                $returnUrl,
                $returnUrl,
            ),
            'cryptomus_check',
            'cryptomus_buyer_invoice',
            'cryptomus_btn_pay',
            'cryptomus_btn_check',
            'cryptomus_invoice_failed',
            $skipEmail,
        );
    }

    /** Create a FreedomPay KZ payment for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginFreedomPayKzTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $botUser = $this->botUsername();
        $returnUrl = $botUser !== '' ? "https://t.me/{$botUser}" : (BotConfig::webhookUrl() ?: (string) config('app.url', 'https://t.me'));

        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'freedompay_kz',
            'freedompay_kz_orders',
            'fpkz_',
            fn (array $system): ?array => $this->unsealFreedomPayKzCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->freedompayKzChargeForTariff($system, $currency, $amount),
            fn (array $keys, array $order): array => FreedomPayGateway::createPayment(
                'freedompay_kz',
                $keys,
                $order,
                $this->paymentHttpRequest(),
                $this->freedompayKzWebhookUrl(),
                $returnUrl,
            ),
            'freedompay_kz_check',
            'freedompay_kz_buyer_invoice',
            'freedompay_kz_btn_pay',
            'freedompay_kz_btn_check',
            'freedompay_kz_invoice_failed',
            $skipEmail,
        );
    }

    /** Create a FreedomPay KG payment for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginFreedomPayKgTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $botUser = $this->botUsername();
        $returnUrl = $botUser !== '' ? "https://t.me/{$botUser}" : (BotConfig::webhookUrl() ?: (string) config('app.url', 'https://t.me'));

        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'freedompay_kg',
            'freedompay_kg_orders',
            'fpkg_',
            fn (array $system): ?array => $this->unsealFreedomPayKgCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->freedompayKgChargeForTariff($system, $currency, $amount),
            fn (array $keys, array $order): array => FreedomPayGateway::createPayment(
                'freedompay_kg',
                $keys,
                $order,
                $this->paymentHttpRequest(),
                $this->freedompayKgWebhookUrl(),
                $returnUrl,
            ),
            'freedompay_kg_check',
            'freedompay_kg_buyer_invoice',
            'freedompay_kg_btn_pay',
            'freedompay_kg_btn_check',
            'freedompay_kg_invoice_failed',
            $skipEmail,
        );
    }

    /** Create a FreedomPay UZ payment for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginFreedomPayUzTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $botUser = $this->botUsername();
        $returnUrl = $botUser !== '' ? "https://t.me/{$botUser}" : (BotConfig::webhookUrl() ?: (string) config('app.url', 'https://t.me'));

        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'freedompay_uz',
            'freedompay_uz_orders',
            'fpuz_',
            fn (array $system): ?array => $this->unsealFreedomPayUzCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->freedompayUzChargeForTariff($system, $currency, $amount),
            fn (array $keys, array $order): array => FreedomPayGateway::createPayment(
                'freedompay_uz',
                $keys,
                $order,
                $this->paymentHttpRequest(),
                $this->freedompayUzWebhookUrl(),
                $returnUrl,
            ),
            'freedompay_uz_check',
            'freedompay_uz_buyer_invoice',
            'freedompay_uz_btn_pay',
            'freedompay_uz_btn_check',
            'freedompay_uz_invoice_failed',
            $skipEmail,
        );
    }

    /** Create a YooMoney QuickPay link for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginYooMoneyTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $botUser = $this->botUsername();
        $returnUrl = $botUser !== '' ? "https://t.me/{$botUser}" : (BotConfig::webhookUrl() ?: (string) config('app.url', 'https://t.me'));

        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'yoomoney',
            'yoomoney_orders',
            'ym_',
            fn (array $system): ?array => $this->unsealYooMoneyCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->yoomoneyChargeForTariff($system, $currency, $amount),
            static fn (array $keys, array $order): array => YooMoneyGateway::createPaymentUrl($keys, $order, $returnUrl),
            'yoomoney_check',
            'yoomoney_buyer_invoice',
            'yoomoney_btn_pay',
            'yoomoney_btn_check',
            'yoomoney_invoice_failed',
            $skipEmail,
        );
    }

    /** Create a Robokassa KZ payment link for the selected tariff and show pay/verify buttons to the buyer. */
    private function beginRobokassaKzTariffCheckout(int $user, string $argument, bool $skipEmail = false): void
    {
        $this->beginHostedProviderCheckout(
            $user,
            $argument,
            'robokassa_kz',
            'robokassa_kz_orders',
            'rkkz_',
            fn (array $system): ?array => $this->unsealRobokassaKzCredentials($system),
            fn (array $system, string $currency, int $amount): ?array => $this->robokassaKzChargeForTariff($system, $currency, $amount),
            static fn (array $keys, array $order): array => RobokassaGateway::createPaymentUrl('robokassa_kz', $keys, $order),
            'robokassa_kz_check',
            'robokassa_kz_buyer_invoice',
            'robokassa_kz_btn_pay',
            'robokassa_kz_btn_check',
            'robokassa_kz_invoice_failed',
            $skipEmail,
        );
    }

    private function checkProviderOrder(
        int $user,
        int $orderId,
        string $table,
        callable $fetchSignal,
        callable $applySignal,
        string $pendingKey,
        string $expiredKey,
        ?string $refundedKey = null,
    ): void {
        $order = $this->row("SELECT * FROM {{read:{$table}}} WHERE id = ? AND user_id = ?", [$orderId, $user]);
        if (! $order) {
            return;
        }
        if ($order['state'] === 'paid') {
            $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), $this->afterProductAccessButtons($user));

            return;
        }
        if ($order['state'] === 'expired') {
            $this->answerCallbackAlert($this->ui($user, $expiredKey), true);

            return;
        }
        if ($refundedKey !== null && $order['state'] === 'refunded') {
            $this->answerCallbackAlert($this->ui($user, $refundedKey), true);

            return;
        }
        $system = ! empty($order['payment_system_id']) ? $this->paymentSystemById((int) $order['payment_system_id']) : null;
        if (! $system || ($order['gateway_id'] ?? '') === '') {
            $this->answerCallbackAlert($this->ui($user, $pendingKey), true);

            return;
        }
        $signal = $fetchSignal($system, (string) $order['gateway_id']);
        if (is_array($signal) && $signal !== []) {
            $result = $applySignal($signal);
            if ($result['status'] === 'paid') {
                $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), $this->afterProductAccessButtons($user));

                return;
            }
            if ($result['status'] === 'expired') {
                $this->answerCallbackAlert($this->ui($user, $expiredKey), true);

                return;
            }
            if ($refundedKey !== null && in_array($result['status'], ['refunded', 'already_refunded'], true)) {
                $this->answerCallbackAlert($this->ui($user, $refundedKey), true);

                return;
            }
        }

        $this->answerCallbackAlert($this->ui($user, $pendingKey), true);
    }

    private function checkCryptoOrder(int $user, int $orderId): void
    {
        $this->checkProviderOrder(
            $user,
            $orderId,
            'crypto_orders',
            function (array $system, string $gatewayId): ?array {
                $token = $this->unsealPaymentSystemToken($system);

                return $token !== null ? CryptoBotGateway::status($token, $gatewayId, $this->paymentHttpRequest()) : null;
            },
            fn (array $signal): array => $this->applyVerifiedCryptoSignal($signal),
            'crypto_payment_pending',
            'crypto_order_expired',
        );
    }

    private function checkCoinPaymentsOrder(int $user, int $orderId): void
    {
        $order = $this->row('SELECT * FROM {{read:coinpayments_orders}} WHERE id = ? AND user_id = ?', [$orderId, $user]);
        if (! $order) {
            return;
        }
        $this->checkProviderOrder(
            $user,
            $orderId,
            'coinpayments_orders',
            function (array $system) use ($order): ?array {
                $keys = $this->unsealCoinPaymentsCredentials($system);

                return $keys !== null ? CoinPaymentsGateway::invoiceStatus($keys, $order, $this->paymentHttpRequest()) : null;
            },
            fn (array $signal): array => $this->applyVerifiedCoinPaymentsSignal($signal),
            'coinpayments_payment_pending',
            'coinpayments_order_expired',
        );
    }

    private function checkCryptomusOrder(int $user, int $orderId): void
    {
        $order = $this->row('SELECT * FROM {{read:cryptomus_orders}} WHERE id = ? AND user_id = ?', [$orderId, $user]);
        if (! $order) {
            return;
        }
        $this->checkProviderOrder(
            $user,
            $orderId,
            'cryptomus_orders',
            function (array $system) use ($order): ?array {
                $keys = $this->unsealCryptomusCredentials($system);

                return $keys !== null ? CryptomusGateway::invoiceStatus($keys, $order, $this->paymentHttpRequest()) : null;
            },
            fn (array $signal): array => $this->applyVerifiedCryptomusSignal($signal),
            'cryptomus_payment_pending',
            'cryptomus_order_expired',
        );
    }

    private function checkStripeOrder(int $user, int $orderId): void
    {
        $this->checkProviderOrder(
            $user,
            $orderId,
            'stripe_orders',
            function (array $system, string $gatewayId): ?array {
                $keys = $this->unsealStripeCredentials($system);

                return $keys !== null ? StripeGateway::sessionStatus($keys['apiKey'], $gatewayId, $this->paymentHttpRequest()) : null;
            },
            fn (array $signal): array => $this->applyVerifiedStripeSignal($signal),
            'stripe_payment_pending',
            'stripe_order_expired',
            'stripe_order_refunded',
        );
    }

    private function checkWayForPayOrder(int $user, int $orderId): void
    {
        $this->checkProviderOrder(
            $user,
            $orderId,
            'wayforpay_orders',
            function (array $system, string $gatewayId): ?array {
                $keys = $this->unsealWayForPayCredentials($system);

                return $keys !== null ? WayForPayGateway::invoiceStatus($keys, $gatewayId, $this->paymentHttpRequest()) : null;
            },
            fn (array $signal): array => $this->applyVerifiedWayForPaySignal($signal),
            'wayforpay_payment_pending',
            'wayforpay_order_expired',
            'wayforpay_order_refunded',
        );
    }

    private function checkPayPalOrder(int $user, int $orderId): void
    {
        $order = $this->row('SELECT * FROM {{read:paypal_orders}} WHERE id = ? AND user_id = ?', [$orderId, $user]);
        if (! $order) {
            return;
        }
        $this->checkProviderOrder(
            $user,
            $orderId,
            'paypal_orders',
            function (array $system) use ($order): ?array {
                $keys = $this->unsealPayPalCredentials($system);

                return $keys !== null ? PayPalGateway::orderStatus($keys, $order, $this->paymentHttpRequest()) : null;
            },
            fn (array $signal): array => $this->applyVerifiedPayPalSignal($signal),
            'paypal_payment_pending',
            'paypal_order_expired',
            'paypal_order_refunded',
        );
    }

    private function checkFreedomPayKzOrder(int $user, int $orderId): void
    {
        $order = $this->row('SELECT * FROM {{read:freedompay_kz_orders}} WHERE id = ? AND user_id = ?', [$orderId, $user]);
        if (! $order) {
            return;
        }
        $this->checkProviderOrder(
            $user,
            $orderId,
            'freedompay_kz_orders',
            function (array $system) use ($order): ?array {
                $keys = $this->unsealFreedomPayKzCredentials($system);

                return $keys !== null ? FreedomPayGateway::paymentStatus('freedompay_kz', $keys, $order, $this->paymentHttpRequest()) : null;
            },
            fn (array $signal): array => $this->applyVerifiedFreedomPayKzSignal($signal),
            'freedompay_kz_payment_pending',
            'freedompay_kz_order_expired',
            'freedompay_kz_order_refunded',
        );
    }

    private function checkFreedomPayKgOrder(int $user, int $orderId): void
    {
        $order = $this->row('SELECT * FROM {{read:freedompay_kg_orders}} WHERE id = ? AND user_id = ?', [$orderId, $user]);
        if (! $order) {
            return;
        }
        $this->checkProviderOrder(
            $user,
            $orderId,
            'freedompay_kg_orders',
            function (array $system) use ($order): ?array {
                $keys = $this->unsealFreedomPayKgCredentials($system);

                return $keys !== null ? FreedomPayGateway::paymentStatus('freedompay_kg', $keys, $order, $this->paymentHttpRequest()) : null;
            },
            fn (array $signal): array => $this->applyVerifiedFreedomPayKgSignal($signal),
            'freedompay_kg_payment_pending',
            'freedompay_kg_order_expired',
            'freedompay_kg_order_refunded',
        );
    }

    private function checkFreedomPayUzOrder(int $user, int $orderId): void
    {
        $order = $this->row('SELECT * FROM {{read:freedompay_uz_orders}} WHERE id = ? AND user_id = ?', [$orderId, $user]);
        if (! $order) {
            return;
        }
        $this->checkProviderOrder(
            $user,
            $orderId,
            'freedompay_uz_orders',
            function (array $system) use ($order): ?array {
                $keys = $this->unsealFreedomPayUzCredentials($system);

                return $keys !== null ? FreedomPayGateway::paymentStatus('freedompay_uz', $keys, $order, $this->paymentHttpRequest()) : null;
            },
            fn (array $signal): array => $this->applyVerifiedFreedomPayUzSignal($signal),
            'freedompay_uz_payment_pending',
            'freedompay_uz_order_expired',
            'freedompay_uz_order_refunded',
        );
    }

    private function checkYooMoneyOrder(int $user, int $orderId): void
    {
        $this->checkProviderOrder(
            $user,
            $orderId,
            'yoomoney_orders',
            static fn (): ?array => null,
            fn (array $signal): array => $this->applyVerifiedYooMoneySignal($signal),
            'yoomoney_payment_pending',
            'yoomoney_order_expired',
            'yoomoney_order_refunded',
        );
    }

    private function checkRobokassaKzOrder(int $user, int $orderId): void
    {
        $this->checkProviderOrder(
            $user,
            $orderId,
            'robokassa_kz_orders',
            static fn (): ?array => null,
            fn (array $signal): array => $this->applyVerifiedRobokassaKzSignal($signal),
            'robokassa_kz_payment_pending',
            'robokassa_kz_order_expired',
            'robokassa_kz_order_refunded',
        );
    }

    private function applyVerifiedCryptoSignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('crypto_orders', 'crypto_order', 'crypto_purchase', 'crypto', 'crypto_bot', $signal);
    }

    private function applyVerifiedCoinPaymentsSignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('coinpayments_orders', 'coinpayments_order', 'coinpayments_purchase', 'coinpayments', 'coinpayments_bot', $signal);
    }

    private function applyVerifiedCryptomusSignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('cryptomus_orders', 'cryptomus_order', 'cryptomus_purchase', 'cryptomus', 'cryptomus_bot', $signal);
    }

    private function applyVerifiedStripeSignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('stripe_orders', 'stripe_order', 'stripe_purchase', 'stripe', 'stripe_bot', $signal);
    }

    private function applyVerifiedWayForPaySignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('wayforpay_orders', 'wayforpay_order', 'wayforpay_purchase', 'wayforpay', 'wayforpay_bot', $signal);
    }

    private function applyVerifiedPayPalSignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('paypal_orders', 'paypal_order', 'paypal_purchase', 'paypal', 'paypal_bot', $signal);
    }

    private function applyVerifiedFreedomPayKzSignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('freedompay_kz_orders', 'freedompay_kz_order', 'freedompay_kz_purchase', 'freedompay_kz', 'freedompay_kz_bot', $signal);
    }

    private function applyVerifiedFreedomPayKgSignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('freedompay_kg_orders', 'freedompay_kg_order', 'freedompay_kg_purchase', 'freedompay_kg', 'freedompay_kg_bot', $signal);
    }

    private function applyVerifiedFreedomPayUzSignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('freedompay_uz_orders', 'freedompay_uz_order', 'freedompay_uz_purchase', 'freedompay_uz', 'freedompay_uz_bot', $signal);
    }

    private function applyVerifiedYooMoneySignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('yoomoney_orders', 'yoomoney_order', 'yoomoney_purchase', 'yoomoney', 'yoomoney_bot', $signal);
    }

    private function applyVerifiedRobokassaKzSignal(array $signal): array
    {
        return $this->applyVerifiedProviderSignal('robokassa_kz_orders', 'robokassa_kz_order', 'robokassa_kz_purchase', 'robokassa_kz', 'robokassa_kz_bot', $signal);
    }

    /** Atomically settle a verified provider payment, expiration, or refund signal for an in-bot order. */
    private function applyVerifiedProviderSignal(
        string $table,
        string $sourcePrefix,
        string $eventPrefix,
        string $providerName,
        string $accountId,
        array $signal,
    ): array {
        $kind = (string) ($signal['kind'] ?? '');
        $ref = (string) ($signal['ref'] ?? '');
        $supportsFullLifecycle = in_array($table, ['coinpayments_orders', 'cryptomus_orders', 'stripe_orders', 'wayforpay_orders', 'paypal_orders', 'freedompay_kz_orders', 'freedompay_kg_orders', 'freedompay_uz_orders', 'yoomoney_orders', 'robokassa_kz_orders'], true);
        $allowedKinds = $supportsFullLifecycle ? ['paid', 'expired', 'refunded'] : ['paid', 'expired'];
        if ($ref === '' || ! in_array($kind, $allowedKinds, true)) {
            return ['status' => 'ignored'];
        }

        return $this->transaction(function () use ($table, $sourcePrefix, $eventPrefix, $providerName, $accountId, $signal, $kind, $ref, $supportsFullLifecycle): array {
            $order = $this->row("SELECT * FROM {{read:{$table}}} WHERE reference = ?", [$ref]);
            if (! $order) {
                return ['status' => 'missing'];
            }
            $orderId = (int) $order['id'];
            if ($kind === 'expired') {
                if ($order['state'] === 'paid') {
                    return ['status' => 'already_paid', 'order' => $order];
                }
                if ($order['state'] === 'pending') {
                    $this->query(
                        "UPDATE bot_{$table} SET state = 'expired' WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                        [$orderId],
                    );
                    \App\Services\Bot\Platform\RevenueLimitService::releaseReservation($this->database->storeId ?? 0, $table, $ref);
                }

                return ['status' => 'expired', 'order' => $order];
            }
            if ((int) ($signal['cents'] ?? -1) !== (int) $order['amount']) {
                return ['status' => 'mismatch', 'order' => $order];
            }
            if (($signal['currency'] ?? '') !== '' && strtoupper((string) $signal['currency']) !== strtoupper((string) $order['currency'])) {
                return ['status' => 'mismatch', 'order' => $order];
            }
            if ($kind === 'refunded') {
                if ($order['state'] === 'refunded') {
                    return ['status' => 'already_refunded', 'order' => $order];
                }
                if (! empty($order['gateway_payment']) && ! empty($signal['payment']) && $order['gateway_payment'] !== $signal['payment']) {
                    return ['status' => 'mismatch', 'order' => $order];
                }
                if ($order['state'] !== 'paid') {
                    return ['status' => 'ignored', 'order' => $order];
                }
                $now = time();
                $updated = $this->query(
                    "UPDATE bot_{$table} SET state = 'refunded', refunded_at = ? WHERE {{store}} = store_id AND id = ? AND state = 'paid'",
                    [$now, $orderId],
                );
                if ($updated->rowCount() === 0) {
                    return ['status' => 'already_refunded', 'order' => $order];
                }
                $order['state'] = 'refunded';
                $order['refunded_at'] = $now;
                $source = "{$sourcePrefix}:{$orderId}";
                $buyerId = (int) $order['user_id'];
                $this->query('DELETE FROM bot_access_grants WHERE {{store}} = store_id AND user_id = ? AND source = ?', [$buyerId, $source]);
                $this->query('UPDATE bot_product_subscriptions SET revoked = 1 WHERE {{store}} = store_id AND user_id = ? AND source = ?', [$buyerId, $source]);
                $courseIds = $this->tariffEffectiveCourseIds((int) $order['product_id'], (int) $order['tariff_id'])
                    ?: $this->productResourceCourseIds((int) $order['product_id']);
                foreach ($courseIds as $cId) {
                    $this->enqueue('refund', "{$providerName}_refund:{$orderId}:c{$cId}", $buyerId, $cId, $now);
                }
                \App\Services\Bot\Platform\RevenueLimitService::recordRefund($this->database->storeId ?? 0, $table, $ref, $now);

                return ['status' => 'refunded', 'order' => $order];
            }
            if ($order['state'] === 'paid') {
                return ['status' => 'already_paid', 'order' => $order];
            }
            if ($order['state'] !== 'pending') {
                return ['status' => 'ignored', 'order' => $order];
            }

            $now = time();
            if ($supportsFullLifecycle) {
                $updated = $this->query(
                    "UPDATE bot_{$table} SET state = 'paid', paid_at = ?, gateway_payment = COALESCE(?, gateway_payment)
                     WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                    [$now, ! empty($signal['payment']) ? (string) $signal['payment'] : null, $orderId],
                );
            } else {
                $updated = $this->query(
                    "UPDATE bot_{$table} SET state = 'paid', paid_at = ? WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                    [$now, $orderId],
                );
            }
            if ($updated->rowCount() === 0) {
                return ['status' => 'already_paid', 'order' => $order];
            }
            $order['state'] = 'paid';
            $order['paid_at'] = $now;
            if ($supportsFullLifecycle && ! empty($signal['payment'])) {
                $order['gateway_payment'] = (string) $signal['payment'];
            }
            \App\Services\Bot\Platform\RevenueLimitService::recordPaid(
                $this->database->storeId ?? 0,
                $table,
                $ref,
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
                    "{$sourcePrefix}:{$orderId}",
                    $now,
                    (int) $order['days'],
                    'purchase',
                    "{$eventPrefix}:{$orderId}",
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
                $providerName,
                $buyerRow['email'] ?? null,
                (int) $order['amount'],
                (string) $order['currency'],
                $accountId,
            );

            return ['status' => 'paid', 'order' => $order];
        });
    }

    private function notifyBuyerPaymentReceived(int $buyerId): void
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
            "SELECT id, title, chat_id, chat_type FROM {{read:courses}} WHERE id IN ({$placeholders}) ORDER BY id",
            array_values($courseIds),
        )->fetchAll();
        if ($courses === []) {
            return '';
        }
        $block = "\n\n".$this->ui($user, 'product_resources_header');
        foreach ($courses as $course) {
            $block .= "\n• ".$this->resourceButtonLabel($course, false, false);
        }

        return $block;
    }
}
