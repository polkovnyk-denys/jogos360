<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotLocale;
use App\Services\Bot\Telegram\TelegramError;
use DateTimeImmutable;

trait ProjectCustomers
{
    private function customerBlocked(int $user): bool
    {
        return $this->projectMeta !== null
            && $this->row('SELECT 1 FROM {{read:subscribers}} WHERE user_id = ? AND blocked = 1', [$user]) !== null;
    }

    private function projectCustomerAction(int $user, string $action, string $value): void
    {
        if ($action === 'users') {
            $this->administrationPrompt($user, 'users', 'users', $this->adminUi($user, 'pa_prompt_users'));

            return;
        }
        if (! preg_match('/^([1-9][0-9]{0,17})(?:\.([0-9]{1,18}))?(?:\.([0-9]{1,6}))?$/D', $value, $parts)) {
            return;
        }
        $target = (int) $parts[1];
        $id = (int) ($parts[2] ?? 0);
        $page = (int) ($parts[3] ?? 0);
        if (! $this->row('SELECT 1 FROM {{read:subscribers}} WHERE user_id = ?', [$target])) {
            $this->answerCallbackAlert($this->adminUi($user, 'pa_missing'), true);

            return;
        }
        $back = "pa:client.{$target}";
        $params = compact('target', 'id');
        if (in_array($action, ['block', 'unblock'], true)) {
            $this->administrationConfirm($user, 'users', $action, $this->adminUi($user, 'pa_'.$action)." · ID {$target}?", $params, $back);
        } elseif ($action === 'client') {
            $this->customerCard($user, $target, min($id, 100000));
        } elseif ($action === 'grant') {
            $this->customerOptions($user, $target, 0, min($id, 100000));
        } elseif ($action === 'plans' && $id && $this->getProduct($id)) {
            $this->customerOptions($user, $target, $id, $page);
        } elseif ($action === 'product' || $action === 'plan') {
            $tariff = $action === 'plan' ? $this->getTariff($id) : null;
            $product = $this->getProduct($action === 'plan' ? (int) ($tariff['product_id'] ?? 0) : $id);
            if (! $product || ($action === 'plan' && ! $tariff)) {
                return;
            }
            $name = $product['title'].($tariff ? ' — '.$tariff['title'] : '');
            $this->administrationPrompt($user, 'users', 'duration', "ID {$target}\n{$name}\n\n".$this->adminUi($user, 'pa_days'),
                ['target' => $target, 'product' => $product['id'], 'tariff' => $tariff['id'] ?? null], $back);
        } elseif (in_array($action, ['expiry', 'revoke', 'stop'], true)) {
            $sub = $this->customerSubscription($target, $id);
            if (! $sub) {
                return;
            }
            $label = "ID {$target}\n".$this->subscriptionLabel($user, $sub)."\n\n";
            if ($action === 'expiry') {
                $this->administrationPrompt($user, 'users', 'expiry', $label.$this->adminUi($user, 'pa_date', ['tz' => $this->storeTimezone()->getName()]), $params, $back);
            } else {
                $this->administrationConfirm($user, 'users', $action, $label.$this->adminUi($user, 'pa_'.$action).'?', $params, $back);
            }
        }
    }

    private function customerSubscription(int $target, int $id): ?array
    {
        return $this->row(
            'SELECT s.*, p.title FROM {{read:product_subscriptions:s}} JOIN {{read:products:p}} ON p.id = s.product_id
             WHERE s.user_id = ? AND s.id = ? AND s.revoked = 0', [$target, $id],
        );
    }

    private function subscriptionLabel(int $user, array $sub): string
    {
        $until = $sub['expires_at'] === null ? $this->adminUi($user, 'pa_forever')
            : (new DateTimeImmutable('@'.$sub['expires_at']))->setTimezone($this->storeTimezone())->format('d.m.Y H:i T');

        return "#{$sub['id']} ".mb_substr($sub['title'], 0, 100)." — {$until}";
    }

