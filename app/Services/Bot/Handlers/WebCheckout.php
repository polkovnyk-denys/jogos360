<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Http\Responses\CheckoutPage;
use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Payments\CheckoutError;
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
use App\Services\Bot\Payments\PaymentGateways;
use App\Services\Bot\Telegram\TelegramError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

trait WebCheckout
{
    public function websiteCheckout(Request $request, string $action): Response
    {
        if (! $this->checkout) {
            return response('', 404);
        }
        if ($action === 'telegram') {
            return $this->redirectToTelegram($request);
        }
        if ($action === 'webhook') {
            if (! $request->isMethod('POST')) {
                return response('', 405, ['Allow' => 'POST']);
            }
            try {
                $query = $request->query();
                $server = $request->server->all();
                $provider = is_string($query['provider'] ?? null) ? $query['provider'] : '';
                $signature = $request->header($provider === 'stripe' ? 'Stripe-Signature' : 'Crypto-Pay-API-Signature', '');
                $raw = $request->getContent();
                if (strlen($raw) > 262144) {
                    throw new CheckoutError('Недопустимый размер уведомления.', 413);
                }
                $reply = $this->handleExternalWebhook($provider, $raw, $signature, $server, $query);
                if ($provider === 'iyzico' && is_string($query['code'] ?? null)) {
                    parse_str($raw, $fields);
                    $order = $this->checkout->orderByCode($query['code']);
                    if ($order && $order['provider'] === 'iyzico' && ($fields['token'] ?? '') === $order['gateway_id']) {
                        return redirect()->away($this->checkout->link('status', ['code' => $query['code']]), 303);
                    }
                }

                return $reply === null ? response()->noContent()
                    : response($reply['ack'], 200, ['Content-Type' => $reply['type'].'; charset=utf-8']);
            } catch (CheckoutError $exception) {
                return response('', $exception->getCode());
            }
        }
        $code = $request->query('code');
        $code = is_string($code) ? $code : '';
        $order = $action === 'status' ? $this->checkout->orderByCode($code) : null;
        $donation = $action === 'donate_status' ? $this->checkout->donationByCode($code) : null;
        $requested = $request->query('lang');
        $locale = BotLocale::supports($requested)
            ? $requested
            : BotLocale::resolve($order['locale'] ?? $donation['locale'] ?? $this->setting('default_language', BotLocale::DEFAULT));
        if ($action === 'tochka_oauth') {
            $locale = BotLocale::DEFAULT;
        }

        try {
            return match ($action) {
                'course' => $this->renderCheckoutCourse($request, $locale),
                'product' => $this->renderCheckoutProduct($request, $locale),
                'status' => $this->renderExternalStatus($request, $code, $order, $locale),
                'donate' => $this->renderDonate($request, $locale),
                'donate_status' => $this->renderDonateStatus($request, $code, $donation, $locale),
                'doc' => $this->renderLegalDoc($request, $locale),
                'tochka_oauth' => $this->finishTochkaAuthorization($request),
                default => throw CheckoutError::buyer('page_not_found', 404),
            };
        } catch (CheckoutError $exception) {
            $titleKey = str_starts_with($action, 'donate') ? 'donate_title' : 'checkout_title';

            return CheckoutPage::render(BotLocale::text($locale, $titleKey), '<p>'.e($exception->buyerMessage($locale)).'</p>',
                status: $exception->getCode(), locale: $locale);
        }
    }

    private function finishTochkaAuthorization(Request $request): Response
    {
        if (! $request->isMethod('GET')) {
            throw new CheckoutError('Откройте ссылку настройки из бота.', 405);
        }
        $this->checkout->connectTochka(is_string($request->query('state') ?? null) ? $request->query('state') : '',
            is_string($request->query('code') ?? null) ? $request->query('code') : '');

        return CheckoutPage::render('Точка подключена', '<p>Вернитесь в веб-кассу проекта и установите цену курса в рублях.</p>');
    }

    public function handleCryptoBotWebhook(Request $request): Response
    {
        return $this->dispatchProviderPaymentWebhook(
            'crypto',
            $request->getContent(),
            (string) $request->header('Crypto-Pay-API-Signature', ''),
            function (array $system, string $raw, string $signature): ?array {
                $token = $this->unsealPaymentSystemToken($system);

                return $token !== null ? CryptoBotGateway::verify($raw, $signature, ['apiKey' => $token]) : null;
            },
            static fn (array $event): array => CryptoBotGateway::event($event),
            fn (array $signal): array => $this->applyVerifiedCryptoSignal($signal),
        );
    }

    public function handleCoinPaymentsWebhook(Request $request): Response
    {
        $raw = $request->getContent();
        $clientHeader = trim((string) $request->header('X-CoinPayments-Client', ''));
        $timestampHeader = trim((string) $request->header('X-CoinPayments-Timestamp', ''));
        $signatureHeader = trim((string) $request->header('X-CoinPayments-Signature', ''));
        $hasSignatureHeaders = $clientHeader !== '' || $timestampHeader !== '' || $signatureHeader !== '';
        $gatewayId = CoinPaymentsGateway::extractWebhookInvoiceId($raw);
        if ($gatewayId !== '') {
            $order = $this->row('SELECT * FROM {{read:coinpayments_orders}} WHERE gateway_id = ? LIMIT 1', [$gatewayId]);
            if ($order) {
                $system = ! empty($order['payment_system_id']) ? $this->paymentSystemById((int) $order['payment_system_id']) : null;
                $keys = $system && $system['provider'] === 'coinpayments' ? $this->unsealCoinPaymentsCredentials($system) : null;
                if ($keys === null) {
                    return response('', 403);
                }
                if ($hasSignatureHeaders && ! CoinPaymentsGateway::verifyWebhookSignature(
                    $raw,
                    $keys,
                    $clientHeader,
                    $timestampHeader,
                    $signatureHeader,
                    [$request->fullUrl(), $this->coinpaymentsWebhookUrl()],
                )) {
                    return response('', 403);
                }
                $signal = CoinPaymentsGateway::invoiceStatus($keys, $order, $this->paymentHttpRequest());
                if (is_array($signal) && $signal !== []) {
                    $result = $this->applyVerifiedCoinPaymentsSignal($signal);
                    if ($result['status'] === 'paid') {
                        $this->notifyBuyerPaymentReceived((int) $result['order']['user_id']);
                    }
                }

                return response('OK', 200);
            }
        }
        if ($this->checkout !== null) {
            try {
                $reply = $this->handleExternalWebhook('coinpayments', $raw, '', $request->server->all(), $request->query->all());

                return is_array($reply)
                    ? response($reply['ack'], 200)->header('Content-Type', $reply['type'])
                    : response('OK', 200);
            } catch (CheckoutError $exception) {
                $status = $exception->getCode();

                return response('', $status >= 400 && $status < 600 ? $status : 400);
            }
        }

        return response('OK', 200);
    }

