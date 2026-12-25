<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Persistence\StoreDatabase;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PDO;
use PDOStatement;
use RuntimeException;

final class CheckoutService
{
    use TochkaConnection;

    public const PROVIDERS = ['stripe' => 'Stripe', 'crypto' => 'Crypto Pay'] + PaymentGateways::NAMES;

    private const ORDER_SELECT = "SELECT o.*, COALESCE(x.currency, 'USD') AS currency, x.manual_instructions, x.buyer_email, x.locale,
                  p.transfer_reference, catalog.product, g.token AS gift_token, g.state AS gift_state
                  FROM {{read:external_orders:o}} LEFT JOIN {{read:external_order_context:x}} ON x.order_id = o.id
                  LEFT JOIN {{read:external_transfer_proofs:p}} ON p.order_id = o.id
                  LEFT JOIN {{read:external_order_products:catalog}} ON catalog.order_id = o.id
                  LEFT JOIN {{read:gifts:g}} ON g.id = o.gift_id";

    public function __construct(
        private readonly StoreDatabase $database,
        private readonly string $baseUrl,
        private readonly string $store,
        private readonly string $key,
        private readonly bool $active = true,
        private readonly ?Closure $transport = null,
    ) {}

    private function query(string $sql, array $params = []): PDOStatement
    {
        return $this->database->query($sql, $params);
    }

    public function link(string $action, array $params = []): string
    {
        return $this->baseUrl.'?'.http_build_query(['checkout' => $action, 'store' => $this->store, ...$params], '', '&', PHP_QUERY_RFC3986);
    }