    private function renewablePayment(array $sub): ?array
    {
        if (! preg_match('/^payment:([0-9]+)$/D', $sub['source'], $match) || ($sub['expires_at'] !== null && $sub['expires_at'] <= time())) {
            return null;
        }

        return $this->row(
            'SELECT p.id, p.charge FROM {{read:payments:p}} JOIN {{read:orders:o}} ON o.payload = p.payload
             WHERE p.id = ? AND o.user_id = ? AND o.product_id = ? AND p.refunded_at IS NULL AND p.auto_renew = 1',
            [(int) $match[1], $sub['user_id'], $sub['product_id']],
        );
    }

    private function customerCard(int $user, int $target, int $page = 0): void
    {
        $this->saveSession($user, null);
        $profile = $this->row('SELECT username, blocked FROM {{read:subscribers}} WHERE user_id = ?', [$target]);
        $subs = $this->query(
            'SELECT s.*, p.title FROM {{read:product_subscriptions:s}} JOIN {{read:products:p}} ON p.id = s.product_id
             WHERE s.user_id = ? AND s.revoked = 0 ORDER BY s.id DESC LIMIT 9 OFFSET ?', [$target, $page * 8],
        )->fetchAll();
        $body = ($profile['username'] ? '@'.$profile['username']."\n" : '')."ID {$target}";
        $block = $profile['blocked'] ? 'unblock' : 'block';
        $rows = [
            [$this->button($this->adminUi($user, 'pa_grant'), "pa:grant.{$target}")],
            [$this->button($this->adminUi($user, 'pa_'.$block), "pa:{$block}.{$target}")],
        ];
        if (! $subs) {
            $body .= "\n\n".$this->adminUi($user, 'pa_empty');
        }
        foreach (array_slice($subs, 0, 8) as $sub) {
            $body .= "\n\n".$this->subscriptionLabel($user, $sub);
            $id = $sub['id'];
            $rows[] = [
                $this->button("#{$id} ".$this->adminUi($user, 'pa_expiry'), "pa:expiry.{$target}.{$id}"),
                $this->button("#{$id} ".$this->adminUi($user, 'pa_revoke'), "pa:revoke.{$target}.{$id}"),
            ];
            if ($this->renewablePayment($sub)) {
                $rows[] = [$this->button("#{$id} ".$this->adminUi($user, 'pa_stop'), "pa:stop.{$target}.{$id}")];
            }
        }
        $this->administrationPages($user, $rows, "client.{$target}", $page, count($subs));
        $this->administrationScreen($user, 'users', $body, $rows, 'pa:users');
    }

    private function customerOptions(int $user, int $target, int $product, int $page): void
    {
        $rows = [];
        if ($product) {
            $items = $this->query('SELECT id, title FROM {{read:tariffs}} WHERE product_id = ? ORDER BY id LIMIT 9 OFFSET ?', [$product, $page * 8])->fetchAll();
            $rows[] = [$this->button($this->adminUi($user, 'pa_all'), "pa:product.{$target}.{$product}")];
        } else {
            $items = $this->query('SELECT id, title FROM {{read:products}} ORDER BY id LIMIT 9 OFFSET ?', [$page * 8])->fetchAll();
        }
        foreach (array_slice($items, 0, 8) as $item) {
            $rows[] = [$this->button(mb_substr($item['title'], 0, 60), ($product ? 'pa:plan.' : 'pa:plans.')."{$target}.{$item['id']}")];
        }
        $this->administrationPages($user, $rows, $product ? "plans.{$target}.{$product}" : "grant.{$target}", $page, count($items));
        $this->administrationScreen($user, 'users', $this->adminUi($user, $product ? 'pa_choose_plan' : ($items ? 'pa_choose_product' : 'pa_no_products')),
            $rows, $product ? "pa:grant.{$target}" : "pa:client.{$target}");
    }

