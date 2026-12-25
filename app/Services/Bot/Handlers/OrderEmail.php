<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotLocale;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Payments\OrderEmailMode;

trait OrderEmail
{
    private function savedOrderEmail(int $user): ?string
    {
        return ServiceNotifications::email($this->row('SELECT email FROM {{read:subscribers}} WHERE user_id = ?', [$user])['email'] ?? null);
    }

    private function orderEmailMode(?int $productId): OrderEmailMode
    {
        // Legacy standalone courses keep their service notification setting.
        if ($productId === null && ! ServiceNotifications::enabled()) {
            return OrderEmailMode::Disabled;
        }

        return OrderEmailMode::resolve($this->database, $productId);
    }

    private function requestOrderEmail(
        int $user,
        ?int $productId,
        string $action,
        string $argument,
        string $back,
        bool $skipEmail,
    ): bool {
        $mode = $this->orderEmailMode($productId);
        $email = $mode === OrderEmailMode::Disabled ? null : $this->savedOrderEmail($user);
        $waiting = $email === null && ($mode === OrderEmailMode::Required || ($mode === OrderEmailMode::Optional && ! $skipEmail));
        if ($action === 'invoice') {
            $this->query('UPDATE bot_orders SET buyer_email = ?, email_requested_at = ?
                WHERE store_id = {{store}} AND payload = ? AND user_id = ?',
                [$email, $waiting ? time() : null, $argument, $user]);
        }
        if (! $waiting) {
            return false;
        }

        $state = [
            'type' => 'order_email',
            'product_id' => $productId,
            'action' => $action,
            'argument' => $argument,
            'back' => $back,
            'token' => $action === 'invoice' ? $argument : bin2hex(random_bytes(12)),
            'expires_at' => time() + 1800,
        ];
        $this->saveSubscriberState($user, $state);
        $this->showOrderEmailPrompt($user, $state, $mode);

        return true;
    }

    private function showOrderEmailPrompt(int $user, array $state, OrderEmailMode $mode, bool $invalid = false): void
    {
        $buttons = [];
        if ($mode === OrderEmailMode::Optional) {
            $skip = $state['action'] === 'invoice' ? 'invoice_skip' : 'email_skip';
            $buttons[] = [$this->button($this->ui($user, 'skip_email'), "{$skip}:{$state['token']}")];
        }
        $buttons[] = [$this->button($this->ui($user, 'back'), $state['back'])];
        if ($invalid) {
            $this->send($user, $this->ui($user, 'email_required'), $buttons);

            return;
        }
        $key = $mode === OrderEmailMode::Required ? 'order_email_required' : 'order_email';
        $this->sendSlot($user, 'order_email', BotLocale::text($this->language($user), $key), $buttons);
    }

    private function submitOrderEmail(int $user, string $text, ?string $skipToken = null): bool
    {
        $state = $this->subscriberState($user);
        if (($state['type'] ?? '') !== 'order_email' || ($skipToken !== null && $state['token'] !== $skipToken)) {
            return false;
        }
        if ($state['expires_at'] < time()) {
            $this->clearSubscriberState($user);
            $this->send($user, $this->ui($user, 'expired_offer'), [[$this->button($this->ui($user, 'back'), $state['back'])]]);

            return true;
        }

        $mode = $this->orderEmailMode($state['product_id']);
        $email = $mode === OrderEmailMode::Disabled ? null : ServiceNotifications::email($text);
        if ($mode !== OrderEmailMode::Disabled && $email === null && ($skipToken === null || $mode === OrderEmailMode::Required)) {
            $this->showOrderEmailPrompt($user, $state, $mode, invalid: true);

            return true;
        }

        // Consume only this prompt. Concurrent replies and old buttons must not repeat a purchase.
        $consumed = $this->transaction(function () use ($user, $state, $email): bool {
            if ($this->subscriberState($user) !== $state) {
                return false;
            }
            $this->clearSubscriberState($user);
            if ($email !== null) {
                $this->ensureLearnerSubscriber($user);
                $this->query('UPDATE bot_subscribers SET email = ? WHERE store_id = {{store}} AND user_id = ?', [$email, $user]);
            }

            return true;
        });
        if (! $consumed) {
            return true;
        }

        $argument = $state['argument'];
        $skip = $email === null;
        match ($state['action']) {
            'invoice' => $this->invoice($user, $argument, $skip),
            'free' => $this->tariffPurchaseTerms($user, $argument, skipEmail: $skip),
            'test' => $this->testTariffPurchase($user, (int) $argument, $skip),
            'gift_test' => $this->buyTariffTestGift($user, (int) $argument, $skip),
            'web', 'gift_web' => $this->beginWebTariffCheckout($user, $argument, $state['action'] === 'gift_web', $skip),
            'manual' => $this->beginManualTariffCheckout($user, $argument, $skip),
            'crypto' => $this->beginCryptoTariffCheckout($user, $argument, $skip),
            'coinpayments' => $this->beginCoinPaymentsTariffCheckout($user, $argument, $skip),
            'cryptomus' => $this->beginCryptomusTariffCheckout($user, $argument, $skip),
            'stripe' => $this->beginStripeTariffCheckout($user, $argument, $skip),
            'wayforpay' => $this->beginWayForPayTariffCheckout($user, $argument, $skip),
            'paypal' => $this->beginPayPalTariffCheckout($user, $argument, $skip),
            'freedompay_kz' => $this->beginFreedomPayKzTariffCheckout($user, $argument, $skip),
            'freedompay_kg' => $this->beginFreedomPayKgTariffCheckout($user, $argument, $skip),
            'freedompay_uz' => $this->beginFreedomPayUzTariffCheckout($user, $argument, $skip),
            'yoomoney' => $this->beginYooMoneyTariffCheckout($user, $argument, $skip),
            'robokassa_kz' => $this->beginRobokassaKzTariffCheckout($user, $argument, $skip),
        };

        return true;
    }
}