    public function handleCryptomusWebhook(Request $request): Response
    {
        $raw = $request->getContent();
        $ids = CryptomusGateway::extractWebhookIdentifiers($raw);
        $order = null;
        if ($ids['uuid'] !== '') {
            $order = $this->row('SELECT * FROM {{read:cryptomus_orders}} WHERE gateway_id = ? LIMIT 1', [$ids['uuid']]);
        }
        if (! $order && $ids['order_id'] !== '') {
            $order = $this->row('SELECT * FROM {{read:cryptomus_orders}} WHERE reference = ? LIMIT 1', [$ids['order_id']]);
        }
        if (! $order) {
            return response('OK', 200);
        }
        $system = ! empty($order['payment_system_id']) ? $this->paymentSystemById((int) $order['payment_system_id']) : null;
        $keys = $system && $system['provider'] === 'cryptomus' ? $this->unsealCryptomusCredentials($system) : null;
        if ($keys === null) {
            return response('', 403);
        }
        if (! CryptomusGateway::verifyWebhookSignature($raw, $keys['secret'])) {
            \Illuminate\Support\Facades\Log::warning('Cryptomus webhook rejected: invalid signature', [
                'store_id' => $this->database->storeId ?? 0,
                'order_id' => (int) $order['id'],
            ]);

            return response('', 403);
        }
        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return response('', 400);
        }
        $signal = CryptomusGateway::normalizePayload($data, $order);
        if (is_array($signal)) {
            if (($signal['kind'] ?? '') === 'partial') {
                $this->query(
                    "UPDATE bot_cryptomus_orders SET provider_status = ?, paid_amount = COALESCE(?, paid_amount), paid_currency = COALESCE(?, paid_currency), network = COALESCE(?, network), tx_hash = COALESCE(?, tx_hash)
                     WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                    [
                        $signal['provider_status'] ?? 'wrong_amount',
                        $signal['paid_amount'] ?? null,
                        $signal['paid_currency'] ?? null,
                        $signal['network'] ?? null,
                        $signal['tx_hash'] ?? null,
                        (int) $order['id'],
                    ],
                );
            } else {
                $result = $this->applyVerifiedCryptomusSignal($signal);
                if (($result['status'] ?? '') === 'paid') {
                    if (! empty($signal['provider_status']) || ! empty($signal['network']) || ! empty($signal['tx_hash']) || ! empty($signal['paid_amount'])) {
                        $this->query(
                            'UPDATE bot_cryptomus_orders SET provider_status = COALESCE(?, provider_status), paid_amount = COALESCE(?, paid_amount), paid_currency = COALESCE(?, paid_currency), network = COALESCE(?, network), tx_hash = COALESCE(?, tx_hash)
                             WHERE {{store}} = store_id AND id = ?',
                            [
                                $signal['provider_status'] ?? null,
                                $signal['paid_amount'] ?? null,
                                $signal['paid_currency'] ?? null,
                                $signal['network'] ?? null,
                                $signal['tx_hash'] ?? null,
                                (int) $order['id'],
                            ],
                        );
                    }
                    $this->notifyBuyerPaymentReceived((int) $result['order']['user_id']);
                }
            }
        }