    private function customerDurationInput(int $user, array $session, string $text): void
    {
        $target = $session['target'];
        $op = $session['op'];
        $back = "pa:client.{$target}";
        if ($op === 'duration') {
            if (! preg_match('/^(0|[1-9][0-9]{0,3})$/D', $text)) {
                $this->administrationScreen($user, 'users', $this->adminUi($user, 'pa_days'), [], $back, true);

                return;
            }
            $product = $this->getProduct($session['product']);
            $tariff = $session['tariff'] ? $this->getTariff($session['tariff']) : null;
            $session['days'] = (int) $text;
            $body = $this->adminUi($user, 'pa_grant')." · ID {$target}\n".($product['title'] ?? '').($tariff ? ' — '.$tariff['title'] : '')
                ."\n".BotLocale::duration($this->adminLocale($user), (int) $text);
        } else {
            $tz = $this->storeTimezone();
            $date = DateTimeImmutable::createFromFormat('!d.m.Y H:i', $text, $tz);
            if ($text !== '0' && (! $date || $date->format('d.m.Y H:i') !== $text || $date->getTimestamp() <= time())) {
                $this->administrationScreen($user, 'users', $this->adminUi($user, 'pa_date', ['tz' => $tz->getName()]), [], $back, true);

                return;
            }
            $session['expires'] = $text === '0' ? null : $date->getTimestamp();
            $body = $this->adminUi($user, 'pa_expiry')." · ID {$target} · #{$session['id']}\n".($text === '0' ? $this->adminUi($user, 'pa_forever') : $text.' '.$tz->getName());
        }
        $this->administrationConfirm($user, 'users', $op, $body, $session, $back);
    }

    private function changeCustomerAccess(int $user, array $session): void
    {
        $target = $session['target'];
        $ok = $session['op'] === 'stop' ? $this->stopCustomerRenewal($target, $session['id']) : $this->transaction(function () use ($session, $target): bool {
            if (! $this->row('SELECT 1 FROM {{read:subscribers}} WHERE user_id = ?', [$target])) {
                return false;
            }
            $op = $session['op'];
            if (in_array($op, ['block', 'unblock'], true)) {
                $this->query('UPDATE bot_subscribers SET blocked = ? WHERE store_id = {{store}} AND user_id = ?', [(int) ($op === 'block'), $target]);

                return true;
            }
            if ($op === 'duration') {
                $product = $this->getProduct($session['product']);
                $tariff = $session['tariff'] ? $this->getTariff($session['tariff']) : null;
                if (! $product || ($session['tariff'] && ($tariff['product_id'] ?? null) !== $product['id'])) {
                    return false;
                }
                $this->grantProductAccess($target, $product, $tariff, 'admin:'.$session['nonce'], time(), $session['days']);

                return true;
            }
            $sub = $this->customerSubscription($target, $session['id']);
            if (! $sub) {
                return false;
            }
            $bindings = [$target, $sub['source']];
            if ($op === 'revoke') {
                $this->query('UPDATE bot_product_subscriptions SET revoked = 1 WHERE store_id = {{store}} AND id = ?', [$sub['id']]);
                $this->query('DELETE FROM bot_access_grants WHERE store_id = {{store}} AND user_id = ? AND source = ?', $bindings);

                return true;
            }
            if ($op === 'expiry' && ($session['expires'] === null || $session['expires'] > time())) {
                $this->query('UPDATE bot_product_subscriptions SET expires_at = ? WHERE store_id = {{store}} AND id = ?', [$session['expires'], $sub['id']]);
                $this->query('UPDATE bot_access_grants SET expires_at = ? WHERE store_id = {{store}} AND user_id = ? AND source = ?', [$session['expires'], ...$bindings]);

                return true;
            }

            return false;
        });
        if (! $ok) {
            $this->answerCallbackAlert($this->adminUi($user, 'pa_failed'), true);
        }
        $this->customerCard($user, $target);
    }

    private function stopCustomerRenewal(int $target, int $id): bool
    {
        $sub = $this->customerSubscription($target, $id);
        if (! $this->hasBot() || ! $sub || ! ($payment = $this->renewablePayment($sub))) {
            return false;
        }
        try {
            $stopped = ($this->api)('editUserStarSubscription', [
                'user_id' => $target, 'telegram_payment_charge_id' => $payment['charge'], 'is_canceled' => true,
            ]);
        } catch (TelegramError) {
            return false;
        }
        if ($stopped !== true) {
            return false;
        }
        $this->query('UPDATE bot_payments SET auto_renew = 0 WHERE store_id = {{store}} AND id = ?', [$payment['id']]);

        return true;
    }
}