    public static function textAmount(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function cents(string $amount): ?int
    {
        if (! preg_match('/^([0-9]{1,6})(?:[.,]([0-9]{1,2})0*)?$/D', $amount, $parts)) {
            return null;
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function discountedAmount(int $amount, int $percent): int
    {
        return max(0, (int) round($amount * (100 - $percent) / 100));
    }

    public function hasActivePromos(int $course): bool
    {
        return $this->query(
            'SELECT 1 FROM {{read:promo_codes:p}} WHERE p.enabled = 1 AND p.course_id IN (0, ?)
               AND NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id)
               AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?) LIMIT 1',
            [$course, time()],
        )->fetchColumn() !== false;
    }

    public function findPromo(string $code, int $course, int $product = 0, int $tariff = 0): ?array
    {
        $normalized = mb_strtoupper(trim($code));
        if ($normalized === '' || ! preg_match('/^[A-Z0-9_-]{2,32}$/D', $normalized)) {
            return null;
        }
        if ($product > 0 && $tariff > 0) {
            return $this->query(
                'SELECT * FROM {{read:promo_codes:p}} WHERE p.code = ? AND p.enabled = 1 AND p.course_id = 0
                   AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)
                   AND (
                       EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id AND pt.tariff_id = ?)
                       OR (NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id) AND p.product_id IN (0, ?))
                   )',
                [$normalized, time(), $tariff, $product],
            )->fetch() ?: null;
        }
        if ($product > 0) {
            return $this->query(
                'SELECT * FROM {{read:promo_codes:p}} WHERE p.code = ? AND p.enabled = 1 AND p.course_id = 0
                   AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)
                   AND (
                       EXISTS (
                           SELECT 1 FROM {{read:promo_tariffs:pt}}
                           JOIN {{read:tariffs:t}} ON t.id = pt.tariff_id
                           WHERE pt.promo_id = p.id AND t.product_id = ? AND t.enabled = 1
                       )
                       OR (NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id) AND p.product_id IN (0, ?))
                   )',
                [$normalized, time(), $product, $product],
            )->fetch() ?: null;
        }

        return $this->query(
            'SELECT * FROM {{read:promo_codes:p}} WHERE p.code = ? AND p.enabled = 1 AND p.course_id IN (0, ?)
               AND NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id)
               AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)',
            [$normalized, $course, time()],
        )->fetch() ?: null;
    }

    public static function discountedProviderPrice(string $currency, int $baseCents, int $percent): int
    {
        $discounted = self::discountedAmount($baseCents, $percent);
        if ($discounted > 0 && $currency === 'USD' && $discounted < 50) {
            return 50;
        }

        return $discounted;
    }

    public function providers(): array
    {
        $providers = $this->query('SELECT provider, enabled FROM {{read:external_providers}}')->fetchAll(PDO::FETCH_KEY_PAIR);
        if (! array_key_exists('test', $providers) && $this->testSettingEnabled()) {
            $providers['test'] = 1;
        }

        return $providers;
    }

    private function testSettingEnabled(): bool
    {
        return $this->query("SELECT value FROM {{read:bot_settings}} WHERE name = 'test_payment_enabled'")->fetchColumn() === '1';
    }

    public function saveProvider(string $provider, string $apiKey, string $secret, array $extra = []): void
    {
        $cipher = $this->sealCredentials(['apiKey' => $apiKey, 'secret' => $secret, ...$extra]);
        $this->query(
            'INSERT INTO bot_external_providers (store_id, provider, credentials, enabled) VALUES ({{store}}, ?, ?, 1)
             ON CONFLICT(store_id, provider) DO UPDATE SET credentials = excluded.credentials, enabled = 1',
            [$provider, $cipher],
        );
    }

    private function sealCredentials(array $data): string
    {
        unset($data['sealed']);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $json = json_encode($data, JSON_THROW_ON_ERROR);

        return base64_encode($nonce.sodium_crypto_secretbox($json, $nonce, hex2bin($this->key)));
    }

    public function setProviderEnabled(string $provider, bool $enabled): void
    {
        $this->query('UPDATE bot_external_providers SET enabled = ? WHERE {{store}} = store_id AND provider = ?', [(int) $enabled, $provider]);
    }

    private function credentials(string $provider, bool $enabledOnly): ?array
    {
        if ($provider === 'test') {
            $enabled = $this->providers()['test'] ?? 0;

            return (! $enabledOnly || $enabled) ? ['apiKey' => 'test', 'secret' => ''] : null;
        }
        $sealed = $this->query(
            'SELECT credentials FROM {{read:external_providers}} WHERE provider = ? AND (? = 0 OR enabled = 1)',
            [$provider, (int) $enabledOnly],
        )->fetchColumn();
        if ($sealed === false) {
            return null;
        }
        $packed = base64_decode($sealed, true);
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ($packed === false || strlen($packed) <= $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('Повреждены настройки внешней оплаты.');
        }
        $plain = sodium_crypto_secretbox_open(substr($packed, $size), substr($packed, 0, $size), hex2bin($this->key));
        if ($plain === false) {
            throw new RuntimeException('PROJECT_KEY не подходит для настроек внешней оплаты.');
        }

        return json_decode($plain, true, flags: JSON_THROW_ON_ERROR) + ['sealed' => $sealed];
    }

    public function price(int $course, string $currency = 'USD'): ?int
    {
        $price = $currency === 'USD' ? $this->query('SELECT cents FROM {{read:external_prices}} WHERE course_id = ?', [$course])->fetchColumn()
            : $this->query('SELECT cents FROM {{read:external_local_prices}} WHERE course_id = ? AND currency = ?', [$course, $currency])->fetchColumn();

        return $price === false ? null : (int) $price;
    }

    public function setPrice(int $course, int $cents, string $currency = 'USD'): void
    {
        if ($currency === 'USD') {
            if ($cents === 0) {
                $this->query('DELETE FROM bot_external_prices WHERE {{store}} = store_id AND course_id = ?', [$course]);
            } else {
                $this->query('INSERT INTO bot_external_prices (store_id, course_id, cents) VALUES ({{store}}, ?, ?) ON CONFLICT(store_id, course_id) DO UPDATE SET cents = excluded.cents', [$course, $cents]);
            }
        } elseif ($cents === 0) {
            $this->query('DELETE FROM bot_external_local_prices WHERE {{store}} = store_id AND course_id = ? AND currency = ?', [$course, $currency]);
        } else {
            $this->query(
                'INSERT INTO bot_external_local_prices (store_id, course_id, currency, cents) VALUES ({{store}}, ?, ?, ?) ON CONFLICT(store_id, course_id, currency) DO UPDATE SET cents = excluded.cents',
                [$course, $currency, $cents],
            );
        }
    }

    public static function currency(string $provider): string
    {
        return match ($provider) {
            'test' => 'TEST',
            'promo' => 'PROMO',
            default => PaymentGateways::CURRENCIES[$provider] ?? 'USD',
        };
    }

    public function courseProduct(int $course, string $provider): ?string
    {
        $product = $this->query('SELECT product FROM {{read:external_course_products}} WHERE course_id = ? AND provider = ?', [$course, $provider])->fetchColumn();

        return $product === false ? null : $product;
    }

    public function setCourseProduct(int $course, string $provider, ?string $product): void
    {
        if ($product === null) {
            $this->query('DELETE FROM bot_external_course_products WHERE {{store}} = store_id AND course_id = ? AND provider = ?', [$course, $provider]);

            return;
        }
        if (! PaymentGateways::validProduct($provider, $product)) {
            throw new CheckoutError('Недопустимый идентификатор товара.', 400);
        }
        $this->query('INSERT INTO bot_external_course_products (store_id, course_id, provider, product) VALUES ({{store}}, ?, ?, ?)
            ON CONFLICT(store_id, course_id, provider) DO UPDATE SET product = excluded.product', [$course, $provider, $product]);
    }

    public function tariffProduct(int $tariff, string $provider): ?string
    {
        $product = $this->query('SELECT product FROM {{read:external_tariff_products}} WHERE tariff_id = ? AND provider = ?', [$tariff, $provider])->fetchColumn();

        return $product === false ? null : $product;
    }

    public function setTariffProduct(int $tariff, string $provider, ?string $product): void
    {
        if ($product === null) {
            $this->query('DELETE FROM bot_external_tariff_products WHERE {{store}} = store_id AND tariff_id = ? AND provider = ?', [$tariff, $provider]);

            return;
        }
        if (! PaymentGateways::validProduct($provider, $product)) {
            throw new CheckoutError('Недопустимый идентификатор товара.', 400);
        }
        $this->query('INSERT INTO bot_external_tariff_products (store_id, tariff_id, provider, product) VALUES ({{store}}, ?, ?, ?)
            ON CONFLICT(store_id, tariff_id, provider) DO UPDATE SET product = excluded.product', [$tariff, $provider, $product]);
    }

    public function availableForTariff(int $tariffId, string $currency, int $amount): array
    {
        $options = [];
        foreach (array_filter($this->providers()) as $provider => $enabled) {
            if (! isset(self::PROVIDERS[$provider])
                || (isset(PaymentGateways::CATALOG[$provider]) && $this->tariffProduct($tariffId, $provider) === null)) {
                continue;
            }
            if ($provider === 'test') {
                $options[$provider] = ['currency' => 'TEST', 'cents' => 0];

                continue;
            }
            if ($amount > 0 && self::currency($provider) === $currency) {
                $options[$provider] = ['currency' => $currency, 'cents' => $amount];
            }
        }

        return $options;
    }

    public function productOffer(int $productId, int $tariffId): ?array
    {
        if (! $this->active) {
            return null;
        }
        $row = $this->query(
            'SELECT p.id AS product_id, p.title, p.description, t.id AS tariff_id, t.title AS tariff_title,
                    t.kind, t.currency, t.amount, t.days, t.trial_days, t.trial_amount
             FROM {{read:products:p}} JOIN {{read:tariffs:t}} ON t.product_id = p.id
             WHERE p.id = ? AND p.published = 1 AND t.id = ? AND t.enabled = 1',
            [$productId, $tariffId],
        )->fetch();
        if (! $row) {
            return null;
        }
        $effectiveAmount = $row['kind'] === 'trial' ? (int) $row['trial_amount'] : (int) $row['amount'];
        $effectiveDays = $row['kind'] === 'trial' ? (int) $row['trial_days'] : (int) $row['days'];
        $tariffCourses = $this->query(
            'SELECT c.id, c.title
             FROM {{read:tariff_resources:tr}}
             JOIN {{read:product_resources:pr}} ON pr.course_id = tr.course_id AND pr.product_id = ?
             JOIN {{read:courses:c}} ON c.id = tr.course_id
             WHERE tr.tariff_id = ?
             ORDER BY c.id',
            [$productId, $tariffId],
        )->fetchAll();
        $courses = $tariffCourses !== [] ? $tariffCourses : $this->query(
            'SELECT c.id, c.title
             FROM {{read:product_resources:pr}}
             JOIN {{read:courses:c}} ON c.id = pr.course_id
             WHERE pr.product_id = ?
             ORDER BY c.id',
            [$productId],
        )->fetchAll();
        $firstCourse = $courses !== [] ? (int) $courses[0]['id'] : 0;

        return $row + [
            'effective_amount' => $effectiveAmount,
            'effective_days' => $effectiveDays,
            'course_id' => $firstCourse,
            'resource_titles' => array_column($courses, 'title'),
        ];
    }

    public function hasActiveProductPromos(int $productId, int $tariffId = 0): bool
    {
        if ($tariffId > 0) {
            return $this->query(
                'SELECT 1 FROM {{read:promo_codes:p}} WHERE p.enabled = 1 AND p.course_id = 0
                   AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)
                   AND (
                       EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id AND pt.tariff_id = ?)
                       OR (NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id) AND p.product_id IN (0, ?))
                   )
                 LIMIT 1',
                [time(), $tariffId, $productId],
            )->fetchColumn() !== false;
        }

        return $this->query(
            'SELECT 1 FROM {{read:promo_codes:p}} WHERE p.enabled = 1 AND p.course_id = 0
               AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)
               AND (
                   EXISTS (
                       SELECT 1 FROM {{read:promo_tariffs:pt}}
                       JOIN {{read:tariffs:t}} ON t.id = pt.tariff_id
                       WHERE pt.promo_id = p.id AND t.product_id = ? AND t.enabled = 1
                   )
                   OR (NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id) AND p.product_id IN (0, ?))
               )
             LIMIT 1',
            [time(), $productId, $productId],
        )->fetchColumn() !== false;
    }

    public function available(int $course): array
    {
        $options = [];
        foreach (array_filter($this->providers()) as $provider => $enabled) {
            if (! isset(self::PROVIDERS[$provider])
                || (isset(PaymentGateways::CATALOG[$provider]) && $this->courseProduct($course, $provider) === null)) {
                continue;
            }
            if ($provider === 'test') {
                $options[$provider] = ['currency' => 'TEST', 'cents' => 0];

                continue;
            }
            $currency = self::currency($provider);
            $amount = $this->price($course, $currency);
            if ($amount !== null) {
                $options[$provider] = ['currency' => $currency, 'cents' => $amount];
            }
        }

        return $options;
    }

    public function offer(int $course): ?array
    {
        if (! $this->active) {
            return null;
        }

        return $this->query('SELECT id, title, description, days FROM {{read:courses}} WHERE id = ? AND published = 1', [$course])->fetch() ?: null;
    }

    private function request(string $url, array $headers, string $data = '', string $method = 'POST', bool $xml = false): array
    {
        if ($this->transport) {
            return ($this->transport)($url, $headers, $data, $method, $xml);
        }
        $http = Http::connectTimeout(4)->timeout(12)->withoutRedirecting();
        $headerMap = [];
        foreach ($headers as $line) {
            [$name, $value] = explode(':', $line, 2);
            $headerMap[$name] = trim($value);
        }
        try {
            $response = $http->withHeaders($headerMap)->send($method, $url, $method === 'GET' ? [] : ['body' => $data]);
        } catch (ConnectionException) {
            throw new CheckoutError('Платёжный сервис временно недоступен.', 502);
        }
        if (! $response->successful()) {
            throw new CheckoutError('Платёжный сервис временно недоступен.', 502);
        }
        $result = $xml ? PaymentGateways::readXml($response->body()) : $response->json();
        if (! is_array($result)) {
            throw new CheckoutError('Некорректный ответ платёжного сервиса.', 502);
        }

        return $result;
    }

    public function donationProviders(): array
    {
        $options = [];
        foreach (array_filter($this->providers()) as $provider => $enabled) {
            if (! isset(self::PROVIDERS[$provider]) || isset(PaymentGateways::CATALOG[$provider])) {
                continue;
            }
            $options[$provider] = ['currency' => self::currency($provider)];
        }

        return $options;
    }

    public function createOrder(
        int $course,
        string $provider,
        int $approvedCents,
        array $buyer = [],
        string $locale = BotLocale::DEFAULT,
        ?string $promoCode = null,
        bool $isGift = false,
    ): array {
        $offer = $this->offer($course);
        $validProvider = $provider === 'promo' || isset(self::PROVIDERS[$provider]);
        if (! $offer || ! $validProvider) {
            throw CheckoutError::buyer('course_unavailable', 404);
        }
        $promo = null;
        if ($promoCode !== null && $promoCode !== '') {
            $promo = $this->findPromo($promoCode, $course);
            if (! $promo) {
                throw CheckoutError::buyer('promo_invalid', 400);
            }
            if (isset(PaymentGateways::CATALOG[$provider])) {
                throw CheckoutError::buyer('method_unavailable', 409);
            }
        }
        $currency = self::currency($provider);
        if ($provider === 'test') {
            $price = 0;
        } elseif ($provider === 'promo') {
            if (! $promo || (int) $promo['percent'] !== 100) {
                throw CheckoutError::buyer('promo_invalid', 400);
            }
            $price = 0;
        } else {
            $basePrice = $this->price($course, $currency);
            if ($basePrice === null) {
                throw CheckoutError::buyer('offer_changed', 409);
            }
            $price = $promo ? self::discountedProviderPrice($currency, $basePrice, (int) $promo['percent']) : $basePrice;
        }
        if ($price !== $approvedCents) {
            throw CheckoutError::buyer('offer_changed', 409);
        }
        $credentials = match ($provider) {
            'promo' => ['apiKey' => 'promo', 'secret' => ''],
            'tochka' => $this->tochkaCredentials(true),
            default => $this->credentials($provider, true),
        };
        if (! $credentials) {
            throw CheckoutError::buyer('method_unavailable', 409);
        }
        $product = $this->courseProduct($course, $provider);
        if (isset(PaymentGateways::CATALOG[$provider]) && $product === null) {
            throw new CheckoutError('Для курса пока не привязан товар платёжной системы.', 409);
        }
        $email = ServiceNotifications::email($buyer['email'] ?? null);
        if (ServiceNotifications::enabled() && $email === null) {
            throw CheckoutError::buyer('email_required', 400);
        }
        $offer['cents'] = $price;
        $reference = bin2hex(random_bytes(16));
        if (! in_array($provider, ['test', 'promo'], true) && $price > 0) {
            $limitCheck = \App\Services\Bot\Platform\RevenueLimitService::checkAndReserve(
                $this->database->storeId ?? 0,
                'external_orders',
                $reference,
                $price,
                $currency,
            );
            if (! $limitCheck['allowed']) {
                throw CheckoutError::buyer('purchases_unavailable', 503);
            }
        }
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->database->transaction(function () use ($reference, $code, $course, $offer, $provider, $currency, $credentials, $product, $email, $locale, $promo, $isGift): void {
            $giftId = null;
            if ($isGift) {
                $this->query(
                    "INSERT INTO bot_gifts (store_id, id, token, course_id, days, buyer_user_id, source, state, created_at)
                     VALUES ({{store}}, {{next:gifts}}, ?, ?, ?, NULL, ?, 'pending', ?)",
                    [bin2hex(random_bytes(12)), $course, $offer['days'], "external_ref:{$reference}", time()],
                );
                $giftId = (int) $this->database->lastInsertId();
            }
            $this->query(
                'INSERT INTO bot_external_orders (store_id, id, reference, claim_hash, course_id, course_title, days, cents, provider, created_at, promo_id, promo_code, gift_id)
                 VALUES ({{store}}, {{next:external_orders}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$reference, hash('sha256', $code), $course, $offer['title'], $offer['days'], $offer['cents'], $provider, time(), $promo['id'] ?? null, $promo['code'] ?? null, $giftId],
            );
            $id = (int) $this->database->lastInsertId();
            $this->query('INSERT INTO bot_external_order_context (store_id, order_id, currency, manual_instructions, buyer_email, locale) VALUES ({{store}}, ?, ?, ?, ?, ?)',
                [$id, $currency, $provider === 'manual' ? $credentials['apiKey'] : null, $email, BotLocale::resolve($locale)]);
            if ($product !== null) {
                $this->query('INSERT INTO bot_external_order_products (store_id, order_id, product) VALUES ({{store}}, ?, ?)', [$id, $product]);
            }
        });
        $statusUrl = $this->link('status', ['code' => $code]);
        if ($provider === 'promo') {
            $gatewayId = $reference;
            $payUrl = $statusUrl;
            $fields = [];
            $embed = false;
        } else {
            $result = PaymentGateways::create($provider, $credentials,
                $offer + ['reference' => $reference, 'currency' => $currency, 'product' => $product],
                $this->request(...), [
                    'status' => $statusUrl,
                    'cancel' => $this->link('course', ['course' => $course, 'lang' => BotLocale::resolve($locale)]),
                    'hook' => $this->link('webhook', ['provider' => $provider]), 'code' => $code,
                ], $buyer);
            [$gatewayId, $payUrl] = [$result['id'], $result['url']];
            $fields = $result['fields'] ?? [];
            $embed = $result['embed'] ?? false;
        }
        if ($gatewayId === '' || ! is_string($payUrl) || ! BotConfig::https($payUrl)) {
            if (! in_array($provider, ['test', 'promo'], true)) {
                \App\Services\Bot\Platform\RevenueLimitService::releaseReservation($this->database->storeId ?? 0, 'external_orders', $reference);
            }
            throw new CheckoutError('Платёжный сервис не вернул веб-страницу счёта.', 502);
        }

        $this->query('UPDATE bot_external_orders SET gateway_id = ? WHERE {{store}} = store_id AND reference = ?', [$gatewayId, $reference]);
        if ($provider === 'test' || $provider === 'promo') {
            $this->database->transaction(function () use ($provider, $reference, $gatewayId, $offer): void {
                $this->recordPayment($provider, $reference, $gatewayId, $provider.'-'.$reference, $offer['cents']);
            });
        }

        return ['payUrl' => $payUrl, 'statusUrl' => $statusUrl, 'fields' => $fields, 'embed' => $embed];
    }

    public function createTariffOrder(
        int $productId,
        int $tariffId,
        string $provider,
        int $approvedCents,
        array $buyer = [],
        string $locale = BotLocale::DEFAULT,
        ?string $promoCode = null,
        bool $isGift = false,
    ): array {
        $offer = $this->productOffer($productId, $tariffId);
        $validProvider = $provider === 'promo' || isset(self::PROVIDERS[$provider]);
        if (! $offer || ! $validProvider || $offer['currency'] === 'XTR' || $offer['currency'] === 'FREE') {
            throw CheckoutError::buyer('course_unavailable', 404);
        }
        $promo = null;
        if ($promoCode !== null && $promoCode !== '') {
            $promo = $this->findPromo($promoCode, 0, $productId, $tariffId);
            if (! $promo) {
                throw CheckoutError::buyer('promo_invalid', 400);
            }
            if (isset(PaymentGateways::CATALOG[$provider])) {
                throw CheckoutError::buyer('method_unavailable', 409);
            }
        }
        $currency = self::currency($provider);
        if ($provider === 'test') {
            $price = 0;
        } elseif ($provider === 'promo') {
            if (! $promo || (int) $promo['percent'] !== 100) {
                throw CheckoutError::buyer('promo_invalid', 400);
            }
            $price = 0;
        } else {
            if ($currency !== $offer['currency'] || (int) $offer['effective_amount'] <= 0) {
                throw CheckoutError::buyer('offer_changed', 409);
            }
            $basePrice = (int) $offer['effective_amount'];
            $price = $promo ? self::discountedProviderPrice($currency, $basePrice, (int) $promo['percent']) : $basePrice;
        }
        if ($price !== $approvedCents) {
            throw CheckoutError::buyer('offer_changed', 409);
        }
        $credentials = match ($provider) {
            'promo' => ['apiKey' => 'promo', 'secret' => ''],
            'tochka' => $this->tochkaCredentials(true),
            default => $this->credentials($provider, true),
        };
        if (! $credentials) {
            throw CheckoutError::buyer('method_unavailable', 409);
        }
        $extProduct = $this->tariffProduct($tariffId, $provider);
        if (isset(PaymentGateways::CATALOG[$provider]) && $extProduct === null) {
            throw new CheckoutError('Для тарифа пока не привязан товар платёжной системы.', 409);
        }
        $email = ServiceNotifications::email($buyer['email'] ?? null);
        $mode = OrderEmailMode::resolve($this->database, $productId);
        if ($email === null && ($mode === OrderEmailMode::Required || ($buyer['email'] ?? '') !== '')) {
            throw CheckoutError::buyer('email_required', 400);
        }
        $courseId = (int) $offer['course_id'];
        $days = (int) $offer['effective_days'];
        $orderTitle = $offer['title'].' · '.$offer['tariff_title'];
        $payloadOffer = [
            'id' => $productId,
            'title' => $orderTitle,
            'description' => $offer['description'] ?? '',
            'days' => $days,
            'cents' => $price,
            'reference' => '',
            'currency' => $currency,
            'product' => $extProduct,
        ];
        $reference = bin2hex(random_bytes(16));
        if (! in_array($provider, ['test', 'promo'], true) && $price > 0) {
            $limitCheck = \App\Services\Bot\Platform\RevenueLimitService::checkAndReserve(
                $this->database->storeId ?? 0,
                'external_orders',
                $reference,
                $price,
                $currency,
            );
            if (! $limitCheck['allowed']) {
                throw CheckoutError::buyer('purchases_unavailable', 503);
            }
        }
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->database->transaction(function () use (
            $reference, $code, $courseId, $productId, $tariffId, $offer, $days, $price, $provider,
            $currency, $credentials, $extProduct, $email, $locale, $promo, $isGift
        ): void {
            $giftId = null;
            if ($isGift) {
                $this->query(
                    "INSERT INTO bot_gifts (store_id, id, token, course_id, product_id, tariff_id, days, buyer_user_id, source, state, created_at)
                     VALUES ({{store}}, {{next:gifts}}, ?, ?, ?, ?, ?, NULL, ?, 'pending', ?)",
                    [bin2hex(random_bytes(12)), $courseId, $productId, $tariffId, $days, "external_ref:{$reference}", time()],
                );
                $giftId = (int) $this->database->lastInsertId();
            }
            $this->query(
                'INSERT INTO bot_external_orders (store_id, id, reference, claim_hash, course_id, product_id, tariff_id, course_title, tariff_title, days, cents, provider, created_at, promo_id, promo_code, gift_id)
                 VALUES ({{store}}, {{next:external_orders}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$reference, hash('sha256', $code), $courseId, $productId, $tariffId, $offer['title'], $offer['tariff_title'], $days, $price, $provider, time(), $promo['id'] ?? null, $promo['code'] ?? null, $giftId],
            );
            $id = (int) $this->database->lastInsertId();
            $this->query('INSERT INTO bot_external_order_context (store_id, order_id, currency, manual_instructions, buyer_email, locale) VALUES ({{store}}, ?, ?, ?, ?, ?)',
                [$id, $currency, $provider === 'manual' ? $credentials['apiKey'] : null, $email, BotLocale::resolve($locale)]);
            if ($extProduct !== null) {
                $this->query('INSERT INTO bot_external_order_products (store_id, order_id, product) VALUES ({{store}}, ?, ?)', [$id, $extProduct]);
            }
        });
        $statusUrl = $this->link('status', ['code' => $code]);
        if ($provider === 'promo') {
            $gatewayId = $reference;
            $payUrl = $statusUrl;
            $fields = [];
            $embed = false;
        } else {
            $payloadOffer['reference'] = $reference;
            $result = PaymentGateways::create($provider, $credentials, $payloadOffer, $this->request(...), [
                'status' => $statusUrl,
                'cancel' => $this->link('product', ['product' => $productId, 'tariff' => $tariffId, 'lang' => BotLocale::resolve($locale)]),
                'hook' => $this->link('webhook', ['provider' => $provider]), 'code' => $code,
            ], $buyer);
            [$gatewayId, $payUrl] = [$result['id'], $result['url']];
            $fields = $result['fields'] ?? [];
            $embed = $result['embed'] ?? false;
        }
        if ($gatewayId === '' || ! is_string($payUrl) || ! BotConfig::https($payUrl)) {
            if (! in_array($provider, ['test', 'promo'], true)) {
                \App\Services\Bot\Platform\RevenueLimitService::releaseReservation($this->database->storeId ?? 0, 'external_orders', $reference);
            }
            throw new CheckoutError('Платёжный сервис не вернул веб-страницу счёта.', 502);
        }
        $this->query('UPDATE bot_external_orders SET gateway_id = ? WHERE {{store}} = store_id AND reference = ?', [$gatewayId, $reference]);
        if ($provider === 'test' || $provider === 'promo') {
            $this->database->transaction(function () use ($provider, $reference, $gatewayId, $price): void {
                $this->recordPayment($provider, $reference, $gatewayId, $provider.'-'.$reference, $price);
            });
        }

        return ['payUrl' => $payUrl, 'statusUrl' => $statusUrl, 'fields' => $fields, 'embed' => $embed];
    }

    public function createDonation(string $provider, int $cents, array $buyer = [], string $locale = BotLocale::DEFAULT, string $title = 'Поддержка автора'): array
    {
        if (! $this->active || ! isset(self::PROVIDERS[$provider]) || isset(PaymentGateways::CATALOG[$provider])) {
            throw CheckoutError::buyer('method_unavailable', 409);
        }
        $currency = self::currency($provider);
        if ($provider === 'test') {
            $cents = 0;
        } elseif ($cents < ($currency === 'USD' ? 50 : 1)) {
            throw CheckoutError::buyer('retry_checkout', 400);
        }
        $credentials = $provider === 'tochka' ? $this->tochkaCredentials(true) : $this->credentials($provider, true);
        if (! $credentials) {
            throw CheckoutError::buyer('method_unavailable', 409);
        }
        $email = ServiceNotifications::email($buyer['email'] ?? null);
        if (ServiceNotifications::enabled() && $email === null) {
            throw CheckoutError::buyer('email_required', 400);
        }
        $reference = bin2hex(random_bytes(16));
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $resolvedLocale = BotLocale::resolve($locale);
        $this->database->transaction(function () use ($reference, $code, $provider, $cents, $currency, $credentials, $email, $resolvedLocale): void {
            $this->query(
                "INSERT INTO bot_donations (store_id, id, reference, claim_hash, channel, provider, amount, currency, manual_instructions, buyer_email, locale, state, created_at)
                 VALUES ({{store}}, {{next:donations}}, ?, ?, 'web', ?, ?, ?, ?, ?, ?, 'pending', ?)",
                [$reference, hash('sha256', $code), $provider, $cents, $currency, $provider === 'manual' ? $credentials['apiKey'] : null, $email, $resolvedLocale, time()],
            );
        });
        $statusUrl = $this->link('donate_status', ['code' => $code]);
        $result = PaymentGateways::create($provider, $credentials,
            ['title' => $title, 'cents' => $cents, 'reference' => $reference, 'currency' => $currency, 'product' => null],
            $this->request(...), [
                'status' => $statusUrl,
                'cancel' => $this->link('donate', ['lang' => $resolvedLocale]),
                'hook' => $this->link('webhook', ['provider' => $provider]), 'code' => $code,
            ], $buyer);
        [$gatewayId, $payUrl] = [$result['id'], $result['url']];
        $fields = $result['fields'] ?? [];
        $embed = $result['embed'] ?? false;
        if ($gatewayId === '' || ! is_string($payUrl) || ! BotConfig::https($payUrl)) {
            throw new CheckoutError('Платёжный сервис не вернул веб-страницу счёта.', 502);
        }

        $this->query('UPDATE bot_donations SET gateway_id = ? WHERE {{store}} = store_id AND reference = ?', [$gatewayId, $reference]);
        if ($provider === 'test') {
            $this->query(
                "UPDATE bot_donations SET state = 'paid', paid_at = ?, gateway_payment = ?, channel = 'test'
                 WHERE {{store}} = store_id AND reference = ? AND provider = 'test'",
                [time(), 'test-'.$reference, $reference],
            );
        }

        return ['payUrl' => $payUrl, 'statusUrl' => $statusUrl, 'fields' => $fields, 'embed' => $embed];
    }

    public function donationByCode(string $code): ?array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{43}$/D', $code)) {
            return null;
        }

        return $this->query('SELECT * FROM {{read:donations}} WHERE claim_hash = ?', [hash('sha256', $code)])->fetch() ?: null;
    }

    public function donation(int $id): ?array
    {
        return $this->query('SELECT * FROM {{read:donations}} WHERE id = ?', [$id])->fetch() ?: null;
    }

    public function submitDonationTransferProof(int $id, string $reference): void
    {
        if (! preg_match('~^[\pL\pN][\pL\pN ._/#-]{5,119}$~uD', $reference)) {
            throw CheckoutError::buyer('transfer_number_invalid', 400);
        }
        $updated = $this->query(
            "UPDATE bot_donations SET transfer_reference = ?, state = 'paid', paid_at = ?
             WHERE {{store}} = store_id AND id = ? AND provider = 'manual' AND state = 'pending' AND transfer_reference IS NULL",
            [mb_strtoupper($reference), time(), $id],
        )->rowCount();
        if (! $updated) {
            throw CheckoutError::buyer('transfer_duplicate', 409);
        }
    }

    public function orderByCode(string $code): ?array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{43}$/D', $code)) {
            return null;
        }

        return $this->query(self::ORDER_SELECT.' WHERE o.claim_hash = ?', [hash('sha256', $code)])->fetch() ?: null;
    }

    public function order(int $id): ?array
    {
        return $this->query(self::ORDER_SELECT.' WHERE o.id = ?', [$id])->fetch() ?: null;
    }

    public function orders(int $course, int $limit, int $offset): array
    {
        return $this->query(self::ORDER_SELECT.' WHERE o.course_id = ? ORDER BY o.id DESC LIMIT ? OFFSET ?',
            [$course, $limit, $offset])->fetchAll();
    }

    public function tariffOrders(int $tariffId, int $limit, int $offset): array
    {
        return $this->query(self::ORDER_SELECT.' WHERE o.tariff_id = ? ORDER BY o.id DESC LIMIT ? OFFSET ?',
            [$tariffId, $limit, $offset])->fetchAll();
    }

    private function gatewayOrder(string $provider, string $gateway): ?array
    {
        return $this->query(self::ORDER_SELECT.' WHERE o.provider = ? AND o.gateway_id = ?', [$provider, $gateway])->fetch() ?: null;
    }

    private function gatewayDonation(string $provider, string $gateway): ?array
    {
        $row = $this->query('SELECT * FROM {{read:donations}} WHERE provider = ? AND gateway_id = ?', [$provider, $gateway])->fetch();

        return $row ? $row + ['cents' => (int) $row['amount'], 'is_donation' => true] : null;
    }

    public function prepareAdditionalCallback(string $provider, string $raw, array $server, array $query): array
    {
        $credentials = $this->credentials($provider, false);
        if (! $credentials) {
            throw new CheckoutError('Неизвестный способ оплаты.', 404);
        }

        return PaymentGateways::callback($provider, $credentials, $raw, $server, $query,
            $this->request(...), function (string $id, bool $byReference = false) use ($provider) {
                if ($byReference) {
                    $order = $this->query(self::ORDER_SELECT.' WHERE o.provider = ? AND o.reference = ? AND o.gateway_id IS NOT NULL',
                        [$provider, $id])->fetch();
                    if ($order) {
                        return $order;
                    }
                    $donation = $this->query('SELECT * FROM {{read:donations}} WHERE provider = ? AND reference = ? AND gateway_id IS NOT NULL',
                        [$provider, $id])->fetch();

                    return $donation ? $donation + ['cents' => (int) $donation['amount'], 'is_donation' => true] : null;
                }

                return $this->gatewayOrder($provider, $id) ?? $this->gatewayDonation($provider, $id);
            });
    }

    public function confirmAdditionalPayment(string $provider, array $signal): void
    {
        if (! isset($signal['gateway'], $signal['cents'], $signal['transaction']) || $signal['transaction'] === '') {
            return;
        }
        $order = $this->gatewayOrder($provider, $signal['gateway']);
        if (! $order) {
            $donation = $this->gatewayDonation($provider, $signal['gateway']);
            if ($donation && ($signal['ref'] ?? $donation['reference']) === $donation['reference']
                && $donation['currency'] === $signal['currency'] && $donation['cents'] === $signal['cents']
                && in_array($donation['state'], ['pending', 'expired'], true)) {
                $this->query(
                    "UPDATE bot_donations SET state = 'paid', paid_at = ?, gateway_payment = ?
                     WHERE {{store}} = store_id AND id = ? AND state IN ('pending', 'expired')",
                    [time(), $signal['transaction'], $donation['id']],
                );
            }

            return;
        }
        if (($signal['ref'] ?? $order['reference']) !== $order['reference']
            || $order['currency'] !== $signal['currency'] || $order['cents'] !== $signal['cents']
            || ! in_array($order['state'], ['pending', 'expired'], true)) {
            return;
        }
        $recorded = $this->query('INSERT OR IGNORE INTO bot_external_provider_payments (store_id, order_id, provider, transaction_id) VALUES ({{store}}, ?, ?, ?)',
            [$order['id'], $provider, $signal['transaction']])->rowCount();
        if ($recorded) {
            $this->recordPayment($provider, $order['reference'], $order['gateway_id'], $signal['transaction'], $signal['cents']);
        }
    }

    public function providerStatus(array $order): array
    {
        $provider = $order['provider'];
        $credentials = $provider === 'tochka' ? $this->tochkaCredentials(false) : $this->credentials($provider, false);
        if (! $credentials) {
            return [];
        }

        return match ($provider) {
            'paypal' => Gateways\PayPalGateway::status($credentials, $order, $this->request(...)),
            'tochka' => Gateways\TochkaGateway::status($credentials, $order, $this->request(...)),
            default => [],
        };
    }

    public function pendingTochkaOrders(): array
    {
        $now = time();
        $orders = $this->query(self::ORDER_SELECT." LEFT JOIN {{read:external_tochka_checks:t}} ON t.order_id = o.id
            WHERE o.provider = 'tochka' AND o.state = 'pending' AND o.gateway_id IS NOT NULL
              AND o.created_at >= ? AND COALESCE(t.checked_at, 0) < ? ORDER BY COALESCE(t.checked_at, 0), o.id LIMIT 5",
            [$now - 2 * BotConfig::DAY, $now - 180])->fetchAll();
        foreach ($orders as $order) {
            $this->query('INSERT OR REPLACE INTO bot_external_tochka_checks (store_id, order_id, checked_at) VALUES ({{store}}, ?, ?)', [$order['id'], $now]);
        }

        return $orders;
    }

    public function submitTransferProof(int $id, string $reference): void
    {
        if (! preg_match('~^[\pL\pN][\pL\pN ._/#-]{5,119}$~uD', $reference)) {
            throw CheckoutError::buyer('transfer_number_invalid', 400);
        }
        $result = $this->query(
            "INSERT OR IGNORE INTO bot_external_transfer_proofs (store_id, order_id, transfer_reference)
             SELECT {{store}}, id, ? FROM {{read:external_orders}} WHERE id = ? AND provider = 'manual' AND state = 'pending'",
            [mb_strtoupper($reference), $id],
        )->rowCount();
        if (! $result) {
            throw CheckoutError::buyer('transfer_duplicate', 409);
        }
    }

    public function reviewTransfer(int $id, bool $approve): void
    {
        $this->database->transaction(function () use ($id, $approve): void {
            $updated = $this->query(
                "UPDATE bot_external_orders SET state = ?, paid_at = ?
                 WHERE {{store}} = store_id AND id = ? AND provider = 'manual' AND state = 'pending'
                   AND EXISTS (SELECT 1 FROM {{read:external_transfer_proofs:p}} WHERE p.order_id = bot_external_orders.id)",
                [$approve ? 'paid' : 'rejected', $approve ? time() : null, $id],
            )->rowCount();
            if ($updated && $approve) {
                $this->finalizePaidOrder($this->order($id));
            }
        });
    }

    public function recordClaim(int $id, int $user, int $now): void
    {
        $this->query('UPDATE bot_external_orders SET claimed_by = ?, claimed_at = ? WHERE {{store}} = store_id AND id = ? AND claimed_by IS NULL', [$user, $now, $id]);
    }

    public function verifyWebhook(string $provider, string $raw, string $signature): array
    {
        $adapter = match ($provider) {
            'stripe' => Gateways\StripeGateway::class,
            'crypto' => Gateways\CryptoBotGateway::class,
            default => throw new CheckoutError('Неизвестный способ оплаты.', 404),
        };
        $keys = $this->credentials($provider, false);
        if (! $keys) {
            throw new CheckoutError('Неизвестный способ оплаты.', 404);
        }

        return $adapter::verify($raw, $signature, $keys);
    }

    public function applyWebhook(string $provider, array $event): ?array
    {
        $signal = match ($provider) {
            'stripe' => Gateways\StripeGateway::event($event),
            'crypto' => Gateways\CryptoBotGateway::event($event),
            default => [],
        };
        if (($signal['kind'] ?? '') === 'paid') {
            if ($provider === 'stripe' && ($signal['currency'] ?? '') !== '' && strtoupper((string) $signal['currency']) !== 'USD') {
                return null;
            }
            $this->recordPayment($provider, $signal['ref'], $signal['gateway'], $signal['payment'], $signal['cents']);
        } elseif (($signal['kind'] ?? '') === 'expired') {
            $expiredRows = $this->query("UPDATE bot_external_orders SET state = 'expired' WHERE store_id = {{store}}
                AND reference = ? AND provider = ? AND gateway_id = ? AND state = 'pending'",
                [$signal['ref'], $provider, $signal['gateway']])->rowCount();
            if ($expiredRows > 0) {
                \App\Services\Bot\Platform\RevenueLimitService::releaseReservation($this->database->storeId ?? 0, 'external_orders', (string) $signal['ref']);
            }
            $this->query("UPDATE bot_donations SET state = 'expired' WHERE store_id = {{store}}
                AND reference = ? AND provider = ? AND gateway_id = ? AND state = 'pending'",
                [$signal['ref'], $provider, $signal['gateway']]);
        } elseif (($signal['kind'] ?? '') === 'refunded') {
            $order = $this->query(
                'SELECT * FROM {{read:external_orders}} WHERE reference = ? AND provider = ? AND cents = ?
                 AND gateway_id IS NOT NULL AND (gateway_payment IS NULL OR gateway_payment = ?)',
                [$signal['ref'], $provider, $signal['cents'], $signal['payment']],
            )->fetch();
            if ($order && ! in_array($order['state'], ['refunded', 'revoked'], true)) {
                $this->query("UPDATE bot_external_orders SET state = 'refunded', gateway_payment = ? WHERE store_id = {{store}} AND id = ?",
                    [$signal['payment'], $order['id']]);
                \App\Services\Bot\Platform\RevenueLimitService::recordRefund($this->database->storeId ?? 0, 'external_orders', (string) $order['reference']);
                if ($order['gift_id'] !== null) {
                    $this->query("UPDATE bot_gifts SET state = 'revoked' WHERE {{store}} = store_id AND id = ?", [$order['gift_id']]);
                }

                return $order;
            }
            $donation = $this->query(
                'SELECT * FROM {{read:donations}} WHERE reference = ? AND provider = ? AND amount = ?
                 AND gateway_id IS NOT NULL AND (gateway_payment IS NULL OR gateway_payment = ?)',
                [$signal['ref'], $provider, $signal['cents'], $signal['payment']],
            )->fetch();
            if ($donation && $donation['state'] === 'paid') {
                $this->query("UPDATE bot_donations SET state = 'refunded', gateway_payment = ? WHERE store_id = {{store}} AND id = ?",
                    [$signal['payment'], $donation['id']]);
            }
        }

        return null;
    }

    private function recordPayment(string $provider, string $reference, string $gatewayId, ?string $payment, ?int $cents): void
    {
        if ($cents === null || $gatewayId === '') {
            return;
        }
        $updated = $this->query(
            "UPDATE bot_external_orders SET state = 'paid', paid_at = ?, gateway_payment = ?
             WHERE {{store}} = store_id AND reference = ? AND provider = ? AND gateway_id = ? AND cents = ? AND state IN ('pending', 'expired')",
            [time(), $payment, $reference, $provider, $gatewayId, $cents],
        )->rowCount();
        if ($updated) {
            $paidOrder = $this->gatewayOrder($provider, $gatewayId);
            if ($paidOrder && ! in_array($provider, ['test', 'promo'], true)) {
                \App\Services\Bot\Platform\RevenueLimitService::recordPaid(
                    $this->database->storeId ?? 0,
                    'external_orders',
                    $reference,
                    (int) $cents,
                    (string) ($paidOrder['currency'] ?? 'USD'),
                );
            }
            $this->finalizePaidOrder($paidOrder);

            return;
        }
        $this->query(
            "UPDATE bot_donations SET state = 'paid', paid_at = ?, gateway_payment = ?
             WHERE {{store}} = store_id AND reference = ? AND provider = ? AND gateway_id = ? AND amount = ? AND state IN ('pending', 'expired')",
            [time(), $payment, $reference, $provider, $gatewayId, $cents],
        );
    }

    private function finalizePaidOrder(?array $order): void
    {
        if ($order === null) {
            return;
        }
        if ($order['promo_id'] !== null) {
            $this->query('UPDATE bot_promo_codes SET uses = uses + 1 WHERE {{store}} = store_id AND id = ?', [$order['promo_id']]);
        }
        if ($order['gift_id'] !== null) {
            $this->query(
                "UPDATE bot_gifts SET state = 'active', source = ? WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                ["external:{$order['id']}", $order['gift_id']],
            );
        }
        if (ServiceNotifications::enabled()) {
            $this->notifyExternalPayment($order);
        }
    }

    private function notifyExternalPayment(?array $order): void
    {
        if ($order !== null) {
            ServiceNotifications::coursePaid(
                $order['store_id'], $order['id'], $order['course_id'], $order['provider'], $order['buyer_email'],
                $order['cents'], $order['currency'],
            );
        }
    }

    public function revoke(int $id): ?array
    {
        $order = $this->order($id);
        if (! $order || $order['state'] !== 'paid') {
            return null;
        }
        $this->query("UPDATE bot_external_orders SET state = 'revoked' WHERE {{store}} = store_id AND id = ?", [$id]);
        if ($order['gift_id'] !== null) {
            $this->query("UPDATE bot_gifts SET state = 'revoked' WHERE {{store}} = store_id AND id = ?", [$order['gift_id']]);
        }

        return $order;
    }
}