        return response('OK', 200);
    }

    public function handleStripeWebhook(Request $request): Response
    {
        return $this->dispatchProviderPaymentWebhook(
            'stripe',
            $request->getContent(),
            (string) $request->header('Stripe-Signature', ''),
            function (array $system, string $raw, string $signature): ?array {
                $keys = $this->unsealStripeCredentials($system);

                return $keys !== null ? StripeGateway::verify($raw, $signature, $keys) : null;
            },
            static fn (array $event): array => StripeGateway::event($event),
            fn (array $signal): array => $this->applyVerifiedStripeSignal($signal),
        );
    }

    public function handleWayForPayWebhook(Request $request): Response
    {
        return $this->dispatchProviderPaymentWebhook(
            'wayforpay',
            $request->getContent(),
            'body',
            function (array $system, string $raw): ?array {
                $keys = $this->unsealWayForPayCredentials($system);

                return $keys !== null ? WayForPayGateway::verifyServiceCallback($raw, $keys) : null;
            },
            static fn (array $event): array => WayForPayGateway::event($event),
            fn (array $signal): array => $this->applyVerifiedWayForPaySignal($signal),
            requireSignatureHeader: false,
            server: $request->server->all(),
            query: $request->query->all(),
        );
    }

    public function handlePayPalWebhook(Request $request): Response
    {
        $raw = $request->getContent();
        $gatewayId = PayPalGateway::extractWebhookOrderId($raw);
        if ($gatewayId !== '') {
            $order = $this->row('SELECT * FROM {{read:paypal_orders}} WHERE gateway_id = ? LIMIT 1', [$gatewayId]);
            if ($order) {
                $system = ! empty($order['payment_system_id']) ? $this->paymentSystemById((int) $order['payment_system_id']) : null;
                $keys = $system && $system['provider'] === 'paypal' ? $this->unsealPayPalCredentials($system) : null;
                $signal = $keys !== null ? PayPalGateway::orderStatus($keys, $order, $this->paymentHttpRequest()) : null;
                if (is_array($signal) && $signal !== []) {
                    $result = $this->applyVerifiedPayPalSignal($signal);
                    if ($result['status'] === 'paid') {
                        $this->notifyBuyerPaymentReceived((int) $result['order']['user_id']);
                    }
                }

                return response('OK', 200);
            }
        }
        if ($this->checkout !== null) {
            try {
                $reply = $this->handleExternalWebhook('paypal', $raw, '', $request->server->all(), $request->query->all());

                return is_array($reply)
                    ? response($reply['ack'], 200)->header('Content-Type', $reply['type'])
                    : response('OK', 200);
            } catch (CheckoutError $exception) {
                $status = $exception->getCode();

                return response('', $status >= 400 && $status < 600 ? $status : 400);
            }
        }

        return response('OK', 200);
    }

    public function handleFreedomPayKzWebhook(Request $request): Response
    {
        $server = $request->server->all();
        $query = $request->query->all();

        return $this->dispatchProviderPaymentWebhook(
            'freedompay_kz',
            $request->getContent(),
            'body',
            function (array $system, string $raw) use ($server, $query): ?array {
                $keys = $this->unsealFreedomPayKzCredentials($system);

                return $keys !== null ? FreedomPayGateway::verifyCallback($keys, $raw, $server, $query) : null;
            },
            static fn (array $event): array => FreedomPayGateway::event($event),
            fn (array $signal): array => $this->applyVerifiedFreedomPayKzSignal($signal),
            requireSignatureHeader: false,
            server: $server,
            query: $query,
        );
    }

    public function handleFreedomPayKgWebhook(Request $request): Response
    {
        $server = $request->server->all();
        $query = $request->query->all();

        return $this->dispatchProviderPaymentWebhook(
            'freedompay_kg',
            $request->getContent(),
            'body',
            function (array $system, string $raw) use ($server, $query): ?array {
                $keys = $this->unsealFreedomPayKgCredentials($system);

                return $keys !== null ? FreedomPayGateway::verifyCallback($keys, $raw, $server, $query) : null;
            },
            static fn (array $event): array => FreedomPayGateway::event($event),
            fn (array $signal): array => $this->applyVerifiedFreedomPayKgSignal($signal),
            requireSignatureHeader: false,
            server: $server,
            query: $query,
        );
    }

    public function handleFreedomPayUzWebhook(Request $request): Response
    {
        $server = $request->server->all();
        $query = $request->query->all();

        return $this->dispatchProviderPaymentWebhook(
            'freedompay_uz',
            $request->getContent(),
            'body',
            function (array $system, string $raw) use ($server, $query): ?array {
                $keys = $this->unsealFreedomPayUzCredentials($system);

                return $keys !== null ? FreedomPayGateway::verifyCallback($keys, $raw, $server, $query) : null;
            },
            static fn (array $event): array => FreedomPayGateway::event($event),
            fn (array $signal): array => $this->applyVerifiedFreedomPayUzSignal($signal),
            requireSignatureHeader: false,
            server: $server,
            query: $query,
        );
    }

    public function handleYooMoneyWebhook(Request $request): Response
    {
        return $this->dispatchProviderPaymentWebhook(
            'yoomoney',
            $request->getContent(),
            'body',
            function (array $system, string $raw): ?array {
                $keys = $this->unsealYooMoneyCredentials($system);

                return $keys !== null ? YooMoneyGateway::verifyCallback($keys, $raw) : null;
            },
            static fn (array $event): array => YooMoneyGateway::event($event),
            fn (array $signal): array => $this->applyVerifiedYooMoneySignal($signal),
            requireSignatureHeader: false,
            server: $request->server->all(),
            query: $request->query->all(),
        );
    }

    public function handleRobokassaKzWebhook(Request $request): Response
    {
        return $this->dispatchProviderPaymentWebhook(
            'robokassa_kz',
            $request->getContent(),
            'body',
            function (array $system, string $raw): ?array {
                $keys = $this->unsealRobokassaKzCredentials($system);

                return $keys !== null ? RobokassaGateway::verifyCallback($keys, $raw) : null;
            },
            static fn (array $event): array => RobokassaGateway::event('robokassa_kz', $event),
            fn (array $signal): array => $this->applyVerifiedRobokassaKzSignal($signal),
            requireSignatureHeader: false,
            server: $request->server->all(),
            query: $request->query->all(),
        );
    }

    private function dispatchProviderPaymentWebhook(
        string $provider,
        string $raw,
        string $signature,
        Closure $verifySystem,
        Closure $extractSignal,
        Closure $applySignal,
        bool $requireSignatureHeader = true,
        array $server = [],
        array $query = [],
    ): Response {
        if ($requireSignatureHeader && $signature === '') {
            return response('', 400);
        }

        $verified = null;
        foreach ($this->query('SELECT * FROM {{read:payment_systems}} WHERE provider = ?', [$provider])->fetchAll() as $system) {
            try {
                $verified = $verifySystem($system, $raw, $signature);
                if ($verified !== null) {
                    break;
                }
            } catch (CheckoutError) {
            }
        }

        if ($verified === null) {
            try {
                $reply = $this->handleExternalWebhook($provider, $raw, $signature, $server, $query);

                return is_array($reply)
                    ? response($reply['ack'], 200)->header('Content-Type', $reply['type'])
                    : response('OK', 200);
            } catch (CheckoutError $exception) {
                $status = $exception->getCode();

                return response($exception->getMessage(), $status >= 400 && $status < 600 ? $status : 400);
            }
        }

        $event = is_array($verified['event'] ?? null) && array_key_exists('ack', $verified) ? $verified['event'] : $verified;
        $ackBody = is_string($verified['ack'] ?? null) ? $verified['ack'] : 'OK';
        $ackType = is_string($verified['type'] ?? null) ? $verified['type'] : 'text/plain';

        $signal = $extractSignal($event);
        if ($signal !== []) {
            $result = $applySignal($signal);
            if ($result['status'] === 'paid') {
                $this->notifyBuyerPaymentReceived((int) $result['order']['user_id']);
            } elseif ($result['status'] === 'missing' && $this->checkout !== null) {
                try {
                    $reply = $this->handleExternalWebhook($provider, $raw, $signature, $server, $query);
                    if (is_array($reply)) {
                        return response($reply['ack'], 200)->header('Content-Type', $reply['type']);
                    }
                } catch (CheckoutError) {
                }
            }
        }

        return response($ackBody, 200)->header('Content-Type', $ackType);
    }

    public function handleExternalWebhook(string $provider, string $raw, string $signature, array $server = [], array $query = []): ?array
    {
        if (! $this->checkout) {
            throw new CheckoutError('Веб-касса недоступна.', 404);
        }
        if (isset(PaymentGateways::NAMES[$provider])) {
            $signal = $this->checkout->prepareAdditionalCallback($provider, $raw, $server, $query);
            $this->transaction(fn () => $this->checkout->confirmAdditionalPayment($provider, $signal));

            return ['ack' => $signal['ack'] ?? '', 'type' => $signal['type'] ?? 'text/plain'];
        }
        $event = $this->checkout->verifyWebhook($provider, $raw, $signature);
        if (in_array($provider, ['crypto', 'stripe'], true)) {
            $signal = $provider === 'stripe' ? StripeGateway::event($event) : CryptoBotGateway::event($event);
            $result = $signal !== []
                ? ($provider === 'stripe' ? $this->applyVerifiedStripeSignal($signal) : $this->applyVerifiedCryptoSignal($signal))
                : ['status' => 'missing'];
            if ($result['status'] === 'paid') {
                $this->notifyBuyerPaymentReceived((int) $result['order']['user_id']);

                return null;
            }
            if ($result['status'] !== 'missing') {
                return null;
            }
        }
        $this->transaction(function () use ($provider, $event): void {
            $refund = $this->checkout->applyWebhook($provider, $event);
            if ($refund) {
                $this->revokeExternalAccess($refund, true);
            }
        });

        return null;
    }

    private function checkoutEmailKey(int $product, int $tariff, string $token): string
    {
        return "checkout-email:{$this->database->storeId}:{$product}:{$tariff}:{$token}";
    }

    private function renderCheckoutProduct(Request $request, string $locale): Response
    {
        $productId = filter_var($request->query('product') ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $tariffId = filter_var($request->query('tariff') ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $offer = ($productId === false || $tariffId === false) ? null : $this->checkout->productOffer($productId, $tariffId);
        $providers = $offer ? $this->checkout->availableForTariff($tariffId, $offer['currency'], (int) $offer['effective_amount']) : [];
        if (! $offer || ! $providers) {
            throw CheckoutError::buyer('course_unavailable', 404);
        }

        $description = (string) ($offer['description'] ?? '');
        if (! empty($offer['resource_titles'])) {
            $list = implode("\n", array_map(static fn (string $title): string => '• '.$title, $offer['resource_titles']));
            $description = trim($description !== '' ? "{$description}\n\n{$list}" : $list);
        }

        return $this->renderCheckoutOffer(
            $request,
            $locale,
            'product',
            ['product' => $productId, 'tariff' => $tariffId],
            [
                'id' => $productId,
                'title' => $offer['title'].' · '.$offer['tariff_title'],
                'description' => $description,
                'days' => (int) $offer['effective_days'],
            ],
            $providers,
            $this->checkout->hasActiveProductPromos($productId, $tariffId),
            fn (string $code): ?array => $this->checkout->findPromo($code, 0, $productId, $tariffId),
            fn (string $provider, int $cents, array $buyer, ?string $promoCode, bool $isGift): array => $this->checkout->createTariffOrder(
                $productId, $tariffId, $provider, $cents, $buyer, $locale, $promoCode, $isGift,
            ),
        );
    }

    private function renderCheckoutCourse(Request $request, string $locale): Response
    {
        $id = filter_var($request->query('course') ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $course = $id === false ? null : $this->checkout->offer($id);
        $providers = $course ? $this->checkout->available($id) : [];
        if (! $course || ! $providers) {
            throw CheckoutError::buyer('course_unavailable', 404);
        }

        return $this->renderCheckoutOffer(
            $request,
            $locale,
            'course',
            ['course' => $id],
            $course,
            $providers,
            $this->checkout->hasActivePromos($id),
            fn (string $code): ?array => $this->checkout->findPromo($code, $id),
            fn (string $provider, int $cents, array $buyer, ?string $promoCode, bool $isGift): array => $this->checkout->createOrder(
                $id, $provider, $cents, $buyer, $locale, $promoCode, $isGift,
            ),
        );
    }

    private function renderCheckoutOffer(
        Request $request,
        string $locale,
        string $action,
        array $actionParams,
        array $offer,
        array $providers,
        bool $hasPromos,
        callable $findPromo,
        callable $createOrder,
    ): Response {
        $input = $request->request->all();
        $mode = $action === 'product'
            ? OrderEmailMode::resolve($this->database, $actionParams['product'])
            : (ServiceNotifications::enabled() ? OrderEmailMode::Required : OrderEmailMode::Disabled);
        $emailKey = null;
        $token = $request->query('email_ref');
        if ($action === 'product' && $mode !== OrderEmailMode::Disabled && is_string($token) && preg_match('/^[a-f0-9]{32}$/D', $token)) {
            $key = $this->checkoutEmailKey($actionParams['product'], $actionParams['tariff'], $token);
            $address = Cache::get($key);
            if ($address !== null && ($address !== '' || $mode === OrderEmailMode::Optional)) {
                $emailKey = $key;
                $actionParams['email_ref'] = $token;
                $input['email'] ??= $address;
            }
        }
        $isGift = ($request->query('gift') === '1' || ($input['gift'] ?? '') === '1') && $this->giftsEnabled();
        $promoRaw = trim((string) ($input['promo'] ?? $request->query('promo') ?? ''));
        $promo = $promoRaw !== '' ? $findPromo($promoRaw) : null;
        $promoError = $promoRaw !== '' && $promo === null;

        if ($request->isMethod('POST') && ($input['promo_action'] ?? '') === 'apply') {
            $params = [...$actionParams, 'lang' => $locale];
            if ($isGift) {
                $params['gift'] = 1;
            }
            if ($promoRaw !== '') {
                $params['promo'] = $promoRaw;
            }

            return redirect()->away($this->checkout->link($action, $params), 303);
        }

        $effectiveProviders = $providers;
        if ($promo !== null) {
            $percent = (int) $promo['percent'];
            $effectiveProviders = [];
            foreach ($providers as $name => $option) {
                if (isset(PaymentGateways::CATALOG[$name])) {
                    continue;
                }
                if ($name === 'test') {
                    $effectiveProviders[$name] = $option;
                    continue;
                }
                $cents = CheckoutService::discountedProviderPrice($option['currency'], $option['cents'], $percent);
                if ($cents > 0) {
                    $effectiveProviders[$name] = ['currency' => $option['currency'], 'cents' => $cents];
                }
            }
            if ($percent === 100) {
                $effectiveProviders = ['promo' => ['currency' => 'PROMO', 'cents' => 0]] + $effectiveProviders;
            }
        }

        $legal = $this->configuredLegalSlots($locale);
        $terms = $this->setting('terms', $this->terms);
        $offerSlot = $legal['public_offer'] ?? null;
        $effectiveTerms = $offerSlot !== null
            ? (($offerSlot['url'] ?? '') !== '' ? $offerSlot['url'] : $this->checkout->link('doc', ['slot' => 'public_offer', 'lang' => $locale]))
            : $terms;
        if ($request->isMethod('POST')) {
            if ($effectiveTerms !== '' && ($input['agree'] ?? null) !== '1') {
                throw CheckoutError::buyer('confirm_terms', 400);
            }
            $provider = is_string($input['provider'] ?? null) ? $input['provider'] : '';
            $currency = CheckoutService::currency($provider);
            $minCents = in_array($provider, ['test', 'promo'], true) ? 0 : 1;
            $cents = filter_var($input['prices'][$currency] ?? $input['cents'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => $minCents]]);
            if ($cents === false) {
                throw CheckoutError::buyer('retry_checkout', 400);
            }
            if (! isset($effectiveProviders[$provider]) || $effectiveProviders[$provider]['cents'] !== $cents) {
                throw CheckoutError::buyer('offer_changed', 409);
            }
            $fields = PaymentGateways::BUYER_FIELDS[$provider] ?? [];
            if ($emailKey !== null && $address !== '' && strlen($address) <= PaymentGateways::BUYER_EMAIL_MAX_LENGTH) {
                $fields = array_diff($fields, ['email']);
            }
            if ($fields !== [] && ($input['buyer_step'] ?? '') !== '1') {
                return $this->renderBuyerDetails(
                    (int) ($offer['id'] ?? 0), $provider, $cents, $emailKey === null ? ServiceNotifications::email($input['email'] ?? null) : null,
                    $locale, $promo['code'] ?? null, $isGift, $action, $actionParams, $fields,
                );
            }
            $buyer = PaymentGateways::buyerDetails($provider, $input) + ['ip' => $request->ip(), 'email' => $input['email'] ?? null];
            $order = $createOrder($provider, $cents, $buyer, $promo['code'] ?? null, $isGift);
            if ($emailKey !== null) {
                Cache::forget($emailKey);
            }

            return $this->renderPayment($provider, $order, $locale);
        }

        $text = fn (string $key, array $replace = []) => e(BotLocale::text($locale, $key, $replace));
        $description = nl2br(e($offer['description']));
        $term = e(BotLocale::duration($locale, $offer['days']));
        $linkParams = [...$actionParams, 'lang' => $locale];
        if ($isGift) {
            $linkParams['gift'] = 1;
        }
        $formUrl = e($this->checkout->link($action, $linkParams));
        $title = $isGift ? BotLocale::text($locale, 'gift_checkout_title', ['title' => $offer['title']]) : $offer['title'];
        $content = "<p>{$description}</p><dl><dt>{$text('access')}</dt><dd>{$term}</dd></dl>";
        $commentSlot = $this->botMessageSlot($locale, 'stars_offer');
        if ($commentSlot && ($commentSlot['body'] ?? '') !== '') {
            $content .= '<p>'.nl2br(e($commentSlot['body'])).'</p>';
        }
        if ($this->giftsEnabled() && ! $isGift) {
            $giftUrl = e($this->checkout->link($action, [...$actionParams, 'gift' => 1, 'lang' => $locale]));
            $content .= "<p><a href='{$giftUrl}'>{$text('gift_button')}</a></p>";
        }
        if ($promo !== null) {
            $content .= '<p><strong>'.$text('promo_applied', ['code' => $promo['code'], 'percent' => $promo['percent']]).'</strong></p>';
        } elseif ($promoError) {
            $content .= "<p><em>{$text('promo_invalid')}</em></p>";
        }
        if ($hasPromos) {
            $content .= "<form method='post' action='{$formUrl}' class='terms'><label>{$text('promo_label')} "
                ."<input name='promo' type='text' maxlength='32' value='".e($promoRaw)."'></label> "
                ."<button type='submit' name='promo_action' value='apply'>{$text('apply_promo')}</button></form>";
        }

        $content .= "<form method='post' action='{$formUrl}'>";
        if ($promo !== null) {
            $content .= "<input type='hidden' name='promo' value='".e($promo['code'])."'>";
        }
        if ($isGift) {
            $content .= "<input type='hidden' name='gift' value='1'>";
        }
        if ($mode !== OrderEmailMode::Disabled && $emailKey === null) {
            $required = $mode === OrderEmailMode::Required ? ' required' : '';
            $emailSlot = $this->botMessageSlot($locale, 'order_email');
            $emailLabel = ($emailSlot['body'] ?? '') !== '' ? e($emailSlot['body']) : $text('checkout_email');
            $content .= "<label class='terms'>{$emailLabel} <input name='email' type='email' autocomplete='email' maxlength='254'{$required}></label>";
        }
        $prices = array_column($effectiveProviders, 'cents', 'currency');
        foreach ($prices as $currency => $cents) {
            $content .= "<input type='hidden' name='prices[{$currency}]' value='{$cents}'>";
        }
        if ($effectiveTerms !== '') {
            $termsLink = "<a href='".e($effectiveTerms)."' target='_blank' rel='noopener'>{$text('purchase_terms')}</a>";
            $agreement = str_replace(':terms', $termsLink, $text('agree_to_terms'));
            $content .= "<label class='terms'><input type='checkbox' name='agree' value='1' required> {$agreement}</label>";
        }
        $extraLegal = array_filter($legal, static fn (string $slot): bool => $slot !== 'public_offer', ARRAY_FILTER_USE_KEY);
        if ($extraLegal !== []) {
            $links = [];
            foreach ($extraLegal as $slot => $row) {
                $href = ($row['url'] ?? '') !== '' ? $row['url'] : $this->checkout->link('doc', ['slot' => $slot, 'lang' => $locale]);
                $links[] = "<a href='".e($href)."' target='_blank' rel='noopener'>".e(self::BOT_MESSAGE_SLOTS[$slot]).'</a>';
            }
            $content .= '<p>'.implode(' · ', $links).'</p>';
        }
        $content .= '<div class="actions">';
        foreach ($effectiveProviders as $provider => $option) {
            $label = in_array($provider, ['test', 'promo'], true)
                ? $this->paymentMethodName($provider, $locale)
                : $this->paymentMethodName($provider, $locale).' · '.CheckoutService::textAmount($option['cents']).' '.$option['currency'];
            $content .= "<button type='submit' name='provider' value='{$provider}'>".e($label)."</button>";
        }

        return CheckoutPage::render($title, $content.'</div></form>', locale: $locale,
            languages: $this->checkoutLanguages($action, $isGift ? [...$actionParams, 'gift' => 1] : $actionParams));
    }

    private function renderPayment(string $provider, array $order, string $locale): Response
    {
        if (in_array($provider, ['manual', 'test', 'promo'], true)) {
            return redirect()->away($order['statusUrl'], 303);
        }
        $text = fn (string $key, array $replace = []) => e(BotLocale::text($locale, $key, $replace));
        $checkout = e($order['payUrl']);
        $status = e($order['statusUrl']);
        if ($order['embed']) {
            return CheckoutPage::render(BotLocale::text($locale, 'paytr_checkout'),
                "<iframe src='{$checkout}' title='{$text('paytr_form')}' style='width:100%;min-height:55rem;border:0'></iframe>"
                ."<p><a href='{$status}'>{$text('order_status')}</a></p>", allowPaytrFrame: true, locale: $locale);
        }
        $form = $order['fields'] !== [];
        $payment = $form ? "<form method='post' action='{$checkout}'>"
            : "<a class='primary' href='{$checkout}'>{$text('go_to_payment')}</a>";
        if ($form) {
            foreach ($order['fields'] as $key => $value) {
                $payment .= "<input type='hidden' name='".e($key)."' value='".e((string) $value)."'>";
            }
            $payment .= "<button type='submit'>{$text('go_to_payment')}</button></form>";
        }
        $message = $text('payment_instructions', ['method' => $this->paymentMethodName($provider, $locale)]);

        return CheckoutPage::render(BotLocale::text($locale, 'invoice_ready'), "<p>{$message}</p>"
            ."<div class='actions'>{$payment}<a href='{$status}'>{$text('order_status')}</a></div>", $form ? $order['payUrl'] : null, locale: $locale);
    }

    private function paymentMethodName(string $provider, string $locale): string
    {
        return match ($provider) {
            'manual' => BotLocale::text($locale, 'manual_payment'),
            'test' => BotLocale::text($locale, 'test_payment'),
            'promo' => BotLocale::text($locale, 'promo_free_checkout'),
            default => CheckoutService::PROVIDERS[$provider],
        };
    }

    private function renderBuyerDetails(
        int $course,
        string $provider,
        int $cents,
        ?string $email,
        string $locale,
        ?string $promoCode = null,
        bool $isGift = false,
        string $action = 'course',
        array $actionParams = [],
        ?array $fields = null,
    ): Response {
        $text = fn (string $key) => e(BotLocale::text($locale, $key));
        $params = match ($action) {
            'donate' => ['lang' => $locale],
            'product' => [...$actionParams, 'lang' => $locale],
            default => ['course' => $course, 'lang' => $locale],
        };
        if ($isGift) {
            $params['gift'] = 1;
        }
        $url = e($this->checkout->link($action, $params));
        $content = "<p>{$text('buyer_details_intro')}</p><form method='post' action='{$url}'>"
            ."<input type='hidden' name='provider' value='{$provider}'><input type='hidden' name='cents' value='{$cents}'>"
            ."<input type='hidden' name='agree' value='1'><input type='hidden' name='buyer_step' value='1'>";
        if ($action === 'donate') {
            $content .= "<input type='hidden' name='amount' value='".e(CheckoutService::textAmount($cents))."'>";
        }
        if ($promoCode !== null) {
            $content .= "<input type='hidden' name='promo' value='".e($promoCode)."'>";
        }
        if ($isGift) {
            $content .= "<input type='hidden' name='gift' value='1'>";
        }
        foreach ($fields ?? PaymentGateways::BUYER_FIELDS[$provider] as $field) {
            $type = match ($field) {
                'email' => 'email', 'phone' => 'tel', default => 'text'
            };
            $label = $text('field_'.$field);
            $value = $field === 'email' && $email !== null ? " value='".e($email)."'" : '';
            $content .= "<label class='terms'>{$label} <input name='{$field}' type='{$type}'{$value} required maxlength='180'></label>";
        }

        return CheckoutPage::render(BotLocale::text($locale, 'buyer_details'), $content."<div class='actions'><button type='submit'>{$text('continue')}</button></div></form>",
            locale: $locale);
    }

    private function renderExternalStatus(Request $request, string $code, ?array $order, string $locale): Response
    {
        $input = $request->request->all();
        if (! $order || $order['gateway_id'] === null) {
            throw CheckoutError::buyer('order_not_found', 404);
        }
        $statusUrl = $this->checkout->link('status', ['code' => $code, 'lang' => $locale]);
        if ($request->isMethod('POST')) {
            if ($order['provider'] !== 'manual' || ! is_string($input['transfer_reference'] ?? null)) {
                throw CheckoutError::buyer('payment_data_invalid', 400);
            }
            $this->checkout->submitTransferProof($order['id'], trim($input['transfer_reference']));

            return redirect()->away($statusUrl, 303);
        }
        if (in_array($order['provider'], ['paypal', 'tochka'], true) && $order['state'] === 'pending') {
            $signal = $this->checkout->providerStatus($order);
            $this->transaction(fn () => $this->checkout->confirmAdditionalPayment($order['provider'], $signal));
            $order = $this->checkout->order($order['id']);
        }
        $text = fn (string $key, array $replace = []) => e(BotLocale::text($locale, $key, $replace));
        $title = BotLocale::text($locale, 'order_title', ['id' => $order['id']]);
        $name = e($order['course_title']);
        $content = "<p>{$name}</p>";
        $state = $order['state'];
        if ($state === 'pending' && in_array($order['provider'], ['crypto', 'stripe'], true)
            && time() - $order['created_at'] > ($order['provider'] === 'crypto' ? 3600 : BotConfig::DAY)) {
            $state = 'expired';
        }
        if ($state === 'paid') {
            try {
                $me = ($this->api)('getMe');
            } catch (TelegramError) {
                throw CheckoutError::buyer('claim_unavailable', 503);
            }
            $username = $me['username'] ?? '';
            if (! preg_match('/^[A-Za-z0-9_]{4,32}$/D', $username)) {
                throw CheckoutError::buyer('claim_unavailable', 503);
            }
            if ($order['gift_id'] !== null && ($order['gift_token'] ?? '') !== '') {
                $link = e($this->telegramStartLink($username, "gift_{$order['gift_token']}"));
                $content .= "<p>{$text('gift_ready')}</p><p><code>{$link}</code></p><div class='actions'><a class='primary' href='{$link}'>{$text('gift_open_link')}</a></div>";
            } else {
                $link = e($this->telegramStartLink($username, "claim_{$code}"));
                $paidSlot = $this->isSlotEnabled('payment_received') ? $this->botMessageSlot($locale, 'payment_received') : null;
                $paidInfo = ($paidSlot['body'] ?? '') !== '' ? e($paidSlot['body']).' ' : '';
                $content .= "<p>{$paidInfo}{$text('claim_instructions')}</p><div class='actions'><a class='primary' href='{$link}'>{$text('claim_course')}</a></div>";
            }
        } elseif ($state === 'pending') {
            $refresh = e($statusUrl);
            if ($order['provider'] === 'manual' && $order['transfer_reference'] === null) {
                $instructions = e($order['manual_instructions'] ?? '');
                $amount = CheckoutService::textAmount($order['cents']).' '.$order['currency'];
                $transfer = $text('transfer_amount', ['amount' => $amount]);
                $content .= "<p>{$transfer} {$instructions}</p><form method='post' action='{$refresh}'>"
                    ."<label>{$text('transfer_number')} <input name='transfer_reference' required minlength='6' maxlength='120'></label>"
                    ."<div class='actions'><button type='submit'>{$text('submit_transfer')}</button></div></form>";
            } else {
                $message = $text($order['provider'] === 'manual' ? 'transfer_pending' : 'payment_pending');
                $content .= "<p>{$message}</p><div class='actions'><a href='{$refresh}'>{$text('check_status')}</a></div>";
            }
        } else {
            $state = in_array($state, ['refunded', 'revoked', 'expired', 'rejected'], true) ? $state : 'pending';
            $content .= "<p>{$text('order_state_'.$state)}</p>";
        }

        return CheckoutPage::render($title, $content, locale: $locale, languages: $this->checkoutLanguages('status', ['code' => $code]));
    }

    private function renderDonate(Request $request, string $locale): Response
    {
        if (! $this->donationsEnabled()) {
            throw CheckoutError::buyer('page_not_found', 404);
        }
        $providers = $this->checkout->donationProviders();
        if ($providers === []) {
            throw CheckoutError::buyer('method_unavailable', 404);
        }
        $input = $request->request->all();
        $legal = $this->configuredLegalSlots($locale);
        $terms = $this->setting('terms', $this->terms);
        $offerSlot = $legal['public_offer'] ?? null;
        $effectiveTerms = $offerSlot !== null
            ? (($offerSlot['url'] ?? '') !== '' ? $offerSlot['url'] : $this->checkout->link('doc', ['slot' => 'public_offer', 'lang' => $locale]))
            : $terms;
        if ($request->isMethod('POST')) {
            if ($effectiveTerms !== '' && ($input['agree'] ?? null) !== '1') {
                throw CheckoutError::buyer('confirm_terms', 400);
            }
            $provider = is_string($input['provider'] ?? null) ? $input['provider'] : '';
            if (! isset($providers[$provider])) {
                throw CheckoutError::buyer('method_unavailable', 409);
            }
            $currency = $providers[$provider]['currency'];
            $cents = $provider === 'test' ? 0 : CheckoutService::cents((string) ($input['amount'] ?? ''));
            if ($cents === null || ($provider !== 'test' && $cents < ($currency === 'USD' ? 50 : 1))) {
                throw CheckoutError::buyer('retry_checkout', 400);
            }
            if (isset(PaymentGateways::BUYER_FIELDS[$provider]) && ($input['buyer_step'] ?? '') !== '1') {
                return $this->renderBuyerDetails(0, $provider, $cents, ServiceNotifications::email($input['email'] ?? null), $locale, action: 'donate');
            }
            $buyer = PaymentGateways::buyerDetails($provider, $input) + ['ip' => $request->ip(), 'email' => $input['email'] ?? null];
            $donation = $this->checkout->createDonation($provider, $cents, $buyer, $locale, BotLocale::text($locale, 'donate_title'));

            return $this->renderPayment($provider, $donation, $locale);
        }

        $text = fn (string $key) => e(BotLocale::text($locale, $key));
        $formUrl = e($this->checkout->link('donate', ['lang' => $locale]));
        $content = "<p>{$text('donate_intro')}</p><form method='post' action='{$formUrl}'>"
            ."<label class='terms'>{$text('donate_amount_label')} <input name='amount' type='text' value='10.00' required></label>";
        if (ServiceNotifications::enabled()) {
            $content .= "<label class='terms'>{$text('checkout_email')} <input name='email' type='email' autocomplete='email' maxlength='254' required></label>";
        }
        if ($terms !== '') {
            $termsLink = "<a href='".e($terms)."' target='_blank' rel='noopener'>{$text('purchase_terms')}</a>";
            $agreement = str_replace(':terms', $termsLink, $text('agree_to_terms'));
            $content .= "<label class='terms'><input type='checkbox' name='agree' value='1' required> {$agreement}</label>";
        }
        $content .= '<div class="actions">';
        foreach ($providers as $provider => $info) {
            $label = $provider === 'test'
                ? $this->paymentMethodName($provider, $locale)
                : $this->paymentMethodName($provider, $locale).' · '.$info['currency'];
            $content .= "<button type='submit' name='provider' value='{$provider}'>".e($label)."</button>";
        }

        return CheckoutPage::render(BotLocale::text($locale, 'donate_title'), $content.'</div></form>', locale: $locale,
            languages: $this->checkoutLanguages('donate', []));
    }

    private function renderDonateStatus(Request $request, string $code, ?array $donation, string $locale): Response
    {
        if (! $donation || $donation['gateway_id'] === null) {
            throw CheckoutError::buyer('order_not_found', 404);
        }
        $statusUrl = $this->checkout->link('donate_status', ['code' => $code, 'lang' => $locale]);
        if ($request->isMethod('POST')) {
            $ref = $request->request->get('transfer_reference');
            if ($donation['provider'] !== 'manual' || ! is_string($ref)) {
                throw CheckoutError::buyer('payment_data_invalid', 400);
            }
            $this->checkout->submitDonationTransferProof((int) $donation['id'], trim($ref));

            return redirect()->away($statusUrl, 303);
        }
        if (in_array($donation['provider'], ['paypal', 'tochka'], true) && $donation['state'] === 'pending') {
            $signal = $this->checkout->providerStatus($donation);
            $this->transaction(fn () => $this->checkout->confirmAdditionalPayment($donation['provider'], $signal));
            $donation = $this->checkout->donation((int) $donation['id']);
        }
        $text = fn (string $key, array $replace = []) => e(BotLocale::text($locale, $key, $replace));
        $title = BotLocale::text($locale, 'donate_title');
        $state = $donation['state'];
        if ($state === 'paid') {
            $content = '<p>'.nl2br($text('donate_thanks')).'</p>';
        } elseif ($state === 'pending') {
            $refresh = e($statusUrl);
            if ($donation['provider'] === 'manual' && $donation['transfer_reference'] === null) {
                $amount = CheckoutService::textAmount((int) $donation['amount']).' '.$donation['currency'];
                $instructions = e($donation['manual_instructions'] ?? '');
                $content = "<p>{$text('transfer_amount', ['amount' => $amount])} {$instructions}</p><form method='post' action='{$refresh}'>"
                    ."<label>{$text('transfer_number')} <input name='transfer_reference' required minlength='6' maxlength='120'></label>"
                    ."<div class='actions'><button type='submit'>{$text('submit_transfer')}</button></div></form>";
            } else {
                $content = "<p>{$text('payment_pending')}</p><div class='actions'><a href='{$refresh}'>{$text('check_status')}</a></div>";
            }
        } else {
            $state = in_array($state, ['refunded', 'revoked', 'expired', 'rejected'], true) ? $state : 'pending';
            $content = "<p>{$text('order_state_'.$state)}</p>";
        }

        return CheckoutPage::render($title, $content, locale: $locale, languages: $this->checkoutLanguages('donate_status', ['code' => $code]));
    }

    private function renderLegalDoc(Request $request, string $locale): Response
    {
        $slot = (string) ($request->query('slot') ?? '');
        if (! in_array($slot, self::LEGAL_SLOTS, true)) {
            throw CheckoutError::buyer('page_not_found', 404);
        }
        $row = $this->botMessageSlot($locale, $slot) ?? $this->botMessageSlot($this->sellingLocale(), $slot);
        if (! $row || (($row['body'] ?? '') === '' && ($row['media_kind'] ?? '') === '' && ($row['url'] ?? '') === '')) {
            throw CheckoutError::buyer('page_not_found', 404);
        }
        $title = self::BOT_MESSAGE_SLOTS[$slot];
        $content = ($row['body'] ?? '') !== '' ? '<p>'.nl2br(e($row['body'])).'</p>' : '';
        if (($row['url'] ?? '') !== '') {
            $url = e($row['url']);
            $content .= "<div class='actions'><a class='primary' href='{$url}' target='_blank' rel='noopener'>".e(BotLocale::text($locale, 'open_link')).'</a></div>';
        } elseif (($row['media_kind'] ?? '') !== '') {
            try {
                $username = ($this->api)('getMe')['username'] ?? '';
                if (preg_match('/^[A-Za-z0-9_]{4,32}$/D', $username)) {
                    $link = e($this->telegramStartLink($username, "doc_{$slot}"));
                    $content .= "<div class='actions'><a class='primary' href='{$link}'>".e(BotLocale::text($locale, 'open_link')).'</a></div>';
                }
            } catch (TelegramError) {
            }
        }

        return CheckoutPage::render($title, $content ?: '<p>'.e($title).'</p>', locale: $locale);
    }

    private function checkoutLanguages(string $action, array $params): array
    {
        $options = [];
        foreach (BotLocale::NAMES as $locale => $name) {
            $options[$locale] = ['name' => $name, 'url' => $this->checkout->link($action, $params + ['lang' => $locale])];
        }

        return $options;
    }
}
