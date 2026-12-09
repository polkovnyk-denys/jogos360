<?php

declare(strict_types=1);

namespace App\Services\Goodman\Payments;

use App\Services\Goodman\GoodmanConfig;
use Illuminate\Support\Facades\Cache;

trait TochkaConnection
{
    private const TOCHKA_SCOPE = 'customers acquiring';

    public function tochkaRedirect(): string
    {
        return $this->baseUrl.'?checkout=tochka_oauth';
    }

    private function tochkaToken(array $parameters): array
    {
        $clientId = GoodmanConfig::value('TOCHKA_CLIENT_ID');
        $clientSecret = GoodmanConfig::value('TOCHKA_CLIENT_SECRET');
        if ($clientId === '' || $clientSecret === '') {
            throw new CheckoutError('Администратору Jogos нужно зарегистрировать OAuth-приложение Точки.', 503);
        }
        $token = $this->request('https://enter.tochka.com/connect/token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query($parameters + ['client_id' => $clientId, 'client_secret' => $clientSecret], '', '&', PHP_QUERY_RFC3986));
        if (! is_string($token['access_token'] ?? null) || $token['access_token'] === '') {
            throw new CheckoutError('Точка не подтвердила авторизацию.', 502);
        }

        return $token;
    }

    public function tochkaAuthorization(string $customer, string $merchant): string
    {
        if (! $this->active) {
            throw new CheckoutError('Проект отключён.', 404);
        }
        $token = $this->tochkaToken(['grant_type' => 'client_credentials', 'scope' => self::TOCHKA_SCOPE]);
        $consent = $this->request('https://enter.tochka.com/uapi/v1.0/consents', [
            'Authorization: Bearer '.$token['access_token'], 'Content-Type: application/json',
        ], json_encode(['Data' => ['permissions' => ['ReadCustomerData', 'ReadAcquiringData', 'MakeAcquiringOperation']]], JSON_THROW_ON_ERROR));
        $consentId = $consent['Data']['consentId'] ?? '';
        if (! is_string($consentId) || $consentId === '') {
            throw new CheckoutError('Точка не создала запрос на авторизацию.', 502);
        }
        $state = $this->store.'.'.bin2hex(random_bytes(32));
        $this->query('INSERT OR REPLACE INTO goodman_external_tochka_oauth (store_id, id, state_hash, customer_code, merchant_id, expires_at) VALUES ({{store}}, 1, ?, ?, ?, ?)',
            [hash('sha256', $state), $customer, $merchant, time() + 900]);

        return 'https://enter.tochka.com/connect/authorize?'.http_build_query([
            'client_id' => GoodmanConfig::value('TOCHKA_CLIENT_ID'), 'response_type' => 'code', 'state' => $state,
            'redirect_uri' => $this->tochkaRedirect(), 'scope' => self::TOCHKA_SCOPE, 'consent_id' => $consentId,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connectTochka(string $state, string $code): void
    {
        if (! $this->active || ! str_starts_with($state, $this->store.'.') || $code === '' || strlen($code) > 2048) {
            throw new CheckoutError('Ссылка подключения недействительна. Откройте новую ссылку в боте.', 400);
        }
        $setup = $this->database->transaction(function () use ($state): array|false {
            $hash = hash('sha256', $state);
            $pending = $this->query('SELECT customer_code, merchant_id FROM {{read:external_tochka_oauth}} WHERE state_hash = ? AND expires_at >= ?', [$hash, time()])->fetch();
            if ($pending) {
                $this->query('DELETE FROM goodman_external_tochka_oauth WHERE store_id = {{store}} AND state_hash = ?', [$hash]);
            }

            return $pending;
        });
        if (! $setup) {
            throw new CheckoutError('Срок ссылки подключения истёк. Откройте новую ссылку в боте.', 400);
        }
        $token = $this->tochkaToken(['grant_type' => 'authorization_code', 'scope' => self::TOCHKA_SCOPE,
            'code' => $code, 'redirect_uri' => $this->tochkaRedirect()]);
        $tokenValues = self::tochkaTokenValues($token);
        $retailers = $this->request('https://enter.tochka.com/uapi/acquiring/v1.0/retailers?customerCode='.$setup['customer_code'],
            ['Authorization: Bearer '.$tokenValues['access']], '', 'GET');
        foreach ($retailers['Data']['Retailer'] ?? [] as $retailer) {
            if (($retailer['merchantId'] ?? '') === $setup['merchant_id'] && ($retailer['isActive'] ?? false) === true) {
                $modes = array_values(array_intersect(['card', 'sbp'], $retailer['paymentModes'] ?? []));
                if ($modes !== []) {
                    $this->saveProvider('tochka', $setup['customer_code'], $setup['merchant_id'], $tokenValues + ['paymentModes' => $modes]);

                    return;
                }
            }
        }
        throw new CheckoutError('Проверьте код клиента и активную торговую точку с оплатой картой или через СБП.', 400);
    }

    private static function tochkaTokenValues(array $token): array
    {
        if (! is_string($token['refresh_token'] ?? null) || $token['refresh_token'] === '') {
            throw new CheckoutError('Точка не выдала токен обновления. Подключите эквайринг заново.', 502);
        }

        return ['access' => $token['access_token'], 'refresh' => $token['refresh_token'],
            'expires' => time() + max(0, (int) ($token['expires_in'] ?? 0))];
    }

    private function tochkaCredentials(bool $enabledOnly): ?array
    {
        $keys = $this->credentials('tochka', $enabledOnly);
        if (! $keys || ($keys['expires'] ?? 0) > time() + 60) {
            return $keys;
        }
        $lock = Cache::lock('goodman:tochka:'.$this->store, 30);
        if (! $lock->get()) {
            throw new CheckoutError('Точка обновляет подключение. Повторите через несколько секунд.', 503);
        }
        try {
            $keys = $this->credentials('tochka', $enabledOnly);
            if (! $keys || ($keys['expires'] ?? 0) > time() + 60) {
                return $keys;
            }
            $token = $this->tochkaToken(['grant_type' => 'refresh_token', 'refresh_token' => $keys['refresh']]);
            $updated = array_replace($keys, self::tochkaTokenValues($token));
            $this->query('UPDATE goodman_external_providers SET credentials = ? WHERE store_id = {{store}} AND provider = ? AND credentials = ?',
                [$this->sealCredentials($updated), 'tochka', $keys['sealed']]);

            return $this->credentials('tochka', $enabledOnly);
        } finally {
            $lock->release();
        }
    }
}
