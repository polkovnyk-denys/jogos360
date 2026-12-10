<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Payments\PaymentGateways;
use App\Services\Bot\Telegram\TelegramError;
use PDO;

trait CheckoutAdministration
{
    private function isTestPaymentEnabled(): bool
    {
        if ($this->checkout !== null) {
            return (bool) ($this->checkout->providers()['test'] ?? false);
        }

        return $this->setting('test_payment_enabled', '0') === '1';
    }

    private function paymentServiceProviders(): array
    {
        return array_values(array_diff(
            array_keys(CheckoutService::PROVIDERS),
            ['manual', 'test', ...PaymentGateways::CRYPTO],
        ));
    }

    private function checkoutSettings(int $user): void
    {
        $this->saveSession($user, null);
        $providers = $this->checkout?->providers() ?? [];

        $cryptoActive = count(array_filter(
            PaymentGateways::CRYPTO,
            static fn (string $name): bool => (bool) ($providers[$name] ?? false),
        ));
        $cryptoLabel = $this->adminUi($user, 'pay_cat_crypto').($cryptoActive ? ' · '.$this->adminUi($user, 'pay_connected_n', ['count' => $cryptoActive]) : '');

        $manualState = ! isset($providers['manual']) ? '' : ' · '.$this->adminUi($user, $providers['manual'] ? 'pay_connected' : 'pay_disabled');

        $starsState = ! $this->starsEnabledSetting()
            ? ' · '.$this->adminUi($user, 'pay_disabled')
            : ' · '.$this->adminUi($user, $this->starsConfigured() ? 'pay_connected' : 'pay_not_configured');

        $servicesActive = count(array_filter(
            $this->paymentServiceProviders(),
            static fn (string $name): bool => (bool) ($providers[$name] ?? false),
        ));
        $servicesLabel = $this->adminUi($user, 'pay_cat_services').($servicesActive ? ' · '.$this->adminUi($user, 'pay_connected_n', ['count' => $servicesActive]) : '');

        $testState = $this->isTestPaymentEnabled()
            ? ' · '.$this->adminUi($user, 'pay_enabled')
            : ($this->setting('test_payment_enabled', '') !== '' || isset($providers['test']) ? ' · '.$this->adminUi($user, 'pay_disabled') : '');

        $text = $this->adminUi($user, 'pay_intro');
        if (! $this->checkout) {
            $text .= $this->adminUi($user, 'pay_need_checkout');
        }

        $this->send($user, $text, [
            [$this->button($cryptoLabel, 'ext_cat:crypto')],
            [$this->button($this->adminUi($user, 'pay_cat_manual').$manualState, 'ext_detail:manual')],
            [$this->button('Telegram Stars ⭐'.$starsState, 'ext_stars')],
            [$this->button($servicesLabel, 'ext_cat:services')],
            [$this->button($this->adminUi($user, 'pay_cat_test').$testState, 'ext_detail:test')],
            [$this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')],
        ]);
    }

    private function checkoutCategory(int $user, string $category): void
    {
        if (! in_array($category, ['crypto', 'services'], true)) {
            return;
        }
        $this->saveSession($user, null);
        $back = [$this->button($this->adminUi($user, 'btn_to_payment_systems'), 'ext_cfg')];
        if (! $this->checkout) {
            $this->send($user, $this->adminUi($user, 'pay_need_checkout_short'), [$back]);

            return;
        }

        $providers = $this->checkout->providers();
        $names = $category === 'crypto' ? PaymentGateways::CRYPTO : $this->paymentServiceProviders();
        $buttons = [];
        foreach ($names as $name) {
            $label = CheckoutService::PROVIDERS[$name];
            $state = ! isset($providers[$name]) ? '' : ' · '.$this->adminUi($user, $providers[$name] ? 'pay_connected' : 'pay_disabled');
            $buttons[] = [$this->button($label.$state, "ext_detail:{$name}")];
        }
        $title = $this->adminUi($user, $category === 'crypto' ? 'pay_crypto_title' : 'pay_services_title');
        $this->send($user, $title, [...$buttons, $back]);
    }

    private function checkoutStars(int $user): void
    {
        $this->saveSession($user, null);
        $enabled = $this->starsEnabledSetting();
        $configured = $this->starsConfigured();
        $status = ! $enabled
            ? $this->adminUi($user, 'pay_disabled')
            : $this->adminUi($user, $configured ? 'pay_connected' : 'pay_not_configured');
        $text = $this->adminUi($user, 'pay_stars_text', ['status' => $status]);
        if (! $configured) {
            $text .= $this->adminUi($user, 'pay_stars_need_terms');
        }
        $toggle = $enabled ? 'off' : 'on';
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, $enabled ? 'btn_disable' : 'btn_enable'), "ext_stars_toggle:{$toggle}")],
            [$this->button($this->adminUi($user, 'cb_msgs'), 'cb_msgs:menu'), $this->button($this->adminUi($user, 'btn_support_team'), 'support_team:0')],
            [$this->button($this->adminUi($user, 'btn_to_payment_systems'), 'ext_cfg')],
        ]);
    }

    private function toggleStars(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('stars_enabled', $argument === 'on' ? '1' : '0');
        $this->checkoutStars($user);
    }

    private function testPaymentSettings(int $user, ?string $notice = null): void
    {
        $this->saveSession($user, null);
        $enabled = $this->isTestPaymentEnabled();
        $text = $this->adminUi($user, 'pay_test_text')
            .$this->adminUi($user, $this->checkout !== null ? 'pay_test_with_web' : 'pay_test_bot_only')
            .$this->adminUi($user, $enabled ? 'pay_test_on_warn' : 'pay_test_off_note');
        if ($notice !== null) {
            $text .= "\n\n".$notice;
        }
        $toggle = $enabled ? 'off' : 'on';
        $buttons = [[$this->button($this->adminUi($user, $enabled ? 'btn_disable' : 'btn_enable'), "ext_toggle:test.{$toggle}")]];
        if ($this->hasTestAccess($user)) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_reset_test_access'), 'ext_test_reset')];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_to_payment_systems'), 'ext_cfg')];
        $this->send($user, $text, $buttons);
    }

    private function checkoutProvider(int $user, string $provider): void
    {
        if ($provider === 'test') {
            $this->testPaymentSettings($user);

            return;
        }
        if (! $this->checkout || ! isset(CheckoutService::PROVIDERS[$provider])) {
            return;
        }
        $this->saveSession($user, null);
        $providers = $this->checkout->providers();
        $name = $provider === 'manual'
            ? (string) preg_replace('/^\S+\s+/u', '', $this->adminUi($user, 'pay_cat_manual'))
            : CheckoutService::PROVIDERS[$provider];
        $currency = CheckoutService::currency($provider);
        $text = "{$name} · {$currency}";
        if ($provider !== 'manual') {
            $text .= $provider === 'tochka'
                ? "\n\nRedirect URI: ".$this->checkout->tochkaRedirect()
                : "\n\n".$this->adminUi($user, 'pay_webhook_line', ['url' => $this->checkout->link('webhook', ['provider' => $provider])]);
        }
        $guideKey = match ($provider) {
            'robokassa_ru', 'robokassa_kz' => 'pay_guide_robokassa',
            'stripe', 'crypto', 'yoomoney', 'yookassa', 'paypal', 'wayforpay', 'lemon', 'polar',
            'dodo', 'paddle', 'revenuecat', 'superwall', 'cloudpayments', 'paykeeper',
            'prodamus', 'tochka', 'cryptocom', 'manual' => 'pay_guide_'.$provider,
            default => 'pay_guide_default',
        };
        $details = $this->adminUi($user, $guideKey);
        $buttons = [[$this->button($this->adminUi($user, $provider === 'manual' ? 'btn_manual_details' : 'btn_provider_keys'), "ext_connect:{$provider}")]];
        if (isset($providers[$provider])) {
            $toggle = $providers[$provider] ? 'off' : 'on';
            $buttons[] = [$this->button($this->adminUi($user, $providers[$provider] ? 'btn_disable' : 'btn_enable'), "ext_toggle:{$provider}.{$toggle}")];
        }
        $backAction = match (true) {
            $provider === 'manual' => 'ext_cfg',
            in_array($provider, PaymentGateways::CRYPTO, true) => 'ext_cat:crypto',
            default => 'ext_cat:services',
        };
        $backLabel = $this->adminUi($user, $backAction === 'ext_cfg' ? 'btn_to_payment_systems' : 'btn_back_list');
        $buttons[] = [$this->button($backLabel, $backAction)];
        $this->send($user, $text."\n\n".$details, $buttons);
    }

    private function beginCheckoutCredentials(int $user, string $provider): void
    {
        if (! $this->checkout || $provider === 'test' || ! isset(CheckoutService::PROVIDERS[$provider])) {
            return;
        }
        $this->saveSession($user, ['type' => 'checkout_credentials', 'provider' => $provider]);
        $prompt = match ($provider) {
            'stripe' => $this->adminUi($user, 'pay_cred_stripe'),
            'crypto' => $this->adminUi($user, 'pay_cred_crypto'),
            default => $this->adminUi($user, 'pay_cred_default', ['fields' => implode("\n", PaymentGateways::CREDENTIALS[$provider])]),
        };
        if ($provider !== 'manual' && $provider !== 'tochka') {
            $prompt .= $this->adminUi($user, 'pay_cred_autodelete');
        }
        $this->send($user, $prompt, [[$this->button($this->adminUi($user, 'btn_cancel'), "ext_detail:{$provider}")]]);
    }

    private function saveCheckoutCredentials(int $user, array $session, string $text, ?int $messageId): void
    {
        if (! $this->checkout || $session['provider'] === 'test') {
            return;
        }
        $provider = $session['provider'];
        $parts = array_map('trim', preg_split('/\R/u', $text));
        [$key, $secret, $extra, $extra2] = array_pad($parts, 4, '');
        $valid = match ($provider) {
            'stripe' => count($parts) === 2 && preg_match('/^(?:sk|rk)_live_[A-Za-z0-9]{12,}$/D', $key)
                && preg_match('/^whsec_[A-Za-z0-9]{12,}$/D', $secret),
            'crypto' => count($parts) === 1 && preg_match('/^[0-9]+:[A-Za-z0-9_-]{20,}$/D', $key),
            default => (count($parts) === count(PaymentGateways::CREDENTIALS[$provider]) || ($provider === 'p24' && count($parts) === 3))
                && ! in_array('', $parts, true) && ! preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)
                && match ($provider) {
                    'paykeeper' => preg_match('~^https://[a-z0-9.-]+\.server\.paykeeper\.ru/create/?$~iD', $key) === 1,
                    'prodamus' => preg_match('~^https://[a-z0-9-]+\.payform\.ru/?$~iD', $key) === 1,
                    'yoomoney' => ctype_digit($key),
                    'cryptocom' => str_starts_with($key, 'sk_live_'),
                    'tochka' => preg_match('/^[0-9]{9}$/D', $key) && preg_match('/^[0-9]{15}$/D', $secret),
                    'p24' => preg_match('/^[0-9]{1,10}$/D', $key) && ($extra2 === '' || preg_match('/^[0-9]{1,10}$/D', $extra2)),
                    'lemon' => preg_match('/^[1-9][0-9]{0,14}$/D', $extra),
                    'paddle' => str_starts_with($key, 'pdl_live_'),
                    'revenuecat' => str_starts_with($key, 'sk_') && preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret)
                        && preg_match('/^proj[A-Za-z0-9_]{4,64}$/D', $extra),
                    'superwall' => preg_match('/^(?:sk|rk)_live_[A-Za-z0-9]{12,}$/D', $key) && str_starts_with($secret, 'whsec_'),
                    default => true,
                },
        };
        if ($messageId !== null && ! in_array($provider, ['manual', 'tochka'], true) && $text !== '') {
            try {
                ($this->control ?? $this->api)('deleteMessage', ['chat_id' => $user, 'message_id' => $messageId]);
            } catch (TelegramError $exception) {
                $this->send($user, $this->adminUi($user, 'pay_cred_delete_failed'));

                return;
            }
        }
        if (! $valid) {
            $this->send($user, $this->adminUi($user, 'pay_cred_invalid'));

            return;
        }
        if ($provider === 'tochka') {
            try {
                $url = $this->checkout->tochkaAuthorization($key, $secret);
            } catch (CheckoutError $exception) {
                $this->send($user, $exception->getMessage());

                return;
            }
            $this->saveSession($user, null);
            $this->send($user, $this->adminUi($user, 'pay_tochka_auth'), [
                [['text' => $this->adminUi($user, 'btn_tochka_login'), 'url' => $url]],
                [$this->button($this->adminUi($user, 'btn_tochka_settings'), 'ext_detail:tochka')],
            ]);

            return;
        }
        $this->checkout->saveProvider($provider, $key, $secret, ['extra1' => $extra, 'extra2' => $extra2]);
        $this->checkoutProvider($user, $provider);
    }

    private function toggleCheckoutProvider(int $user, string $argument): void
    {
        if (! preg_match('/^([a-z_0-9]+)\.(on|off)$/D', $argument, $matches)
            || ! isset(CheckoutService::PROVIDERS[$matches[1]])) {
            return;
        }
        $provider = $matches[1];
        $enabled = $matches[2] === 'on';
        if ($provider === 'test') {
            $this->setSetting('test_payment_enabled', $enabled ? '1' : '0');
            if ($this->checkout !== null) {
                if ($enabled) {
                    $this->checkout->saveProvider('test', 'test', '');
                } else {
                    $this->checkout->setProviderEnabled('test', false);
                }
            }
            $this->testPaymentSettings($user);

            return;
        }
        if (! $this->checkout) {
            return;
        }
        $this->checkout->setProviderEnabled($provider, $enabled);
        $this->checkoutProvider($user, $provider);
    }

    private function testExternalOrderIds(int $user): array
    {
        return array_map('intval', $this->query(
            "SELECT id FROM {{read:external_orders}} WHERE provider = 'test' AND claimed_by = ?",
            [$user],
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    private function hasTestAccess(int $user): bool
    {
        if ($this->row("SELECT 1 FROM {{read:access_grants}} WHERE user_id = ? AND source LIKE 'test:%' LIMIT 1", [$user])) {
            return true;
        }
        if ($this->row("SELECT 1 FROM {{read:product_subscriptions}} WHERE user_id = ? AND revoked = 0 AND source LIKE 'test:%' LIMIT 1", [$user])) {
            return true;
        }
        foreach ($this->testExternalOrderIds($user) as $orderId) {
            if ($this->row('SELECT 1 FROM {{read:access_grants}} WHERE user_id = ? AND source = ? LIMIT 1', [$user, "external:{$orderId}"])
                || $this->row('SELECT 1 FROM {{read:product_subscriptions}} WHERE user_id = ? AND revoked = 0 AND source = ? LIMIT 1', [$user, "external:{$orderId}"])) {
                return true;
            }
        }

        return false;
    }

    private function resetTestAccess(int $user): void
    {
        $this->transaction(function () use ($user): void {
            $orderIds = $this->testExternalOrderIds($user);
            $affectedCourses = $this->query(
                "SELECT DISTINCT course_id FROM {{read:access_grants}} WHERE user_id = ? AND source LIKE 'test:%'",
                [$user],
            )->fetchAll(PDO::FETCH_COLUMN);

            $this->query("DELETE FROM bot_access_grants WHERE {{store}} = store_id AND user_id = ? AND source LIKE 'test:%'", [$user]);
            $this->query("UPDATE bot_product_subscriptions SET revoked = 1 WHERE {{store}} = store_id AND user_id = ? AND source LIKE 'test:%'", [$user]);
            foreach ($orderIds as $orderId) {
                $source = "external:{$orderId}";
                foreach ($this->query('SELECT DISTINCT course_id FROM {{read:access_grants}} WHERE user_id = ? AND source = ?', [$user, $source])->fetchAll(PDO::FETCH_COLUMN) as $courseId) {
                    $affectedCourses[] = $courseId;
                }
                $this->query('DELETE FROM bot_access_grants WHERE {{store}} = store_id AND user_id = ? AND source = ?', [$user, $source]);
                $this->query('UPDATE bot_product_subscriptions SET revoked = 1 WHERE {{store}} = store_id AND user_id = ? AND source = ?', [$user, $source]);
                $this->query("UPDATE bot_external_orders SET state = 'revoked' WHERE {{store}} = store_id AND id = ? AND provider = 'test' AND state = 'paid'", [$orderId]);
            }
            $this->query(
                "UPDATE bot_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND user_id = ? AND state = 'pending' AND event_key LIKE ?",
                [$user, "test_purchase:{$user}:%"],
            );

            foreach (array_unique(array_map('intval', $affectedCourses)) as $courseId) {
                if ($this->row('SELECT 1 FROM {{read:access_grants}} WHERE user_id = ? AND course_id = ? LIMIT 1', [$user, $courseId])) {
                    continue;
                }
                $this->query(
                    'DELETE FROM bot_progress WHERE {{store}} = store_id AND user_id = ? AND lesson_id IN (SELECT id FROM {{read:lessons}} WHERE course_id = ?)',
                    [$user, $courseId],
                );
                $this->query(
                    'DELETE FROM bot_notifications WHERE {{store}} = store_id AND user_id = ? AND lesson_id IN (SELECT id FROM {{read:lessons}} WHERE course_id = ?)',
                    [$user, $courseId],
                );
                $this->query('DELETE FROM bot_managed_access WHERE {{store}} = store_id AND user_id = ? AND course_id = ?', [$user, $courseId]);
                $this->query('DELETE FROM bot_enrollments WHERE {{store}} = store_id AND user_id = ? AND course_id = ?', [$user, $courseId]);
            }
        });

        $this->testPaymentSettings($user, $this->adminUi($user, 'pay_test_reset_done'));
    }

    private function externalCourse(int $user, int $id): void
    {
        $course = $this->getCourse($id);
        if (! $course || ! $this->checkout) {
            return;
        }
        $this->saveSession($user, null);
        $prices = [];
        $buttons = [];
        foreach (array_unique(['USD', ...array_values(PaymentGateways::CURRENCIES)]) as $currency) {
            $cents = $this->checkout->price($id, $currency);
            if ($cents !== null) {
                $prices[] = CheckoutService::textAmount($cents).' '.$currency;
            }
            $buttons[] = [$this->button($this->adminUi($user, 'btn_price_cur', ['currency' => $currency]), "ext_currency:{$id}.{$currency}")];
        }
        foreach (PaymentGateways::CATALOG as $provider => $field) {
            $configured = $this->checkout->courseProduct($id, $provider) !== null;
            $label = CheckoutService::PROVIDERS[$provider].' · '.$this->adminUi($user, $configured ? 'prod_linked' : 'prod_link');
            $buttons[] = [$this->button($label, "ext_product:{$id}.{$provider}")];
        }
        $text = $this->adminUi($user, 'ext_course_title', [
            'title' => $course['title'],
            'prices' => $prices ? implode(', ', $prices) : $this->adminUi($user, 'ext_prices_unset'),
        ]);
        $available = $this->checkout->available($id);
        if ($course['published'] && $available) {
            if (isset($available['test'])) {
                $text .= $this->adminUi($user, 'ext_test_enabled');
            }
            $text .= $this->adminUi($user, 'ext_sales_url', ['url' => $this->checkout->link('course', ['course' => $id])]);
        } else {
            $text .= $this->adminUi($user, 'ext_sales_need');
        }
        $this->send($user, $text, [
            ...$buttons,
            [$this->button($this->adminUi($user, 'btn_payment_systems'), 'ext_cfg'), $this->button($this->adminUi($user, 'btn_web_orders'), "ext_orders:{$id}.0")],
            [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")],
        ]);
    }

    private function beginExternalProduct(int $user, string $argument): void
    {
        if (! $this->checkout || ! preg_match('/^([1-9][0-9]{0,17})\.([a-z]+)$/D', $argument, $match)
            || ! isset(PaymentGateways::CATALOG[$match[2]]) || ! $this->getCourse((int) $match[1])) {
            return;
        }
        $course = (int) $match[1];
        $provider = $match[2];
        $field = PaymentGateways::CATALOG[$provider];
        $saved = $this->checkout->courseProduct($course, $provider);
        $current = $saved === null ? '' : $this->adminUi($user, 'ext_prod_current', ['saved' => $saved]);
        $this->saveSession($user, ['type' => 'checkout_product', 'course' => $course, 'provider' => $provider]);
        $this->send($user, $this->adminUi($user, 'ext_prod_prompt', ['field' => $field]).$current, [
            [$this->button($this->adminUi($user, 'btn_cancel'), "ext_course:{$course}")],
        ]);
    }

    private function saveExternalProduct(int $user, array $session, string $value): void
    {
        $course = $session['course'];
        $provider = $session['provider'];
        if (! $this->checkout || ! $this->getCourse($course)) {
            return;
        }
        if ($value !== '0' && ! PaymentGateways::validProduct($provider, $value)) {
            $this->send($user, $this->adminUi($user, 'ext_prod_invalid'));

            return;
        }
        $this->checkout->setCourseProduct($course, $provider, $value === '0' ? null : $value);
        $this->externalCourse($user, $course);
    }

    private function chooseExternalCurrency(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([A-Z]{3})$/D', $argument, $match)
            && in_array($match[2], ['USD', ...array_values(PaymentGateways::CURRENCIES)], true)) {
            $this->beginExternalPrice($user, (int) $match[1], $match[2]);
        }
    }

    private function beginExternalPrice(int $user, int $course, string $currency = 'USD'): void
    {
        if (! $this->checkout || ! $this->getCourse($course)) {
            return;
        }
        $this->saveSession($user, ['type' => 'checkout_price', 'course' => $course, 'currency' => $currency]);
        $this->send($user, $this->adminUi($user, 'ext_price_prompt', ['currency' => $currency]), [
            [$this->button($this->adminUi($user, 'btn_cancel'), "ext_course:{$course}")],
        ]);
    }

    private function saveExternalPrice(int $user, int $course, string $amount, string $currency): void
    {
        if (! $this->checkout || ! $this->getCourse($course)) {
            return;
        }
        $cents = CheckoutService::cents($amount);
        if ($cents === null || ($currency === 'USD' && $cents > 0 && $cents < 50)) {
            $this->send($user, $currency === 'USD'
                ? $this->adminUi($user, 'ext_price_usd_invalid')
                : $this->adminUi($user, 'ext_price_invalid', ['currency' => $currency]));

            return;
        }
        $this->checkout->setPrice($course, $cents, $currency);
        $this->externalCourse($user, $course);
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
            $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), [
                [$this->button($this->ui($user, 'my_courses'), 'mine:0')],
                [$this->button($this->ui($user, 'home'), 'menu')],
            ]);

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
