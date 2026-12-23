<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Persistence\StoreDatabase;
use App\Services\Bot\Persistence\LegacyImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use Tests\TestCase;

final class BotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bot.bot_token' => '123:example_key',
            'bot.webhook_secret' => 'telegram-webhook-test-secret',
            'bot.project_key' => str_repeat('ab', 32),
            'bot.api_token' => str_repeat('cd', 32),
            'bot.terms_url' => 'https://bot.test/terms',
            'bot.support' => 'support_contact',
            'bot.admins' => '17',
            'app.url' => 'https://bot.test',
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => 123, 'username' => 'bot_example']])]);
    }

    public function test_store_api_uses_token_and_keeps_identical_course_ids_isolated(): void
    {
        DB::table('bot_stores')->insert(['id' => 88]);
        $this->course(0, 1, 'Main course');
        $this->course(88, 1, 'Another store');

        $this->getJson('/api/bot/stores/88/courses')->assertUnauthorized();
        $header = ['Authorization' => 'Bearer '.config('bot.api_token')];
        $this->getJson('/api/bot/stores/88/courses', $header)->assertOk()
            ->assertJsonPath('data.0.title', 'Another store')->assertJsonMissing(['title' => 'Main course']);
        $this->getJson('/api/bot/stores/0/courses', $header)->assertOk()
            ->assertJsonPath('data.0.title', 'Main course')->assertJsonMissing(['title' => 'Another store']);
        $this->getJson('/api/bot/stores/99/courses', $header)->assertNotFound();
    }

    public function test_telegram_uses_webhook_secret_and_records_customer_once(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $start = $this->message(41, '/start', 1);
        $this->postJson('/api/bot/telegram', $start)->assertForbidden();
        $this->postJson('/api/bot/telegram', $start, $headers)->assertNoContent();
        $this->postJson('/bot.php', $start, $headers)->assertNoContent();
        $this->postJson('/api/bot/telegram', $this->telegramCallback(41, 'set_language:ru', 2), $headers)->assertNoContent();

        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 0, 'user_id' => 41, 'lang' => 'ru']);
        $this->assertDatabaseCount('bot_processed_updates', 2);
    }

    public function test_manual_checkout_review_and_claim_preserve_order_and_course_access(): void
    {
        $this->course(0, 1);
        $checkout = new CheckoutService(StoreDatabase::store(0), ...BotConfig::checkout('main'));
        $checkout->setPrice(1, 12500, 'RUB');
        $checkout->saveProvider('manual', 'Банковские реквизиты', '');
        $params = '/api/bot/checkout?checkout=course&store=main&course=1';
        $this->get($params)->assertOk()->assertSee('125.00 RUB');
        $page = $this->post($params, ['provider' => 'manual', 'agree' => '1', 'prices' => ['RUB' => '12500']])->assertStatus(303);
        $location = $page->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->get($location)->assertOk()->assertSee('Банковские реквизиты');
        $this->post($location, ['transfer_reference' => 'ORDER-A012'])->assertStatus(303);
        $this->get($location)->assertOk()->assertSee('Ждём проверки перевода автором.');

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $this->postJson('/api/bot/telegram', $this->telegramCallback(17, 'ext_manual_paid:1', 24), $headers)->assertNoContent();
        $this->get($location)->assertOk()->assertSee('?start=claim_'.$query['code']);
        $this->postJson('/api/bot/telegram', $this->message(41, '/start claim_'.$query['code'], 25), $headers)->assertNoContent();
        $this->postJson('/api/bot/telegram', $this->telegramCallback(41, 'set_language:ru', 26), $headers)->assertNoContent();
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => 0, 'user_id' => 41, 'course_id' => 1, 'source' => 'external:1']);
    }

    public function test_buyers_can_select_all_languages_and_open_localized_stars_offers(): void
    {
        $this->course(0, 1);
        $this->enableStarsPaymentSystem(0);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $push($this->message(40, '/start', 1));
        $keyboard = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->last()[0]['reply_markup']['inline_keyboard'];
        $this->assertSame(
            array_map(fn (string $code) => 'set_language:'.$code, array_keys(BotLocale::NAMES)),
            array_column(array_merge(...$keyboard), 'callback_data'),
        );
        $this->assertSame(array_values(BotLocale::NAMES), array_column(array_merge(...$keyboard), 'text'));
        $this->assertContains('🇺🇦 Українська', array_column(array_merge(...$keyboard), 'text'));
        $this->assertContains('🇷🇺 Русский', array_column(array_merge(...$keyboard), 'text'));
        $this->assertCount(11, BotLocale::NAMES);
        $keys = array_keys(require lang_path('ru/bot.php'));
        $adminKeys = array_keys(require lang_path('ru/bot_admin.php'));
        foreach (array_keys(BotLocale::NAMES) as $index => $locale) {
            $this->assertSame($keys, array_keys(require lang_path($locale.'/bot.php')));
            $this->assertSame($adminKeys, array_keys(require lang_path($locale.'/bot_admin.php')));
            $user = 50 + $index;
            $push($this->telegramCallback($user, 'set_language:'.$locale, $user * 10));
            $push($this->telegramCallback($user, 'buy:1', $user * 10 + 1));
            $this->assertDatabaseHas('bot_subscribers', ['store_id' => 0, 'user_id' => $user, 'lang' => $locale]);
            Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $user
                && $request['text'] === "Course\n".BotLocale::text($locale, 'stars_offer', [
                    'amount' => 100, 'term' => BotLocale::duration($locale, 7),
                ]));
        }
        $push($this->telegramCallback(40, 'set_language:de', 900));
        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 0, 'user_id' => 40, 'lang' => null]);
    }

    public function test_localized_web_checkout_keeps_the_order_language_across_payment_steps(): void
    {
        $this->course(0, 1);
        $checkout = new CheckoutService(StoreDatabase::store(0), ...BotConfig::checkout('main'));
        $checkout->setPrice(1, 12500, 'RUB');
        $checkout->saveProvider('manual', 'Bank details', '');
        $url = '/api/bot/checkout?checkout=course&store=main&course=1';
        $this->get($url.'&lang=es')->assertOk()->assertSee('lang="es"', false)
            ->assertSee('Transferencia bancaria (confirmación manual)')->assertSee('ភាសាខ្មែរ');
        $this->get($url.'&lang=invalid')->assertOk()->assertSee('lang="ru"', false);
        $this->post($url.'&lang=es', ['provider' => 'manual'])->assertBadRequest()->assertSee('Acepta las condiciones de compra');
        $page = $this->post($url.'&lang=es', ['provider' => 'manual', 'agree' => '1', 'prices' => ['RUB' => '12500']])->assertStatus(303);
        $status = $page->headers->get('Location');
        $this->assertDatabaseHas('bot_external_order_context', ['store_id' => 0, 'order_id' => 1, 'locale' => 'es']);
        $this->get($status)->assertOk()->assertSee('lang="es"', false)->assertSee('Pedido n.º 1')->assertSee('Transfiere 125.00 RUB.');
        $this->post($status, ['transfer_reference' => 'x'])->assertBadRequest()->assertSee('Introduce una referencia');
        $updated = $this->post($status.'&lang=fr', ['transfer_reference' => 'ORDER-123'])->assertStatus(303);
        $this->get($updated->headers->get('Location'))->assertOk()->assertSee('lang="fr"', false)
            ->assertSee('Le créateur du cours doit encore vérifier le virement.');

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $this->postJson('/api/bot/telegram', $this->telegramCallback(17, 'ext_manual_paid:1', 1), $headers)->assertNoContent();
        $this->get($status)->assertOk()->assertSee('Pago confirmado. Abre el curso en Telegram')->assertSee('?start=claim_');
    }

    public function test_author_can_configure_welcome_and_purchase_actions_in_new_languages(): void
    {
        $this->course(0, 1);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $push($this->telegramCallback(17, 'welcome_setting:welcome_ka', 1));
        $welcomePrompt = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 17)->last()[0];
        $this->assertSame('cb_msgs:welcome', $welcomePrompt['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $push($this->message(17, 'მოგესალმებით!', 2));
        $afterWelcomeSave = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 17)->last()[0];
        $this->assertStringStartsWith('✉️ Приветствия при /start', $afterWelcomeSave['text']);
        $push($this->telegramCallback(17, 'support_team:0', 18));
        $supportTeamScreen = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 17)->last()[0];
        $this->assertSame('welcome_setting:support', $supportTeamScreen['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);
        $push($this->telegramCallback(17, 'welcome_setting:support', 19));
        $supportPrompt = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 17)->last()[0];
        $this->assertSame('support_team:0', $supportPrompt['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $push($this->message(17, '@helper_team', 20));
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => 0, 'name' => 'support', 'value' => 'helper_team']);
        $push($this->telegramCallback(17, 'welcome_setting:default_language', 3));
        $push($this->message(17, 'ka', 4));
        $push($this->telegramCallback(17, 'welcome_setting:ask_language', 5));
        $push($this->message(17, '0', 6));
        $push($this->message(41, '/start', 7));
        $this->assertDatabaseHas('bot_subscribers', ['user_id' => 41, 'lang' => 'ka']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 41 && $request['text'] === 'მოგესალმებით!');

        $push($this->telegramCallback(17, 'new_rule:1', 8));
        $push($this->telegramCallback(17, 'rule_event:purchase', 9));
        $push($this->message(17, '0', 10));
        $push($this->telegramCallback(17, 'rule_step:message', 11));
        $push($this->message(17, 'Ευχαριστούμε!', 12));
        $push($this->telegramCallback(17, 'rule_step:el', 13));
        $this->assertDatabaseHas('bot_automation_rules', ['store_id' => 0, 'event' => 'purchase', 'course_id' => 1, 'locale' => 'el']);

        $push($this->telegramCallback(17, 'broadcast_scope:lang', 14));
        $push($this->message(17, 'ka', 15));
        $push($this->telegramCallback(17, 'broadcast_form:text', 21));
        $push($this->message(17, 'გილოცავთ!', 16));
        $session = json_decode(DB::table('bot_admin_sessions')->where('user_id', 17)->value('data'), true, flags: JSON_THROW_ON_ERROR);
        $push($this->telegramCallback(17, 'broadcast_send:'.$session['nonce'], 17));
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => 0, 'user_id' => 41, 'value' => 'გილოცავთ!']);
    }

    public function test_signed_wayforpay_callback_grants_payment_only_to_the_correct_store(): void
    {
        $this->enableServiceNotifications();
        DB::table('bot_stores')->insert(['id' => 88]);
        $this->course(0, 1);
        $this->course(88, 1);
        $secret = 'test merchant secret';
        $checkouts = [];
        foreach ([0, 88] as $store) {
            $name = $store === 0 ? 'main' : (string) $store;
            $checkout = new CheckoutService(StoreDatabase::store($store), ...BotConfig::checkout($name));
            $checkout->saveProvider('wayforpay', 'merchant', $secret);
            $checkout->setPrice(1, 10000, 'UAH');
            $checkouts[$store] = [$checkout, $checkout->createOrder(1, 'wayforpay', 10000, ['email' => 'buyer@example.com'])];
        }
        $this->assertDatabaseEmpty('bot_service_notifications');
        [$checkout, $invoice] = $checkouts[0];
        $payload = ['merchantAccount' => 'merchant', 'orderReference' => $invoice['fields']['orderReference'],
            'amount' => '100.00', 'currency' => 'UAH', 'authCode' => 'auth', 'cardPan' => '411111******1111',
            'transactionStatus' => 'Approved', 'reasonCode' => 1100];
        $payload['merchantSignature'] = hash_hmac('md5', implode(';', $payload), $secret);
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $endpoint = '/api/bot/checkout?checkout=webhook&store=main&provider=wayforpay';
        $this->call('POST', $endpoint, [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)->assertOk();
        $this->call('POST', $endpoint, [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)->assertOk();
        $this->assertSame('paid', $checkout->order(1)['state']);
        $this->assertSame('pending', $checkouts[88][0]->order(1)['state']);
        $this->assertDatabaseCount('bot_external_provider_payments', 1);
        $this->assertDatabaseCount('bot_service_notifications', 1);
        $message = DB::table('bot_service_notifications')->where('event_key', 'payment:web:0:1')->value('message');
        $this->assertStringContainsString("Почта: buyer@example.com\nМетод: WayForPay", $message);
    }

    public function test_import_preserves_local_ids_and_never_overwrites_existing_data(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'bot-import-');
        try {
            $legacy = new PDO('sqlite:'.$file);
            $legacy->exec('CREATE TABLE courses (id INTEGER PRIMARY KEY, title TEXT, description TEXT, stars INTEGER, days INTEGER, published INTEGER)');
            $legacy->exec("INSERT INTO courses VALUES (42, 'Existing lesson', '', 0, 7, 1)");
            $legacy = null;
            $importer = new LegacyImporter;
            $this->assertSame([0 => 1], $importer->import($file, true));
            $this->assertDatabaseEmpty('bot_courses');
            $this->assertSame([0 => 1], $importer->import($file));
            $this->assertDatabaseHas('bot_courses', ['store_id' => 0, 'id' => 42]);
            $this->expectExceptionMessage('Перед импортом нужна пустая схема.');
            $importer->import($file);
        } finally {
            unlink($file);
        }
    }

    public function test_import_backfills_bot_id_for_legacy_projects(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'bot-import-projects-');
        $projectsFile = $file.'.projects';
        try {
            new PDO('sqlite:'.$file);
            $projects = new PDO('sqlite:'.$projectsFile);
            $projects->exec('CREATE TABLE projects (id INTEGER PRIMARY KEY, username TEXT, token TEXT, route TEXT, secret TEXT, enabled INTEGER)');
            $projects->exec("INSERT INTO projects VALUES (555, 'legacy_bot', 'encrypted_token', 'abc123', 'sec', 1)");
            $projects = null;
            (new LegacyImporter)->import($file);
            $this->assertDatabaseHas('bot_projects', ['id' => 555, 'bot_id' => 555, 'name' => null, 'username' => 'legacy_bot', 'enabled' => 1]);
        } finally {
            @unlink($projectsFile);
            @unlink($file);
        }
    }

    public function test_stars_purchase_schedules_message_and_support_reply_is_delivered(): void
    {
        $this->course(0, 1);
        $this->enableStarsPaymentSystem(0);
        DB::table('bot_automation_rules')->insert([
            'store_id' => 0, 'id' => 1, 'event' => 'purchase', 'course_id' => 1, 'delay_minutes' => 0,
            'kind' => 'message', 'value' => 'After purchase', 'locale' => '*', 'enabled' => 1,
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $this->postJson('/api/bot/telegram', $this->telegramCallback(41, 'buy:1', 1), $headers)->assertNoContent();
        $payload = DB::table('bot_orders')->value('payload');
        $this->assertIsString($payload);
        $this->postJson('/api/bot/telegram', $this->telegramCallback(41, 'invoice:'.$payload, 2), $headers)->assertNoContent();
        $this->postJson('/api/bot/telegram', ['update_id' => 3, 'pre_checkout_query' => [
            'id' => 'precheckout', 'from' => ['id' => 41], 'currency' => 'XTR', 'total_amount' => 100, 'invoice_payload' => $payload,
        ]], $headers)->assertNoContent();
        $paid = $this->message(41, '', 4);
        $paid['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 100, 'invoice_payload' => $payload, 'telegram_payment_charge_id' => 'stars-charge'];
        $this->postJson('/api/bot/telegram', $paid, $headers)->assertNoContent();
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => 0, 'user_id' => 41, 'course_id' => 1, 'source' => 'payment:1']);
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => 0, 'id' => 1, 'user_id' => 41, 'state' => 'pending']);

        $this->postJson('/api/bot/telegram', $this->telegramCallback(41, 'support_write:0', 5), $headers)->assertNoContent();
        $this->postJson('/api/bot/telegram', $this->message(41, 'Support question', 6), $headers)->assertNoContent();
        $this->assertDatabaseHas('bot_support_messages', ['store_id' => 0, 'id' => 1, 'side' => 'customer', 'body' => 'Support question']);
        $this->postJson('/api/bot/telegram', $this->telegramCallback(17, 'support_write:1', 7), $headers)->assertNoContent();
        $this->postJson('/api/bot/telegram', $this->message(17, 'Support answer', 8), $headers)->assertNoContent();
        $this->assertDatabaseHas('bot_support_messages', ['store_id' => 0, 'id' => 2, 'side' => 'agent', 'body' => 'Support answer']);
        $this->artisan('bot:tick')->assertSuccessful();
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => 0, 'id' => 1, 'state' => 'sent']);
    }

    public function test_platform_broadcast_reaches_registered_author_without_published_course(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $push($this->message(17, '/add_author 88', 1));
        $push($this->message(88, '/start', 2));
        $push($this->message(17, '/announce', 3));
        $push($this->telegramCallback(17, 'announce_a:all', 4));
        $push($this->message(17, 'Platform announcement', 5));
        $nonce = DB::table('bot_announcement_drafts')->where('author_id', 17)->value('nonce');
        $this->assertIsString($nonce);
        $push($this->telegramCallback(17, 'announce_send:'.$nonce, 6));
        $this->assertDatabaseHas('bot_announcement_deliveries', ['user_id' => 88, 'state' => 'pending']);
        $this->artisan('bot:tick')->assertSuccessful();
        $this->assertDatabaseHas('bot_announcement_deliveries', ['user_id' => 88, 'state' => 'sent']);
    }

    public function test_service_notifies_after_manual_payment_confirmation(): void
    {
        $this->enableServiceNotifications();
        $this->course(0, 1);
        $checkout = new CheckoutService(StoreDatabase::store(0), ...BotConfig::checkout('main'));
        $checkout->setPrice(1, 12500, 'RUB');
        $checkout->saveProvider('manual', 'Банковские реквизиты', '');
        $url = '/api/bot/checkout?checkout=course&store=main&course=1';
        $this->get($url)->assertOk()->assertSee("name='email'", false);
        $purchase = ['provider' => 'manual', 'agree' => '1', 'prices' => ['RUB' => '12500']];
        $this->post($url, $purchase + ['email' => 'bad-email'])->assertBadRequest();
        $this->assertDatabaseEmpty('bot_external_orders');
        $response = $this->post($url, $purchase + ['email' => 'buyer@example.com'])->assertStatus(303);
        $this->post($response->headers->get('Location'), ['transfer_reference' => 'ORDER-A012'])->assertStatus(303);
        $this->assertDatabaseEmpty('bot_service_notifications');

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        foreach ([1, 2] as $update) {
            $this->postJson('/api/bot/telegram', $this->telegramCallback(17, 'ext_manual_paid:1', $update), $headers)
                ->assertNoContent();
        }
        $this->assertDatabaseCount('bot_service_notifications', 1);
        $serviceRequest = fn ($request) => str_contains($request->url(), '/bot777:service_token/sendMessage');
        Http::assertNotSent($serviceRequest);

        $this->artisan('bot:tick')->assertSuccessful();
        $this->artisan('bot:tick')->assertSuccessful();
        $sent = Http::recorded($serviceRequest);
        $this->assertCount(1, $sent);
        $data = $sent->first()[0]->data();
        $this->assertSame(-1001234567890, $data['chat_id']);
        $this->assertTrue($data['protect_content']);
        $this->assertStringContainsString("Курс ID: 1\nЗаказ ID: 1\nПочта: buyer@example.com\nМетод: Полуавтоматический платёж", $data['text']);
        $this->assertDatabaseHas('bot_service_notifications', ['event_key' => 'payment:web:0:1', 'message' => null]);
    }

    public function test_service_retries_new_seller_notification_without_creating_duplicates(): void
    {
        $this->enableServiceNotifications();
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot777:service_token/sendMessage' => Http::sequence()
                ->push(['ok' => false, 'error_code' => 429], 429)
                ->push(['ok' => true, 'result' => ['message_id' => 42]]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $this->postJson('/api/bot/telegram', $this->message(42, '/start', 1), $headers)->assertNoContent();
        $this->assertDatabaseEmpty('bot_service_notifications');
        foreach ([2, 3] as $update) {
            $this->postJson('/api/bot/telegram', $this->message(17, '/add_author 42', $update), $headers)->assertNoContent();
        }
        $this->assertDatabaseCount('bot_service_notifications', 1);
        $this->artisan('bot:tick')->assertSuccessful();
        $this->assertDatabaseHas('bot_service_notifications', ['event_key' => 'seller:42', 'attempts' => 1, 'sent_at' => null]);
        $this->artisan('bot:tick')->assertSuccessful();
        DB::table('bot_service_notifications')->where('event_key', 'seller:42')->update(['due_at' => time() - 1]);
        $this->artisan('bot:tick')->assertSuccessful();
        $sent = Http::recorded(fn ($request) => str_contains($request->url(), '/bot777:service_token/sendMessage'));
        $this->assertCount(2, $sent);
        $this->assertStringContainsString("Новый продавец\nTelegram ID: 42\nДобавил администратор: 17", $sent->last()[0]['text']);
        $this->assertNotNull(DB::table('bot_service_notifications')->where('event_key', 'seller:42')->value('sent_at'));
    }

    public function test_service_stars_purchase_uses_order_email_or_reports_that_it_was_skipped(): void
    {
        $this->enableServiceNotifications();
        $this->course(0, 1);
        $this->enableStarsPaymentSystem(0);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $isInvoice = fn ($request) => str_ends_with($request->url(), '/sendInvoice');
        foreach ([41 => 'buyer@example.com', 42 => null] as $user => $email) {
            $update = $user * 10;
            $push($this->telegramCallback($user, 'buy:1', ++$update));
            $payload = DB::table('bot_orders')->where('user_id', $user)->value('payload');
            $before = Http::recorded($isInvoice)->count();
            $push($this->telegramCallback($user, 'invoice:'.$payload, ++$update));
            $this->assertCount($before, Http::recorded($isInvoice));
            if ($email === null) {
                $push($this->telegramCallback($user, 'invoice_skip:'.$payload, ++$update));
            } else {
                $push($this->message($user, 'invalid email', ++$update));
                $this->assertCount($before, Http::recorded($isInvoice));
                $push($this->message($user, $email, ++$update));
            }
            $this->assertCount($before + 1, Http::recorded($isInvoice));
            $push(['update_id' => ++$update, 'pre_checkout_query' => [
                'id' => 'precheckout-'.$user, 'from' => ['id' => $user], 'currency' => 'XTR', 'total_amount' => 100, 'invoice_payload' => $payload,
            ]]);
            $paid = $this->message($user, '', ++$update);
            $paid['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 100,
                'invoice_payload' => $payload, 'telegram_payment_charge_id' => 'stars-charge-'.$user];
            $push($paid);
            $paid['update_id'] = ++$update;
            $push($paid);
            $this->assertDatabaseHas('bot_orders', ['payload' => $payload, 'buyer_email' => $email, 'email_requested_at' => null]);
        }
        $this->assertDatabaseCount('bot_service_notifications', 2);
        $notes = DB::table('bot_service_notifications')->orderBy('id')->pluck('message');
        $this->assertStringContainsString("Почта: buyer@example.com\nМетод: Telegram Stars\nСумма: 100 XTR", $notes[0]);
        $this->assertStringContainsString("Почта: не указана\nМетод: Telegram Stars", $notes[1]);
    }

    public function test_product_email_modes_apply_before_free_access_and_stars_without_service_notifications(): void
    {
        config(['bot.service_bot_token' => '', 'bot.service_chat_id' => '']);
        $this->enableStarsPaymentSystem();
        foreach ([1, 2] as $id) {
            DB::table('bot_products')->insert([
                'store_id' => 0, 'id' => $id, 'public_id' => "prt_test0000000000{$id}",
                'title' => "Продукт {$id}", 'published' => 1, 'created_at' => time(),
            ]);
        }
        foreach ([1 => 'FREE', 2 => 'XTR', 3 => 'FREE', 4 => 'XTR'] as $id => $currency) {
            DB::table('bot_tariffs')->insert([
                'store_id' => 0, 'id' => $id, 'product_id' => $id === 3 ? 2 : 1, 'title' => "Тариф {$id}",
                'currency' => $currency, 'amount' => $currency === 'FREE' ? 0 : 100, 'days' => 30, 'created_at' => time(),
                'kind' => $id === 4 ? 'trial' : 'regular', 'trial_days' => $id === 4 ? 7 : 0,
            ]);
        }
        DB::table('bot_promo_codes')->insert([
            'store_id' => 0, 'id' => 1, 'product_id' => 1, 'code' => 'FREE100', 'percent' => 100, 'created_at' => time(),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $last = fn () => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage'))->last()[0];
        $buttons = fn () => array_merge(...$last()['reply_markup']['inline_keyboard']);
        $invoices = fn () => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendInvoice'));

        $push($this->telegramCallback(17, 'cb_msg_slot:order_email.ru', 1));
        $this->assertStringContainsString('— Обязательное: Нет', $last()['text']);
        $this->assertSame(
            ['🖥️ Предпросмотр', '✉️ Необязательное'],
            array_column($last()['reply_markup']['inline_keyboard'][1], 'text'),
        );
        $this->assertSame(
            ['cb_msg_preview:order_email.ru', 'cb_msg_required:ru'],
            array_column($last()['reply_markup']['inline_keyboard'][1], 'callback_data'),
        );
        $push($this->telegramCallback(51, 'tariff:1', 2));
        $this->assertStringNotContainsString('электронную почту', $last()['text']);
        $push($this->telegramCallback(51, 'buy_tariff:1', 3));
        $skip = $buttons()[0]['callback_data'];
        $this->assertStringStartsWith('email_skip:', $skip);
        $this->assertDatabaseEmpty('bot_product_subscriptions');

        // A button issued before the author made email mandatory cannot bypass the new rule.
        $push($this->telegramCallback(17, 'cb_msg_required:ru', 4));
        $this->assertStringContainsString('— Обязательное: Да', $last()['text']);
        $this->assertSame(
            ['🖥️ Предпросмотр', '🔒 Обязательное'],
            array_column($last()['reply_markup']['inline_keyboard'][1], 'text'),
        );
        $push($this->telegramCallback(51, $skip, 5));
        $push($this->message(51, 'bad-address', 6));
        $this->assertSame(['tariff:1'], array_column($buttons(), 'callback_data'));
        $this->assertStringNotContainsString('пропустить', $last()['text']);
        $this->assertDatabaseEmpty('bot_product_subscriptions');
        $push($this->message(51, 'student@example.com', 7));
        $this->assertDatabaseHas('bot_subscribers', ['user_id' => 51, 'email' => 'student@example.com']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['user_id' => 51, 'tariff_id' => 1]);

        $push($this->telegramCallback(52, 'buy_tariff:2', 8));
        $this->assertContains('tariff_terms:2', array_column($buttons(), 'callback_data'));
        $push($this->telegramCallback(52, 'tariff_terms:2', 9));
        $this->assertStringContainsString('электронную почту', $last()['text']);
        $this->assertStringNotContainsString('пропустить', $last()['text']);
        $payload = DB::table('bot_orders')->where('user_id', 52)->value('payload');
        $push($this->telegramCallback(52, 'invoice_skip:'.$payload, 10));
        $this->assertCount(0, $invoices());
        $push(['update_id' => 11, 'pre_checkout_query' => [
            'id' => 'missing-email', 'from' => ['id' => 52], 'currency' => 'XTR', 'total_amount' => 100, 'invoice_payload' => $payload,
        ]]);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/answerPreCheckoutQuery') && $r['ok'] === false);
        $push($this->message(52, 'paid@example.com', 12));
        $this->assertCount(1, $invoices());
        $this->assertDatabaseHas('bot_orders', ['payload' => $payload, 'buyer_email' => 'paid@example.com', 'email_requested_at' => null]);
        $push($this->telegramCallback(51, 'tariff_terms:2', 13));
        $this->assertCount(2, $invoices());
        $this->assertDatabaseHas('bot_orders', ['user_id' => 51, 'buyer_email' => 'student@example.com']);

        $push($this->telegramCallback(17, 'prod_email:1.optional', 14));
        $push($this->telegramCallback(53, 'buy_tariff:2.FREE100', 15));
        $promoSkip = $buttons()[0]['callback_data'];
        $this->assertStringStartsWith('email_skip:', $promoSkip);
        $this->assertDatabaseHas('bot_promo_codes', ['code' => 'FREE100', 'uses' => 0]);
        $push($this->telegramCallback(53, $promoSkip, 16));
        $push($this->telegramCallback(53, $promoSkip, 17));
        $this->assertDatabaseHas('bot_promo_codes', ['code' => 'FREE100', 'uses' => 1]);
        $this->assertDatabaseHas('bot_product_subscriptions', ['user_id' => 53, 'tariff_id' => 2]);

        $push($this->telegramCallback(54, 'buy_tariff:4', 18));
        $trialSkip = $buttons()[0]['callback_data'];
        $this->assertStringStartsWith('email_skip:', $trialSkip);
        $push($this->telegramCallback(54, 'tariff:4', 19));
        $push($this->telegramCallback(54, $trialSkip, 20));
        $this->assertDatabaseMissing('bot_product_subscriptions', ['user_id' => 54]);

        $push($this->telegramCallback(55, 'buy_tariff:3', 21));
        $this->assertSame(['tariff:3'], array_column($buttons(), 'callback_data'));
        $this->assertDatabaseMissing('bot_product_subscriptions', ['user_id' => 55]);
        $push($this->telegramCallback(17, 'prod_email:1.off', 22));
        $push($this->telegramCallback(56, 'buy_tariff:1', 23));
        $this->assertDatabaseHas('bot_product_subscriptions', ['user_id' => 56, 'tariff_id' => 1]);

        $push($this->telegramCallback(17, 'prod_email:1.default', 24));
        DB::table('bot_bot_settings')->insert(['store_id' => 0, 'name' => 'test_payment_enabled', 'value' => '1']);
        $push($this->telegramCallback(57, 'test_buy_tariff:2', 25));
        $this->assertSame(['tariff:2'], array_column($buttons(), 'callback_data'));
        $this->assertDatabaseMissing('bot_product_subscriptions', ['user_id' => 57]);
        $push($this->message(57, 'test@example.com', 26));
        $this->assertDatabaseHas('bot_product_subscriptions', ['user_id' => 57, 'tariff_id' => 2]);

        $push($this->telegramCallback(17, 'cb_msg_required:ru', 27));
        $push($this->telegramCallback(17, 'cb_msg_preview:order_email.ru', 28));
        $this->assertContains('⏭ Продолжить без почты', array_column($buttons(), 'text'));
        $push($this->telegramCallback(58, 'buy_tariff:4', 29));
        $push($this->telegramCallback(58, $buttons()[0]['callback_data'], 30));
        $trial = DB::table('bot_product_subscriptions')->where('user_id', 58)->first();
        $this->assertSame(7 * BotConfig::DAY, $trial->expires_at - $trial->started_at);
    }

    public function test_product_web_checkout_validates_email_and_reuses_the_bot_answer_privately(): void
    {
        $this->enableServiceNotifications();
        DB::table('bot_products')->insert([
            'store_id' => 0, 'id' => 1, 'public_id' => 'prt_test00000000001',
            'title' => 'Клуб', 'published' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_tariffs')->insert([
            'store_id' => 0, 'id' => 1, 'product_id' => 1, 'title' => 'Месяц',
            'currency' => 'RUB', 'amount' => 50000, 'days' => 30, 'created_at' => time(),
        ]);
        $checkout = new CheckoutService(StoreDatabase::store(0), ...BotConfig::checkout('main'));
        $checkout->saveProvider('manual', 'Реквизиты', '');
        $url = '/api/bot/checkout?checkout=product&store=main&product=1&tariff=1';
        $purchase = ['provider' => 'manual', 'agree' => '1', 'prices' => ['RUB' => '50000']];
        $this->get($url)->assertOk()->assertSee("name='email'", false)->assertDontSee("maxlength='254' required", false);
        $this->post($url, $purchase)->assertStatus(303);
        $this->post($url, $purchase + ['email' => 'bad'])->assertBadRequest();

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $last = fn () => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage'))->last()[0];
        $push($this->telegramCallback(17, 'prod_email:1.required', 1));
        $this->get($url)->assertOk()->assertSee("maxlength='254' required", false);
        $this->post($url, $purchase)->assertBadRequest();
        $push($this->telegramCallback(61, 'tariff:1', 2));
        $this->assertSame('buy_web:1', $last()['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $push($this->telegramCallback(61, 'buy_web:1', 3));
        $this->assertStringContainsString('электронную почту', $last()['text']);
        $push($this->message(61, 'web@example.com', 4));
        $link = $last()['reply_markup']['inline_keyboard'][0][0]['url'];
        $this->assertStringNotContainsString('web@example.com', rawurldecode($link));
        $this->get($link)->assertOk()->assertDontSee("name='email'", false)->assertDontSee('web@example.com');
        $this->post($link, $purchase)->assertStatus(303);
        $this->assertDatabaseHas('bot_external_order_context', ['buyer_email' => 'web@example.com']);
        $this->post($link, $purchase)->assertBadRequest();

        Http::fake(['secure.przelewy24.pl/*' => Http::response(['data' => ['token' => 'p24_test']])]);
        $checkout->saveProvider('p24', '123', 'secret', ['extra1' => 'crc']);
        DB::table('bot_tariffs')->insert([
            'store_id' => 0, 'id' => 2, 'product_id' => 1, 'title' => 'PLN',
            'currency' => 'PLN', 'amount' => 2500, 'days' => 30, 'created_at' => time(),
        ]);
        $push($this->telegramCallback(61, 'tariff:2', 6));
        $p24Link = $last()['reply_markup']['inline_keyboard'][0][0]['url'];
        $p24 = ['provider' => 'p24', 'agree' => '1', 'prices' => ['PLN' => '2500']];
        $this->post($p24Link, $p24)->assertOk()->assertSee('trnRequest/p24_test')->assertDontSee('web@example.com');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'przelewy24.pl') && $r['email'] === 'web@example.com');

        $push($this->telegramCallback(17, 'cb_msg_toggle:order_email.ru', 7));
        $this->post($p24Link, $p24)->assertOk()->assertSee("name='email'", false);
        $this->get($url)->assertOk()->assertDontSee("name='email'", false);
        $this->post($url, $purchase)->assertStatus(303);
    }

    public function test_connecting_another_bot_creates_an_independent_store(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot999:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 999, 'username' => 'seller_example']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $header = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $header)->assertNoContent();
        $push($this->message(17, '/add_author 42', 1));
        $push($this->message(42, '/connect', 2));
        $push($this->message(42, '999:token_of_a_sample_project', 3));
        $project = DB::table('bot_projects')->where('id', 999)->first();
        $this->assertNotNull($project);
        $this->assertSame(1, (int) $project->enabled);
        $this->assertStringNotContainsString('token_of_a_sample_project', $project->token);
        $this->assertDatabaseHas('bot_project_owners', ['project_id' => 999, 'user_id' => 42]);
        $this->assertDatabaseHas('bot_stores', ['id' => 999]);
        $this->course(0, 1);
        $push($this->telegramCallback(42, 'p999|new_course', 4));
        foreach (['Project course', 'Project description'] as $index => $value) {
            $push($this->message(42, $value, 5 + $index));
        }
        $this->assertDatabaseHas('bot_courses', ['store_id' => 999, 'id' => 1, 'title' => 'Project course', 'stars' => 0, 'days' => 0]);
        $this->assertDatabaseHas('bot_courses', ['store_id' => 0, 'id' => 1, 'title' => 'Course']);
        $this->postJson('/api/bot/telegram?project='.$project->route, $this->message(15, '/start', 1), [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 999, 'user_id' => 15]);
        $this->assertDatabaseMissing('bot_subscribers', ['store_id' => 0, 'user_id' => 15]);
        $this->postJson('/api/bot/telegram?project='.$project->route, $this->telegramCallback(15, 'set_language:ru', 2), [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $this->assertDatabaseCount('bot_telegram_events', 1);
        $this->assertDatabaseHas('bot_telegram_events', ['store_id' => 999, 'user_id' => 15, 'event_type' => 'start']);
    }

    public function test_stripe_webhook_rejects_wrong_amount_and_refund_revokes_access(): void
    {
        $this->course(0, 1);
        $secret = 'stripe-merchant-signing-secret';
        $reference = null;
        $checkout = new CheckoutService(StoreDatabase::store(0), ...BotConfig::checkout('main'), transport: function (string $url, array $headers, string $body) use (&$reference): array {
            $this->assertSame('https://api.stripe.com/v1/checkout/sessions', $url);
            parse_str($body, $request);
            $reference = $request['metadata']['bot_order'];

            return ['id' => 'cs_live_fixture', 'url' => 'https://checkout.stripe.com/example'];
        });
        $checkout->setPrice(1, 1550);
        $checkout->saveProvider('stripe', 'sk_live_fixture', $secret);
        $order = $checkout->createOrder(1, 'stripe', 1550);
        $send = function (string $type, array $object) use ($secret): void {
            $body = json_encode(['livemode' => true, 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
            $signedAt = time();
            $signature = hash_hmac('sha256', $signedAt.'.'.$body, $secret);
            $this->call('POST', '/api/bot/checkout?checkout=webhook&store=main&provider=stripe', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => "t={$signedAt},v1={$signature}",
            ], $body)->assertNoContent();
        };
        $stripe = ['id' => 'cs_live_fixture', 'metadata' => ['bot_order' => $reference], 'currency' => 'usd',
            'payment_status' => 'paid', 'mode' => 'payment', 'payment_intent' => 'pi_fixture', 'amount_total' => 1550];
        $send('checkout.session.completed', [...$stripe, 'amount_total' => 1500]);
        $this->assertSame('pending', $checkout->order(1)['state']);
        $send('checkout.session.completed', $stripe);
        parse_str(parse_url($order['statusUrl'], PHP_URL_QUERY), $params);
        $header = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $this->postJson('/api/bot/telegram', $this->message(41, '/start claim_'.$params['code'], 1), $header)->assertNoContent();
        $this->postJson('/api/bot/telegram', $this->telegramCallback(41, 'set_language:ru', 2), $header)->assertNoContent();
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => 0, 'user_id' => 41, 'source' => 'external:1']);
        $refund = ['metadata' => $stripe['metadata'], 'currency' => 'usd', 'payment_intent' => 'pi_fixture', 'amount_refunded' => 1550, 'refunded' => true];
        $send('charge.refunded', $refund);
        $send('checkout.session.completed', $stripe);
        $this->assertSame('refunded', $checkout->order(1)['state']);
        $this->assertDatabaseMissing('bot_access_grants', ['store_id' => 0, 'user_id' => 41, 'source' => 'external:1']);
    }

    public function test_payment_systems_constructor_manages_telegram_stars_and_currencies(): void
    {
        $this->course(0, 1);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastMessage = fn () => Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->last()[0];
        $lastKeyboard = function () use ($lastMessage) {
            $keyboard = $lastMessage()['reply_markup']['inline_keyboard'];

            return array_column(array_merge(...$keyboard), 'callback_data');
        };

        // Initially Payment Systems menu is empty without legacy Crypto / Card / Payment Services / Test mode
        $push($this->telegramCallback(17, 'ext_cfg', 1));
        $this->assertStringContainsString('Пока не добавлено ни одной платёжной системы', $lastMessage()['text']);
        $this->assertSame(['ps_add', 'admin:0'], $lastKeyboard());

        // Legacy removed callbacks no longer open categories or toggle test/stars directly
        $beforeLegacy = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->count();
        foreach (['ext_cat:crypto', 'ext_cat:services', 'ext_stars', 'ext_stars_toggle:off', 'ext_detail:test', 'ext_toggle:test.on'] as $idx => $legacyAction) {
            $push($this->telegramCallback(17, $legacyAction, 2 + $idx));
        }
        $this->assertCount($beforeLegacy, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage')));

        // Without Telegram Stars added, buyer Stars offer is unavailable
        $push($this->telegramCallback(41, 'buy:1', 10));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 41 && str_contains($request['text'], 'Продажи временно закрыты'));

        // Add Telegram Stars -> creates ps_... record and opens card matching reference layout
        $push($this->telegramCallback(17, 'ps_add', 11));
        $this->assertSame(['ps_create:stars', 'ps_create:manual', 'ps_cat:crypto', 'ps_cat:services', 'ext_cfg'], $lastKeyboard());
        $push($this->telegramCallback(17, 'ps_create:stars', 12));
        $ps = DB::table('bot_payment_systems')->where('store_id', 0)->first();
        $this->assertNotNull($ps);
        $this->assertStringStartsWith('ps_', $ps->public_id);
        $this->assertSame('stars', $ps->provider);
        $this->assertSame('Telegram Stars ⭐', $ps->title);
        $this->assertSame('XTR', $ps->default_currency);
        $this->assertSame(['XTR'], json_decode($ps->currencies, true));

        $card = $lastMessage();
        $this->assertStringContainsString("— ID: {$ps->public_id}", $card['text']);
        $this->assertStringContainsString('— Название: Telegram Stars ⭐', $card['text']);
        $this->assertStringContainsString('— Валюта по умолчанию: ⭐ XTR', $card['text']);
        $this->assertStringContainsString('— Курс для конвертации: $13.00 / 1000 ⭐ (системный)', $card['text']);
        $this->assertStringContainsString("Поддерживаемые валюты:\n\n— ⭐ XTR", $card['text']);
        $this->assertSame(["ps_rename:{$ps->id}", "ps_stars_rate:{$ps->id}", "ps_cur_del:{$ps->id}", "ps_del:{$ps->id}", 'ext_cfg'], $lastKeyboard());

        // Customize Stars conversion rate and reset back to system default
        $push($this->telegramCallback(17, "ps_stars_rate:{$ps->id}", 112));
        $this->assertStringContainsString('$13.00 / 1000 ⭐ ($0.013 за 1 ⭐)', $lastMessage()['text']);
        $push($this->message(17, '0', 113));
        $this->assertStringContainsString('от 1 до 1000', $lastMessage()['text']);
        $push($this->message(17, '15.50', 114));
        $this->assertDatabaseHas('bot_payment_systems', ['store_id' => 0, 'id' => $ps->id, 'stars_usd_rate_x1000' => 1550]);
        $this->assertStringContainsString('— Курс для конвертации: $15.50 / 1000 ⭐ (свой)', $lastMessage()['text']);
        $push($this->telegramCallback(17, "ps_stars_rate:{$ps->id}", 115));
        $this->assertSame(["ps_stars_rate_reset:{$ps->id}", "ps_view:{$ps->id}"], $lastKeyboard());
        $push($this->telegramCallback(17, "ps_stars_rate_reset:{$ps->id}", 116));
        $this->assertDatabaseHas('bot_payment_systems', ['store_id' => 0, 'id' => $ps->id, 'stars_usd_rate_x1000' => null]);
        $this->assertStringContainsString('— Курс для конвертации: $13.00 / 1000 ⭐ (системный)', $lastMessage()['text']);

        // Rename payment system
        $push($this->telegramCallback(17, "ps_rename:{$ps->id}", 13));
        $push($this->message(17, 'Звёзды Telegram', 14));
        $this->assertDatabaseHas('bot_payment_systems', ['store_id' => 0, 'id' => $ps->id, 'title' => 'Звёзды Telegram']);
        $this->assertStringContainsString('— Название: Звёзды Telegram', $lastMessage()['text']);

        // Remove XTR currency -> hides XTR from card and disables Stars purchase
        $push($this->telegramCallback(17, "ps_cur_del:{$ps->id}", 15));
        $noCurCard = $lastMessage();
        $this->assertDatabaseHas('bot_payment_systems', ['store_id' => 0, 'id' => $ps->id, 'default_currency' => null, 'currencies' => '[]']);
        $this->assertStringContainsString('— Валюта по умолчанию: Отсутствует', $noCurCard['text']);
        $this->assertSame(["ps_rename:{$ps->id}", "ps_stars_rate:{$ps->id}", "ps_cur_add:{$ps->id}", "ps_del:{$ps->id}", 'ext_cfg'], $lastKeyboard());

        $push($this->telegramCallback(42, 'buy:1', 16));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 42 && str_contains($request['text'], 'Продажи временно закрыты'));

        // Re-add XTR currency -> restores ⭐ XTR and allows Stars purchase
        $push($this->telegramCallback(17, "ps_cur_add:{$ps->id}", 17));
        $this->assertDatabaseHas('bot_payment_systems', ['store_id' => 0, 'id' => $ps->id, 'default_currency' => 'XTR', 'currencies' => '["XTR"]']);
        $push($this->telegramCallback(43, 'buy:1', 18));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 43 && str_contains($request['text'], '100 ⭐'));

        // Delete payment system completely
        $push($this->telegramCallback(17, "ps_del:{$ps->id}", 19));
        $this->assertSame(["ps_del_yes:{$ps->id}", "ps_view:{$ps->id}"], $lastKeyboard());
        $push($this->telegramCallback(17, "ps_del_yes:{$ps->id}", 20));
        $this->assertDatabaseMissing('bot_payment_systems', ['store_id' => 0, 'id' => $ps->id]);
        $this->assertSame(['ps_add', 'admin:0'], $lastKeyboard());
    }

    public function test_web_checkout_test_provider_funnel_and_claim(): void
    {
        $this->enableServiceNotifications();
        $this->course(0, 1);
        DB::table('bot_automation_rules')->insert([
            'store_id' => 0, 'id' => 1, 'event' => 'purchase', 'course_id' => 1, 'delay_minutes' => 0,
            'kind' => 'message', 'value' => 'Welcome to paid funnel!', 'locale' => '*', 'enabled' => 1,
        ]);

        $checkout = new CheckoutService(StoreDatabase::store(0), ...BotConfig::checkout('main'));
        $checkout->setPrice(1, 2500);
        $checkout->saveProvider('stripe', 'sk_live_fixture', 'whsec_fixture');
        $checkout->saveProvider('test', 'test', '');

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();

        $url = '/api/bot/checkout?checkout=course&store=main&course=1';
        $this->get($url)->assertOk()
            ->assertSee('Stripe · 25.00 USD')
            ->assertSee('Без оплаты (тест)')
            ->assertDontSee('0.00 TEST')
            ->assertSee("name='prices[USD]' value='2500'", false)
            ->assertSee("name='prices[TEST]' value='0'", false);

        $this->post($url, ['provider' => 'test', 'agree' => '1', 'email' => 'tester@example.com', 'prices' => ['TEST' => '0']])
            ->assertStatus(303);
        $order = $checkout->order(1);
        $this->assertSame('test', $order['provider']);
        $this->assertSame(0, $order['cents']);
        $this->assertSame('paid', $order['state']);

        $this->call('POST', '/api/bot/checkout?checkout=webhook&store=main&provider=test', [], [], [], [], '{}')->assertNotFound();

        $this->assertDatabaseHas('bot_service_notifications', ['event_key' => 'payment:web:0:1']);
        $note = DB::table('bot_service_notifications')->where('event_key', 'payment:web:0:1')->value('message');
        $this->assertStringContainsString('🧪 Тестовый заказ (без оплаты)', $note);
        $this->assertStringContainsString('Сумма: без оплаты (тест)', $note);

        $page = $this->post($url, ['provider' => 'test', 'agree' => '1', 'email' => 'tester2@example.com', 'prices' => ['TEST' => '0']])->assertStatus(303);
        $statusUrl = $page->headers->get('Location');
        parse_str(parse_url($statusUrl, PHP_URL_QUERY), $query);
        $this->get($statusUrl)->assertOk()->assertSee('?start=claim_'.$query['code']);

        $push($this->message(17, '/start claim_'.$query['code'], 2));
        $push($this->telegramCallback(17, 'set_language:ru', 3));
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => 0, 'user_id' => 17, 'course_id' => 1, 'source' => 'external:2']);
        $this->artisan('bot:tick')->assertSuccessful();
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => 0, 'user_id' => 17, 'state' => 'sent']);
    }

    public function test_connected_project_integrates_telegram_stars_into_products_without_mandatory_offer(): void
    {
        config(['app.url' => 'http://localhost', 'bot.webhook_url' => 'https://bot.test/api/bot/telegram', 'bot.checkout_url' => '']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot995:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 995, 'username' => 'stars_club_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $header = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $header)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];
        $callbacks = fn ($msg): array => array_values(array_filter(
            array_column(array_merge(...($msg['reply_markup']['inline_keyboard'] ?? [[]])), 'callback_data'),
        ));

        $push($this->message(17, '/add_author 45', 1));
        $push($this->message(45, '/start', 2));
        $push($this->telegramCallback(45, 'set_language:ru', 3));
        $push($this->telegramCallback(45, 'connect_project', 4));
        $push($this->message(45, 'Stars Academy', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Stars Academy')->value('id');
        $push($this->telegramCallback(45, "p{$projectId}|connect_bot", 6));
        $push($this->message(45, '995:stars_academy_secret_token', 7));
        $project = DB::table('bot_projects')->where('id', $projectId)->first();

        // Create product WITHOUT configuring public_offer or support team
        $push($this->telegramCallback(45, "p{$projectId}|new_product", 8));
        $push($this->message(45, 'Курс за звёзды', 9));
        $push($this->telegramCallback(45, "p{$projectId}|prod_res_quick:1", 10));
        $push($this->message(45, 'Урок 1', 11));
        $push($this->message(45, '0', 12));
        $push($this->message(45, 'Контент урока', 13));

        // Creating a tariff offers the full currency list even before payment systems are configured
        $push($this->telegramCallback(45, "p{$projectId}|prod_tariff_new:1.0", 14));
        $push($this->telegramCallback(45, "p{$projectId}|prod_tariff_kind:1.0.regular", 15));
        $push($this->message(45, 'Премиум доступ', 16));
        $currencyPrompt = $lastFor(45);
        $this->assertContains("p{$projectId}|prod_tariff_cur:USD", $callbacks($currencyPrompt));
        $this->assertContains("p{$projectId}|prod_tariff_cur:EUR", $callbacks($currencyPrompt));
        $this->assertContains("p{$projectId}|prod_tariff_cur:XTR", $callbacks($currencyPrompt));
        $this->assertContains("p{$projectId}|prod_tariff_cur:FREE", $callbacks($currencyPrompt));
        $push($this->telegramCallback(45, "p{$projectId}|prod_tariff_cur:XTR", 17));
        $push($this->message(45, '99', 18));
        $push($this->telegramCallback(45, "p{$projectId}|prod_tariff_days:30", 19));
        $this->assertStringContainsString('— Методы оплаты: Не настроены', $lastFor(45)['text']);
        $push($this->telegramCallback(45, "p{$projectId}|prod_toggle:1", 20));

        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        // Without Telegram Stars connected yet, buyer cannot check out the XTR tariff
        $pushProject($this->message(700, '/start', 10));
        $pushProject($this->telegramCallback(700, 'set_language:ru', 11));
        $pushProject($this->telegramCallback(700, 'tariff:1', 12));
        $this->assertStringContainsString('Продажи временно закрыты', $lastFor(700)['text'] ?? '');

        // Add Telegram Stars in Payment Systems -> Stars checkout becomes immediately available
        $push($this->telegramCallback(45, "p{$projectId}|ext_cfg", 21));
        $this->assertSame(["p{$projectId}|ps_add", "p{$projectId}|admin:0"], $callbacks($lastFor(45)));
        $push($this->telegramCallback(45, "p{$projectId}|ps_create:stars", 22));

        $pushProject($this->message(701, '/start', 1));
        $pushProject($this->telegramCallback(701, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(701, 'tariff:1', 3));
        $this->assertContains('buy_tariff:1', $callbacks($lastFor(701)));
        $pushProject($this->telegramCallback(701, 'buy_tariff:1', 4));
        $this->assertContains('tariff_terms:1', $callbacks($lastFor(701)));

        $push($this->telegramCallback(45, "p{$projectId}|cb_msg_required:ru", 23));
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => $projectId, 'name' => 'order_email_required', 'value' => '1']);
        $this->assertDatabaseMissing('bot_bot_settings', ['store_id' => 0, 'name' => 'order_email_required']);
        $push($this->telegramCallback(45, "p{$projectId}|prod_email:1.required", 24));
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => $projectId, 'name' => 'product_email_1', 'value' => 'required']);
        $pushProject($this->telegramCallback(701, 'tariff_terms:1', 5));
        $this->assertStringContainsString('электронную почту', $lastFor(701)['text']);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/sendInvoice'));
        $pushProject($this->message(701, 'buyer701@example.com', 10711));
        $payload = (string) DB::table('bot_orders')->where('store_id', $projectId)->where('user_id', 701)->value('payload');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot995:stars_academy_secret_token/sendInvoice')
            && $r['chat_id'] === 701 && $r['currency'] === 'XTR' && $r['prices'][0]['amount'] === 99);
        $pushProject(['update_id' => 6, 'pre_checkout_query' => [
            'id' => 'pre-stars-1', 'from' => ['id' => 701], 'currency' => 'XTR', 'total_amount' => 99, 'invoice_payload' => $payload,
        ]]);
        $paid = $this->message(701, '', 7);
        $paid['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 99, 'invoice_payload' => $payload, 'telegram_payment_charge_id' => 'chg_stars_1'];
        $pushProject($paid);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 701, 'product_id' => 1, 'tariff_id' => 1, 'revoked' => 0]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 701, 'course_id' => 1]);

        // Removing XTR currency disables new Stars purchases for buyer #702
        $psId = (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->value('id');
        $push($this->telegramCallback(45, "p{$projectId}|ps_cur_del:{$psId}", 27));
        $pushProject($this->telegramCallback(702, 'tariff:1', 8));
        $this->assertStringContainsString('Продажи временно закрыты', $lastFor(702)['text'] ?? '');
    }

    public function test_chatbot_menu_timezone_custom_messages_protect_content_and_broadcast_variables(): void
    {
        $this->course(0, 1);
        DB::table('bot_lessons')->insert([
            'store_id' => 0, 'id' => 1, 'course_id' => 1, 'title' => 'Lesson 1', 'delay_days' => 0,
            'kind' => 'text', 'file_id' => null, 'body' => 'Secret lesson text',
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastKeyboard = function () {
            $keyboard = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->last()[0]['reply_markup']['inline_keyboard'];

            return array_column(array_merge(...$keyboard), 'callback_data');
        };

        $push($this->telegramCallback(17, 'cb_menu', 1));
        $cbMenuMsg = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 17)->last()[0];
        $this->assertStringStartsWith("🤖 Мой бот\n\nУправление ботом", $cbMenuMsg['text']);
        $this->assertSame([['type' => 'bold', 'offset' => 0, 'length' => 10]], $cbMenuMsg['entities'] ?? null);
        $this->assertSame([
            'cb_bots', 'cb_lang', 'cb_tz', 'cb_msgs:menu', 'cb_utm:0', 'cb_forms:0',
            'broadcast:0', 'cb_ref', 'cb_protect', 'cb_sub', 'cb_gift', 'cb_donate', 'cb_promo:0', 'cb_display', 'admin:0',
        ], $lastKeyboard());

        $push($this->telegramCallback(17, 'cb_ref', 2));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 17 && str_contains($request['text'], 'заглушка'));

        $sentCountBeforeGift = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->count();
        $push($this->telegramCallback(17, 'cb_gift', 99));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/answerCallbackQuery')
            && ($request['callback_query_id'] ?? null) === 'query-99'
            && ($request['show_alert'] ?? false) === true
            && str_contains((string) ($request['text'] ?? ''), 'Подарить подписку'));
        $this->assertSame($sentCountBeforeGift, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->count());

        $push($this->telegramCallback(17, 'cb_tz_set:Europe/Kyiv', 3));
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => 0, 'name' => 'timezone', 'value' => 'Europe/Kyiv']);

        $push($this->telegramCallback(17, 'cb_msg_edit:home_intro.ru', 4));
        $push($this->message(17, 'Добро пожаловать в школу!', 5));
        $push($this->telegramCallback(17, 'cb_protect_toggle:on', 6));

        $start = $this->message(41, '/start', 7);
        $start['message']['from'] = ['id' => 41, 'username' => 'student41', 'first_name' => 'Иван'];
        $push($start);
        $push($this->telegramCallback(41, 'set_language:ru', 8));
        $this->assertDatabaseHas('bot_subscribers', [
            'store_id' => 0, 'user_id' => 41, 'username' => 'student41', 'first_name' => 'Иван',
        ]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 41 && $request['text'] === 'Добро пожаловать в школу!');

        DB::table('bot_enrollments')->insert(['store_id' => 0, 'user_id' => 41, 'course_id' => 1, 'started_at' => time()]);
        DB::table('bot_access_grants')->insert([
            'store_id' => 0, 'user_id' => 41, 'course_id' => 1, 'source' => 'manual', 'expires_at' => time() + 86400,
        ]);
        $push($this->telegramCallback(41, 'course:1', 9));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 41
            && ($request['protect_content'] ?? false) === true
            && preg_match('/\b(EET|EEST)\b/', $request['text']) === 1);

        $push($this->telegramCallback(41, 'lesson:1', 10));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 41
            && $request['text'] === 'Secret lesson text'
            && ($request['protect_content'] ?? false) === true);

        $push($this->telegramCallback(17, 'broadcast_scope:all', 11));
        $push($this->telegramCallback(17, 'broadcast_form:text', 14));
        $push($this->message(17, 'Привет, {first_name} ({username})!', 12));
        $nonce = json_decode(DB::table('bot_admin_sessions')->where('user_id', 17)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(17, 'broadcast_send:'.$nonce, 13));
        $this->artisan('bot:tick')->assertSuccessful();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 41
            && $request['text'] === 'Привет, Иван (@student41)!'
            && ($request['protect_content'] ?? false) === true);
    }

    public function test_mandatory_subscription_and_utm_links_track_leads_and_gate_start(): void
    {
        $this->course(0, 1);
        Http::swap(new Factory);
        $memberStatus = 'left';
        Http::fake([
            'api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 123, 'username' => 'bot_example']]),
            'api.telegram.org/*/getChat' => Http::response([
                'ok' => true, 'result' => ['id' => -100555, 'type' => 'channel', 'title' => 'Main Channel', 'username' => 'main_channel'],
            ]),
            'api.telegram.org/*/getChatMember' => function ($request) use (&$memberStatus) {
                $userId = $request['user_id'] ?? 0;

                return Http::response([
                    'ok' => true,
                    'result' => ['status' => $userId === 123 ? 'administrator' : $memberStatus],
                ]);
            },
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();

        $push($this->telegramCallback(17, 'cb_sub_add', 1));
        $push($this->message(17, '@main_channel', 2));
        $push($this->telegramCallback(17, 'cb_sub_toggle:on', 3));
        $this->assertDatabaseHas('bot_required_chats', ['store_id' => 0, 'chat_id' => -100555, 'title' => 'Main Channel']);

        $push($this->telegramCallback(17, 'cb_utm_new', 4));
        $push($this->message(17, 'Instagram Ads', 5));
        $push($this->message(17, 'ig_ads', 6));
        $push($this->message(17, '1', 7));
        $this->assertDatabaseHas('bot_utm_links', ['store_id' => 0, 'code' => 'ig_ads', 'course_id' => 1]);

        $push($this->message(41, '/start utm_ig_ads', 8));
        $push($this->telegramCallback(41, 'set_language:ru', 9));
        $this->assertDatabaseHas('bot_utm_links', ['store_id' => 0, 'code' => 'ig_ads', 'clicks' => 1]);
        $this->assertDatabaseHas('bot_utm_visits', ['store_id' => 0, 'utm_id' => 1, 'user_id' => 41, 'is_new' => 1]);
        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 0, 'user_id' => 41, 'utm_id' => 1, 'pending_start' => 'course_1']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 41 && str_contains($request['text'], 'подпишитесь на каналы'));

        $memberStatus = 'member';
        $push($this->telegramCallback(41, 'check_sub', 10));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 41 && str_contains($request['text'], "Course\n\nDetails"));
    }

    public function test_promo_codes_apply_to_stars_and_web_checkout_including_100_percent(): void
    {
        $this->course(0, 1);
        $this->enableStarsPaymentSystem(0);
        $checkout = new CheckoutService(StoreDatabase::store(0), ...BotConfig::checkout('main'));
        $checkout->setPrice(1, 2500);
        $checkout->saveProvider('stripe', 'sk_live_fixture', 'whsec_fixture');

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();

        $push($this->telegramCallback(17, 'cb_promo_new', 1));
        $push($this->message(17, 'sale20', 2));
        $push($this->message(17, '20', 3));
        $push($this->telegramCallback(17, 'cb_promo_target:0', 4));
        $push($this->message(17, '2', 5));
        $push($this->message(17, '0', 6));
        $this->assertDatabaseHas('bot_promo_codes', ['store_id' => 0, 'code' => 'SALE20', 'percent' => 20, 'max_uses' => 2]);

        $push($this->telegramCallback(17, 'cb_promo_new', 7));
        $push($this->message(17, 'FREE100', 8));
        $push($this->message(17, '100', 9));
        $push($this->telegramCallback(17, 'cb_promo_target:0', 10));
        $push($this->message(17, '0', 11));
        $push($this->message(17, '0', 12));

        $push($this->telegramCallback(41, 'buy:1', 13));
        $push($this->telegramCallback(41, 'enter_promo:1', 14));
        $push($this->message(41, 'sale20', 15));
        $payload = DB::table('bot_orders')->where('user_id', 41)->where('promo_code', 'SALE20')->value('payload');
        $this->assertNotNull($payload);
        $this->assertDatabaseHas('bot_orders', ['payload' => $payload, 'stars' => 80, 'promo_code' => 'SALE20']);
        $push($this->telegramCallback(41, 'invoice:'.$payload, 16));
        $push(['update_id' => 17, 'pre_checkout_query' => [
            'id' => 'pre-sale', 'from' => ['id' => 41], 'currency' => 'XTR', 'total_amount' => 80, 'invoice_payload' => $payload,
        ]]);
        $paid = $this->message(41, '', 18);
        $paid['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 80, 'invoice_payload' => $payload, 'telegram_payment_charge_id' => 'stars-sale20'];
        $push($paid);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => 0, 'user_id' => 41, 'course_id' => 1]);
        $this->assertDatabaseHas('bot_promo_codes', ['code' => 'SALE20', 'uses' => 1]);

        $push($this->telegramCallback(42, 'enter_promo:1', 19));
        $push($this->message(42, 'FREE100', 20));
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => 0, 'user_id' => 42, 'source' => 'promo:FREE100']);
        $this->assertDatabaseHas('bot_promo_codes', ['code' => 'FREE100', 'uses' => 1]);

        $url = '/api/bot/checkout?checkout=course&store=main&course=1';
        $this->get($url.'&promo=SALE20')->assertOk()->assertSee('Stripe · 20.00 USD')->assertSee('SALE20');
        $freePage = $this->post($url, ['provider' => 'promo', 'agree' => '1', 'promo' => 'FREE100', 'prices' => ['PROMO' => '0']])->assertStatus(303);
        $this->get($freePage->headers->get('Location'))->assertOk()->assertSee('?start=claim_');
        $this->assertSame('paid', $checkout->order(1)['state']);
        $this->assertDatabaseHas('bot_promo_codes', ['code' => 'FREE100', 'uses' => 2]);
    }

    public function test_gift_subscriptions_and_donations_work_across_stars_web_and_test_mode(): void
    {
        $this->course(0, 1);
        $this->enableStarsPaymentSystem(0);
        DB::table('bot_automation_rules')->insert([
            'store_id' => 0, 'id' => 1, 'event' => 'purchase', 'course_id' => 1, 'delay_minutes' => 0,
            'kind' => 'message', 'value' => 'Gift welcome!', 'locale' => '*', 'enabled' => 1,
        ]);
        $checkout = new CheckoutService(StoreDatabase::store(0), ...BotConfig::checkout('main'));
        $checkout->setPrice(1, 1500);
        $checkout->saveProvider('stripe', 'sk_live_fixture', 'whsec_fixture');
        $checkout->saveProvider('test', 'test', '');

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();

        $push($this->telegramCallback(17, 'cb_gift_toggle:on', 1));
        $push($this->telegramCallback(17, 'cb_donate_toggle:on', 3));
        $push($this->telegramCallback(17, 'cb_donate_amounts', 4));
        $push($this->message(17, '25, 100', 5));

        $push($this->telegramCallback(41, 'gift_stars:1', 6));
        $giftPayload = DB::table('bot_orders')->where('user_id', 41)->value('payload');
        $push($this->telegramCallback(41, 'invoice:'.$giftPayload, 7));
        $push(['update_id' => 8, 'pre_checkout_query' => [
            'id' => 'pre-gift', 'from' => ['id' => 41], 'currency' => 'XTR', 'total_amount' => 100, 'invoice_payload' => $giftPayload,
        ]]);
        $giftPaid = $this->message(41, '', 9);
        $giftPaid['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 100, 'invoice_payload' => $giftPayload, 'telegram_payment_charge_id' => 'stars-gift'];
        $push($giftPaid);
        $starsGiftToken = DB::table('bot_gifts')->where('id', 1)->value('token');
        $this->assertDatabaseHas('bot_gifts', ['id' => 1, 'state' => 'active']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 41 && str_contains($request['text'], 'gift_'.$starsGiftToken));

        $webGift = $this->post('/api/bot/checkout?checkout=course&store=main&course=1&gift=1', [
            'provider' => 'test', 'agree' => '1', 'gift' => '1', 'prices' => ['TEST' => '0'],
        ])->assertStatus(303);
        $webGiftToken = DB::table('bot_gifts')->where('id', 2)->value('token');
        $this->get($webGift->headers->get('Location'))->assertOk()->assertSee('?start=gift_'.$webGiftToken);

        $push($this->message(55, '/start gift_'.$webGiftToken, 10));
        $push($this->telegramCallback(55, 'set_language:ru', 11));
        $this->assertDatabaseHas('bot_gifts', ['id' => 2, 'state' => 'claimed', 'claimed_by' => 55]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => 0, 'user_id' => 55, 'course_id' => 1, 'source' => 'gift:2']);
        $this->artisan('bot:tick')->assertSuccessful();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 55 && $request['text'] === 'Gift welcome!');

        $push($this->message(56, '/start gift_'.$webGiftToken, 12));
        $push($this->telegramCallback(56, 'set_language:ru', 13));
        $this->assertDatabaseMissing('bot_access_grants', ['store_id' => 0, 'user_id' => 56, 'course_id' => 1]);

        $push($this->telegramCallback(41, 'donate_stars:25', 14));
        $donatePayload = DB::table('bot_donations')->where('user_id', 41)->value('reference');
        $push(['update_id' => 15, 'pre_checkout_query' => [
            'id' => 'pre-donate', 'from' => ['id' => 41], 'currency' => 'XTR', 'total_amount' => 25, 'invoice_payload' => $donatePayload,
        ]]);
        $donatePaid = $this->message(41, '', 16);
        $donatePaid['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 25, 'invoice_payload' => $donatePayload, 'telegram_payment_charge_id' => 'stars-donate'];
        $push($donatePaid);
        $this->assertDatabaseHas('bot_donations', ['reference' => $donatePayload, 'state' => 'paid', 'amount' => 25]);

        $push($this->telegramCallback(41, 'donate_test', 17));
        $this->assertDatabaseHas('bot_donations', ['user_id' => 41, 'channel' => 'test', 'state' => 'paid']);

        $donateUrl = '/api/bot/checkout?checkout=donate&store=main';
        $this->get($donateUrl)->assertOk()->assertSee('Stripe · USD')->assertSee('Без оплаты (тест)');
        $donateStatus = $this->post($donateUrl, ['provider' => 'test', 'agree' => '1', 'amount' => '10.00'])->assertStatus(303);
        $this->get($donateStatus->headers->get('Location'))->assertOk()->assertSee('Спасибо за поддержку!');
    }

    public function test_forms_builder_collects_survey_and_text_answers_and_computes_analytics(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();

        $push($this->telegramCallback(17, 'cb_form_new', 1));
        $push($this->message(17, 'Анкета ученика', 2));
        $this->assertDatabaseHas('bot_forms', ['store_id' => 0, 'id' => 1, 'title' => 'Анкета ученика']);

        $push($this->telegramCallback(17, 'cb_form_q_choice:1', 3));
        $push($this->message(17, 'Ваш уровень?', 4));
        $push($this->message(17, "Новичок\nПрофи", 5));

        $push($this->telegramCallback(17, 'cb_form_q_text:1', 6));
        $push($this->message(17, 'Какая ваша цель?', 7));
        $this->assertDatabaseCount('bot_form_questions', 2);

        $push($this->message(41, '/start form_1', 8));
        $push($this->telegramCallback(41, 'set_language:ru', 9));
        $push($this->telegramCallback(41, 'form_ans:1', 10));
        $push($this->message(41, 'Освоить воронку', 11));

        $this->assertDatabaseCount('bot_form_submissions', 1);
        $answers = json_decode(DB::table('bot_form_submissions')->where('form_id', 1)->value('answers'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Профи', $answers[0]['answer']);
        $this->assertSame('Освоить воронку', $answers[1]['answer']);

        $push($this->telegramCallback(17, 'cb_form_stats:1.0', 12));
        $statsMessage = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === 17)->last()[0]->data();
        $this->assertStringContainsString("Анкета ученика\n\nВсего прохождений: 1", $statsMessage['text']);
        $this->assertStringContainsString('Профи: 1 (100%)', $statsMessage['text']);
        $this->assertStringContainsString('Освоить воронку', $statsMessage['text']);
        $quotes = array_values(array_filter($statsMessage['entities'] ?? [], static fn (array $e): bool => $e['type'] === 'blockquote'));
        $this->assertCount(1, $quotes);
        $utf16 = mb_convert_encoding($statsMessage['text'], 'UTF-16BE', 'UTF-8');
        $quotedText = mb_convert_encoding(substr($utf16, $quotes[0]['offset'] * 2, $quotes[0]['length'] * 2), 'UTF-8', 'UTF-16BE');
        $this->assertStringContainsString('Ваш уровень?', $quotedText);
        $this->assertStringContainsString('Профи', $quotedText);
        $this->assertStringContainsString('Освоить воронку', $quotedText);
        $this->assertSame('cb_form_export:1', $statsMessage['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/sendDocument'));

        $push($this->telegramCallback(17, 'cb_form_export:1', 13));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendDocument')
            && $r->isMultipart()
            && str_contains($r->body(), 'form_1_responses.txt')
            && str_contains($r->body(), 'Освоить воронку'));
    }

    public function test_bot_messages_support_all_13_slots_media_documents_links_preview_reset_and_selling_language(): void
    {
        $this->course(0, 1);
        $checkout = new CheckoutService(StoreDatabase::store(0), ...BotConfig::checkout('main'));
        $checkout->saveProvider('test', 'test', '');

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastKeyboard = function () {
            $keyboard = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->last()[0]['reply_markup']['inline_keyboard'];

            return array_column(array_merge(...$keyboard), 'callback_data');
        };

        $push($this->telegramCallback(17, 'cb_lang_set:en', 1));
        $push($this->telegramCallback(17, 'cb_lang_ask:off', 2));
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => 0, 'name' => 'default_language', 'value' => 'en']);

        $push($this->telegramCallback(17, 'cb_msgs:menu', 3));
        $this->assertSame([
            'cb_msg_slot:home_intro.en',
            'cb_msg_slot:tariff_plans.en',
            'cb_msg_slot:course_catalog.en',
            'cb_msg_slot:stars_offer.en',
            'cb_msg_slot:order_email.en',
            'cb_msg_slot:payment_received.en',
            'cb_msg_slot:support_intro.en',
            'cb_msg_slot:referral_intro.en',
            'cb_msg_slot:subscription_required.en',
            'cb_msg_slot:sales_unavailable.en',
            'cb_msg_slot:user_agreement.en',
            'cb_msg_slot:privacy_policy.en',
            'cb_msg_slot:public_offer.en',
            'cb_msg_slot:subscription_offer.en',
            'cb_msgs:langs',
            'cb_msgs:welcome',
            'cb_menu',
        ], $lastKeyboard());

        $push($this->telegramCallback(17, 'cb_msg_slot:home_intro.en', 4));
        $this->assertStringContainsString('— Статус: Включено', Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->last()[0]['text'] ?? '');
        $this->assertSame([
            'cb_msg_edit:home_intro.en',
            'cb_msg_reset:home_intro.en',
            'cb_msg_preview:home_intro.en',
            'cb_msg_toggle:home_intro.en',
            'cb_msgs:lang.en',
        ], $lastKeyboard());

        $push($this->telegramCallback(17, 'cb_msg_edit:home_intro.en', 5));
        $videoMsg = $this->message(17, '', 6);
        $videoMsg['message']['video'] = ['file_id' => 'video_welcome_123'];
        $push($videoMsg);
        $this->assertDatabaseHas('bot_bot_messages', [
            'store_id' => 0, 'locale' => 'en', 'slot' => 'home_intro', 'media_kind' => 'video', 'file_id' => 'video_welcome_123', 'body' => null,
        ]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 17
            && str_contains($request['text'], '— Медиа: Видео')
            && str_contains($request['text'], '— Сообщение: Стандартное'));
        $this->assertContains('cb_msg_del_media:home_intro.en', $lastKeyboard());

        $push($this->telegramCallback(17, 'cb_msg_preview:home_intro.en', 7));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendVideo')
            && $request['chat_id'] === 17
            && $request['video'] === 'video_welcome_123'
            && str_contains($request['caption'], 'Jogos courses'));

        $push($this->message(41, '/start', 8));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendVideo')
            && $request['chat_id'] === 41
            && $request['video'] === 'video_welcome_123'
            && str_contains($request['caption'], 'Jogos courses'));

        $push($this->telegramCallback(17, 'cb_msg_del_media:home_intro.en', 9));
        $this->assertDatabaseMissing('bot_bot_messages', ['store_id' => 0, 'locale' => 'en', 'slot' => 'home_intro']);

        $push($this->telegramCallback(17, 'cb_msg_edit:privacy_policy.en', 10));
        $push($this->message(17, 'https://bot.test/privacy.pdf', 11));
        $push($this->telegramCallback(17, 'cb_msg_edit:user_agreement.en', 12));
        $docMsg = $this->message(17, '', 13);
        $docMsg['message']['document'] = ['file_id' => 'doc_agreement_1'];
        $docMsg['message']['caption'] = 'Read user agreement';
        $push($docMsg);

        $push($this->message(41, '/terms', 14));
        $termsButtons = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->last()[0]['reply_markup']['inline_keyboard'];
        $this->assertContains('doc:user_agreement', array_column(array_merge(...$termsButtons), 'callback_data'));
        $this->assertContains('https://bot.test/privacy.pdf', array_column(array_merge(...$termsButtons), 'url'));

        $push($this->telegramCallback(41, 'doc:user_agreement', 15));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendDocument')
            && $request['chat_id'] === 41 && $request['document'] === 'doc_agreement_1' && $request['caption'] === 'Read user agreement');

        $this->get('/api/bot/checkout?checkout=course&store=main&course=1&lang=en')
            ->assertOk()
            ->assertSee('https://bot.test/privacy.pdf')
            ->assertSee('Пользовательское соглашение');
        $this->get('/api/bot/checkout?checkout=doc&store=main&slot=user_agreement&lang=en')
            ->assertOk()
            ->assertSee('Read user agreement')
            ->assertSee('?start=doc_user_agreement');

        // Disabling a legal slot hides its button from /terms and web checkout and skips doc: while preserving saved content
        $push($this->telegramCallback(17, 'cb_msg_toggle:privacy_policy.en', 160));
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => 0, 'name' => 'slot_disabled_privacy_policy', 'value' => '1']);
        $push($this->message(41, '/terms', 161));
        $termsAfterDisable = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->last()[0]['reply_markup']['inline_keyboard'];
        $this->assertNotContains('https://bot.test/privacy.pdf', array_column(array_merge(...$termsAfterDisable), 'url'));
        $this->get('/api/bot/checkout?checkout=course&store=main&course=1&lang=en')
            ->assertOk()
            ->assertDontSee('https://bot.test/privacy.pdf');
        $docCallsBefore = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 41)->count();
        $push($this->telegramCallback(41, 'doc:privacy_policy', 162));
        $docCallsAfter = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 41)->count();
        $this->assertSame($docCallsBefore, $docCallsAfter);
        $push($this->telegramCallback(17, 'cb_msg_toggle:privacy_policy.en', 163));
        $this->assertDatabaseMissing('bot_bot_settings', ['store_id' => 0, 'name' => 'slot_disabled_privacy_policy']);

        $push($this->telegramCallback(17, 'cb_msg_reset:privacy_policy.en', 16));
        $this->assertDatabaseMissing('bot_bot_messages', ['store_id' => 0, 'locale' => 'en', 'slot' => 'privacy_policy']);
    }

    public function test_seller_reply_menu_account_training_support_and_scoped_api_tokens(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot999:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 999, 'username' => 'seller_example']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();

        DB::table('bot_stores')->insert(['id' => 88]);
        $this->course(88, 1, 'Other seller course');

        $push($this->message(17, '/add_author 42', 1));
        $push($this->message(42, '/start', 2));
        $push($this->telegramCallback(42, 'acc_start_lang:ru', 20));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 42
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗂️ Мои проекты'
            && ($request['reply_markup']['keyboard'][1][1]['text'] ?? null) === '🤝 Поддержка');

        $push($this->message(42, '/connect', 3));
        $push($this->message(42, '999:token_of_a_sample_project', 4));
        $this->course(999, 1, 'My project course');
        DB::table('bot_external_orders')->insert([
            'store_id' => 999, 'id' => 1, 'reference' => 'ref-usd-1', 'claim_hash' => hash('sha256', 'claim-usd-1'),
            'course_id' => 1, 'course_title' => 'My project course', 'days' => 30, 'cents' => 2500,
            'provider' => 'stripe', 'gateway_id' => 'cs_1', 'state' => 'paid', 'created_at' => time(), 'paid_at' => time(),
        ]);
        DB::table('bot_external_order_context')->insert([
            'store_id' => 999, 'order_id' => 1, 'currency' => 'USD', 'locale' => 'en',
        ]);

        $push($this->message(42, '🗂️ Мои проекты', 5));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 42
            && str_contains($request['text'], '🗂 Проекты'));

        $push($this->message(42, '👤 Мой аккаунт', 6));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 42
            && str_contains($request['text'], 'Баланс: 0 $')
            && str_contains($request['text'], 'Оборот проектов: 25.00 $')
            && str_contains($request['text'], 'Партнёрский баланс: 0 $')
            && ! str_contains($request['text'], 'RUB'));

        $push($this->telegramCallback(42, 'acc_lang_set:km', 7));
        $push($this->telegramCallback(42, 'acc_tz_set:Europe/Kyiv', 8));
        $push($this->telegramCallback(42, 'acc_email', 9));
        $push($this->message(42, 'seller@example.com', 10));
        $this->assertDatabaseHas('bot_platform_authors', [
            'user_id' => 42, 'lang' => 'km', 'timezone' => 'Europe/Kyiv', 'email' => 'seller@example.com',
        ]);

        $push($this->telegramCallback(42, 'acc_api_gen', 11));
        $apiMessage = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 42)->last()[0]['text'];
        $this->assertSame(1, preg_match('/\bgm_[a-f0-9]{48}\b/', $apiMessage, $tokenMatch));
        $token = $tokenMatch[0];

        $this->getJson('/api/bot/stores/999/courses', ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonPath('data.0.title', 'My project course');
        $this->getJson('/api/bot/stores/88/courses', ['Authorization' => 'Bearer '.$token])->assertForbidden();
        $this->getJson('/api/bot/stores/0/courses', ['Authorization' => 'Bearer '.$token])->assertForbidden();

        $push($this->telegramCallback(42, 'acc_api_revoke', 12));
        $this->getJson('/api/bot/stores/999/courses', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();

        $push($this->message(42, '📚 ការបណ្តុះបណ្តាល', 13));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 42
            && str_contains($request['text'], BotLocale::adminText('km', 'training_title')));

        $push($this->message(42, '🤝 ជំនួយ', 14));
        $push($this->telegramCallback(42, 'support_write:0', 15));
        $push($this->message(42, 'Нужна помощь по подключению', 16));
        $this->assertDatabaseHas('bot_support_messages', ['store_id' => 0, 'sender_id' => 42, 'body' => 'Нужна помощь по подключению']);

        $push($this->telegramCallback(17, 'support_write:1', 17));
        $push($this->message(17, 'Здравствуйте, чем помочь?', 18));
        $this->artisan('bot:tick')->assertSuccessful();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 42 && str_contains($request['text'], 'Здравствуйте, чем помочь?'));
    }

    public function test_learner_reply_menu_subscriptions_account_timezone_email_and_support(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        $this->enableServiceNotifications();
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot999:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 999, 'username' => 'seller_example']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();

        $push($this->message(17, '/add_author 42', 1));
        $push($this->message(42, '/connect', 2));
        $push($this->message(42, '999:token_of_a_sample_project', 3));
        $project = DB::table('bot_projects')->where('id', 999)->first();
        $this->course(999, 1, 'Pro Course');
        $this->enableStarsPaymentSystem(999);
        DB::table('bot_bot_settings')->insert(['store_id' => 999, 'name' => 'terms', 'value' => 'https://bot.test/offer']);
        (new CheckoutService(StoreDatabase::store(999), ...BotConfig::checkout('999')))->saveProvider('test', 'test', '');

        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $pushProject($this->message(55, '/start', 1));
        $pushProject($this->telegramCallback(55, 'set_language:ru', 2));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 55
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗓️ Тарифные планы'
            && ($request['reply_markup']['keyboard'][0][1]['text'] ?? null) === '🗃️ Моя подписка'
            && ($request['reply_markup']['keyboard'][1][0]['text'] ?? null) === '👤 Мой аккаунт'
            && ($request['reply_markup']['keyboard'][1][1]['text'] ?? null) === '🤝 Поддержка');

        $pushProject($this->message(55, '🗃️ Моя подписка', 3));
        $emptySub = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertStringContainsString('— У Вас отсутствует активная подписка.', $emptySub['text']);
        $this->assertSame('catalog:0', $emptySub['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        $pushProject($this->message(55, '👤 Мой аккаунт', 4));
        $accountMsg = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertStringContainsString('Telegram ID: 55', $accountMsg['text']);
        $this->assertStringContainsString('Язык: 🇷🇺 Русский', $accountMsg['text']);
        $this->assertStringContainsString('Часовой пояс: UTC', $accountMsg['text']);
        $this->assertStringContainsString('Почта: Не указана', $accountMsg['text']);
        $this->assertStringContainsString('Уведомления: Включены', $accountMsg['text']);
        $this->assertSame('language', $accountMsg['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertSame('my_tz', $accountMsg['reply_markup']['inline_keyboard'][0][1]['callback_data']);
        $this->assertSame('my_email', $accountMsg['reply_markup']['inline_keyboard'][1][0]['callback_data']);
        $this->assertSame('notifications', $accountMsg['reply_markup']['inline_keyboard'][1][1]['callback_data']);

        $pushProject($this->telegramCallback(55, 'notifications', 201));
        $notifMenu = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertSame(['mute', 'my_account'], array_column(array_merge(...$notifMenu['reply_markup']['inline_keyboard']), 'callback_data'));
        $pushProject($this->telegramCallback(55, 'mute', 202));
        $pushProject($this->telegramCallback(55, 'my_account', 203));
        $mutedAccountMsg = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertStringContainsString('Уведомления: Выключены', $mutedAccountMsg['text']);
        $this->assertNotContains('donate', array_column(array_merge(...$mutedAccountMsg['reply_markup']['inline_keyboard']), 'callback_data'));
        $pushProject($this->telegramCallback(55, 'unmute', 204));

        // Enabling donations adds "💸 Донаты" right into 👤 Мой аккаунт with ← Назад returning to my_account
        $push($this->telegramCallback(17, "p{$project->id}|cb_donate_toggle:on", 205));
        $pushProject($this->message(55, '👤 Мой аккаунт', 207));
        $accountWithDonate = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertSame('donate', $accountWithDonate['reply_markup']['inline_keyboard'][2][0]['callback_data'] ?? null);
        $pushProject($this->telegramCallback(55, 'donate', 208));
        $donateMenuMsg = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertContains('my_account', array_column(array_merge(...$donateMenuMsg['reply_markup']['inline_keyboard']), 'callback_data'));
        $this->assertNotContains('menu', array_column(array_merge(...$donateMenuMsg['reply_markup']['inline_keyboard']), 'callback_data'));
        $pushProject($this->telegramCallback(55, 'donate_test', 209));
        $donateThanksMsg = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertSame(['my_account'], array_column(array_merge(...$donateThanksMsg['reply_markup']['inline_keyboard']), 'callback_data'));

        $pushProject($this->telegramCallback(55, 'my_tz', 5));
        $pushProject($this->telegramCallback(55, 'my_tz_input', 6));
        $pushProject($this->message(55, 'Invalid/Zone', 7));
        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 999, 'user_id' => 55, 'timezone' => null]);
        $pushProject($this->message(55, 'Europe/Kyiv', 8));
        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 999, 'user_id' => 55, 'timezone' => 'Europe/Kyiv']);

        $pushProject($this->telegramCallback(55, 'my_email', 9));
        $pushProject($this->message(55, 'not-an-email', 10));
        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 999, 'user_id' => 55, 'email' => null]);
        $pushProject($this->message(55, 'learner@example.com', 11));
        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 999, 'user_id' => 55, 'email' => 'learner@example.com']);

        $pushProject($this->telegramCallback(55, 'my_email', 12));
        $pushProject($this->message(55, '-', 13));
        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 999, 'user_id' => 55, 'email' => null]);

        $pushProject($this->telegramCallback(55, 'my_email', 14));
        $pushProject($this->message(55, 'learner@example.com', 15));

        $pushProject($this->telegramCallback(55, 'buy:1', 16));
        $payload = DB::table('bot_orders')->where('store_id', 999)->where('user_id', 55)->value('payload');
        $invoicesBefore = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendInvoice'))->count();
        $pushProject($this->telegramCallback(55, 'invoice:'.$payload, 17));
        $this->assertCount($invoicesBefore + 1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendInvoice')));
        $this->assertDatabaseHas('bot_orders', ['store_id' => 999, 'payload' => $payload, 'buyer_email' => 'learner@example.com']);

        $pushProject($this->telegramCallback(55, 'test_buy:1', 18));
        $pushProject($this->message(55, '🗃️ Моя подписка', 19));
        $activeSub = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertStringContainsString('Pro Course', $activeSub['text']);
        $this->assertMatchesRegularExpression('/\b(EET|EEST)\b/', $activeSub['text']);
        $this->assertSame(['course:1', 'catalog:0'], array_column(array_merge(...$activeSub['reply_markup']['inline_keyboard']), 'callback_data'));

        $pushProject($this->message(55, '🗓️ Тарифные планы', 20));
        $plansMsg = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertSame('course:1', $plansMsg['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        $pushProject($this->message(55, '🤝 Поддержка', 21));
        $supportMsg = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertSame('support_write:0', $supportMsg['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        $pushProject($this->telegramCallback(55, 'set_language:en', 22));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 55
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗓️ Plans'
            && ($request['reply_markup']['keyboard'][1][0]['text'] ?? null) === '👤 My Account');

        $pushProject($this->message(55, '👤 My Account', 23));
        $enAccount = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 55)->last()[0];
        $this->assertStringContainsString('👤 My Account', $enAccount['text']);
        $this->assertStringContainsString('Email: learner@example.com', $enAccount['text']);
    }

    public function test_platform_admin_and_new_self_service_sellers_receive_seller_menu_on_main_bot(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot888:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 888, 'username' => 'seller_77']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();

        $push($this->message(17, '/start', 1));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 17
            && $request['text'] === 'Выберите язык / Choose a language');
        $push($this->telegramCallback(17, 'acc_start_lang:ru', 11));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 17
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗂️ Мои проекты'
            && ($request['reply_markup']['keyboard'][0][1]['text'] ?? null) === '📚 Обучение'
            && ($request['reply_markup']['keyboard'][1][0]['text'] ?? null) === '👤 Мой аккаунт'
            && ($request['reply_markup']['keyboard'][1][1]['text'] ?? null) === '🤝 Поддержка'
            && ($request['reply_markup']['keyboard'][2][0]['text'] ?? null) === '🛡️ Админка');
        $push($this->message(17, '/start', 12));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 17
            && str_contains($request['text'], '🗂 Проекты'));
        $adminProjects = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 17)
            ->last()[0]['reply_markup']['inline_keyboard'];
        $adminProjectsCallbacks = array_merge(...array_map(fn (array $row) => array_column($row, 'callback_data'), $adminProjects));
        $this->assertNotContains('announcements', $adminProjectsCallbacks);
        $this->assertNotContains('menu', $adminProjectsCallbacks);

        $push($this->message(77, '/start', 2));
        $push($this->telegramCallback(77, 'set_language:ru', 3));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 77
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗂️ Мои проекты'
            && ($request['reply_markup']['keyboard'][0][1]['text'] ?? null) === '📚 Обучение'
            && ($request['reply_markup']['keyboard'][1][0]['text'] ?? null) === '👤 Мой аккаунт'
            && ($request['reply_markup']['keyboard'][1][1]['text'] ?? null) === '🤝 Поддержка');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 77
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗓️ Тарифные планы');

        $push($this->telegramCallback(77, 'connect_project', 4));
        $push($this->message(77, 'Школа 77', 5));
        $project = DB::table('bot_projects')->where('name', 'Школа 77')->first();
        $this->assertNotNull($project);
        $this->assertNull($project->bot_id);
        $push($this->telegramCallback(77, "p{$project->id}|connect_bot", 6));
        $push($this->message(77, '888:self_service_bot_token', 7));
        $project = DB::table('bot_projects')->where('id', $project->id)->first();
        $this->assertSame(888, (int) $project->bot_id);
        $this->assertDatabaseHas('bot_project_owners', ['project_id' => $project->id, 'user_id' => 77]);

        $push($this->message(77, '/start', 8));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 77
            && str_contains($request['text'], '🗂 Проекты')
            && ($request['reply_markup']['inline_keyboard'][0][0]['text'] ?? null) === '🗂 Школа 77');

        $this->postJson('/api/bot/telegram?project='.$project->route, $this->message(91, '/start', 1), [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $this->postJson('/api/bot/telegram?project='.$project->route, $this->telegramCallback(91, 'set_language:ru', 2), [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 91
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗓️ Тарифные планы'
            && ($request['reply_markup']['keyboard'][0][1]['text'] ?? null) === '🗃️ Моя подписка');

        $push($this->telegramCallback(17, 'menu', 10));
        $homeInline = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === 17)
            ->last()[0]['reply_markup']['inline_keyboard'];
        $this->assertSame(['language', 'platform_admin'], array_column($homeInline[2], 'callback_data'));
        $this->assertArrayNotHasKey(3, $homeInline);
    }

    public function test_seller_interface_language_switches_menus_and_bot_admin_screens(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot995:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 995, 'username' => 'intl_seller_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];

        $push($this->message(301, '/start', 1));
        $push($this->telegramCallback(301, 'set_language:en', 2));
        $this->assertDatabaseHas('bot_platform_authors', ['user_id' => 301, 'lang' => 'en']);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 301
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗂️ My projects'
            && ($request['reply_markup']['keyboard'][0][1]['text'] ?? null) === '📚 Training'
            && ($request['reply_markup']['keyboard'][1][0]['text'] ?? null) === '👤 My account'
            && ($request['reply_markup']['keyboard'][1][1]['text'] ?? null) === '🤝 Support');

        $projectsScreen = $lastFor(301);
        $this->assertStringContainsString('🗂 Projects', $projectsScreen['text']);
        $this->assertSame('🆕 Add', $projectsScreen['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);

        $push($this->message(301, '👤 My account', 3));
        $accountScreen = $lastFor(301);
        $this->assertStringContainsString('👤 My account', $accountScreen['text']);
        $this->assertStringContainsString('Language (interface): 🇬🇧 English', $accountScreen['text']);
        $this->assertSame(['🌐 Language', '🌐 Time zone'], array_column($accountScreen['reply_markup']['inline_keyboard'][0], 'text'));

        $push($this->telegramCallback(301, 'connect_project', 4));
        $this->assertStringContainsString('Enter a project name', $lastFor(301)['text']);
        $push($this->message(301, 'Intl School', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Intl School')->value('id');
        $this->assertGreaterThan(0, $projectId);
        $this->assertStringContainsString('Intl School', $lastFor(301)['text']);

        $push($this->telegramCallback(301, "p{$projectId}|connect_bot", 6));
        $this->assertStringContainsString('@BotFather', $lastFor(301)['text']);
        $push($this->message(301, '995:intl_seller_bot_token', 7));
        $connectedScreen = $lastFor(301);
        $this->assertSame(BotLocale::adminText('en', 'connect_success', ['username' => 'intl_seller_bot']), $connectedScreen['text']);
        $this->assertStringContainsString('Bot @intl_seller_bot connected.', $connectedScreen['text']);
        $this->assertSame('⚙️ Manage bot', $connectedScreen['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);

        $push($this->telegramCallback(301, "p{$projectId}|admin:0", 8));
        $cabinet = $lastFor(301);
        $this->assertStringContainsString(BotLocale::adminText('en', 'project_header_bot', ['name' => 'Intl School', 'username' => 'intl_seller_bot']), $cabinet['text']);
        $this->assertStringContainsString(BotLocale::adminText('en', 'admin_cabinet_title'), $cabinet['text']);
        $this->assertStringContainsString('Creator studio', $cabinet['text']);
        $this->assertStringContainsString('Products —', $cabinet['text']);
        $this->assertStringContainsString('Telegram Stars', $cabinet['text']);
        $this->assertSame(['📦 Products'], array_column($cabinet['reply_markup']['inline_keyboard'][0], 'text'));
        $this->assertSame(['🤖 My bot', '💳 Payment systems'], array_column($cabinet['reply_markup']['inline_keyboard'][1], 'text'));

        $push($this->telegramCallback(301, "p{$projectId}|cb_menu", 9));
        $this->assertStringContainsString('Manage bots, messages, traffic, protection, and monetization.', $lastFor(301)['text']);

        $push($this->telegramCallback(301, "p{$projectId}|cb_lang_set:es", 10));
        $sellingLangScreen = $lastFor(301);
        $this->assertStringContainsString('🌐 Course selling language', $sellingLangScreen['text']);
        $this->assertStringContainsString('🇪🇸 Español (es)', $sellingLangScreen['text']);

        $push($this->telegramCallback(301, "p{$projectId}|ext_cfg", 11));
        $this->assertStringContainsString('Payment systems', $lastFor(301)['text']);

        $push($this->telegramCallback(301, "p{$projectId}|cb_msgs:menu", 12));
        $this->assertStringContainsString('✉️ Bot messages', $lastFor(301)['text']);

        $push($this->telegramCallback(301, "p{$projectId}|new_product", 13));
        $this->assertSame('Enter product title (1 to 80 characters):', $lastFor(301)['text']);

        $push($this->telegramCallback(301, 'acc_lang_set:km', 14));
        $this->assertDatabaseHas('bot_platform_authors', ['user_id' => 301, 'lang' => 'km']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 301
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗂️ គម្រោងរបស់ខ្ញុំ');

        $push($this->message(301, '👤 គណនីរបស់ខ្ញុំ', 15));
        $this->assertStringContainsString('👤 គណនីរបស់ខ្ញុំ', $lastFor(301)['text']);

        $push($this->telegramCallback(301, "p{$projectId}|admin:0", 16));
        $this->assertStringContainsString(BotLocale::adminText('km', 'admin_cabinet_title'), $lastFor(301)['text']);

        foreach (array_keys(BotLocale::NAMES) as $locale) {
            $connected = BotLocale::adminText($locale, 'connect_success', ['username' => 'bot']);
            $this->assertStringContainsString(BotLocale::adminText($locale, 'btn_manage_bot'), $connected);
            $cabinetText = BotLocale::adminText($locale, 'admin_cabinet_title');
            $this->assertSame(6, substr_count($cabinetText, '•'));
            $this->assertStringContainsString('Telegram Stars', $cabinetText);
        }
    }

    public function test_connecting_bot_with_existing_webhook_shows_manual_delete_instructions(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot996:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 996, 'username' => 'existing_hook_bot']]),
            'api.telegram.org/bot996:*/getWebhookInfo' => Http::sequence()
                ->push(['ok' => true, 'result' => ['url' => 'https://other-service.example/hook']])
                ->push(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];

        $push($this->message(302, '/start', 1));
        $push($this->telegramCallback(302, 'set_language:uk', 2));
        $push($this->telegramCallback(302, 'connect_project', 3));
        $push($this->message(302, 'Школа з вебхуком', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Школа з вебхуком')->value('id');
        $push($this->telegramCallback(302, "p{$projectId}|connect_bot", 5));
        $push($this->message(302, '996:existing_hook_token_secret', 6));

        $this->assertDatabaseHas('bot_projects', ['id' => $projectId, 'bot_id' => null]);
        $warning = $lastFor(302);
        $this->assertSame(BotLocale::adminText('uk', 'connect_has_webhook'), $warning['text']);
        $this->assertStringContainsString('https://api.telegram.org/bot<TOKEN>/deleteWebhook', $warning['text']);
        $this->assertTrue($warning['link_preview_options']['is_disabled'] ?? false);
        $this->assertSame("p{$projectId}|admin:0", $warning['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $this->assertSame('projects', $warning['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);

        $push($this->message(302, '996:existing_hook_token_secret', 7));
        $this->assertDatabaseHas('bot_projects', ['id' => $projectId, 'bot_id' => 996, 'enabled' => 1]);
        $this->assertSame(
            BotLocale::adminText('uk', 'connect_success', ['username' => 'existing_hook_bot']),
            $lastFor(302)['text'],
        );

        foreach (array_keys(BotLocale::NAMES) as $locale) {
            $text = BotLocale::adminText($locale, 'connect_has_webhook');
            $this->assertStringContainsString('https://api.telegram.org/bot<TOKEN>/deleteWebhook', $text);
            $this->assertStringContainsString('{"ok":true}', $text);
        }
    }

    public function test_named_project_can_be_created_used_without_bot_renamed_and_relinked(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot997:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 997, 'username' => 'first_project_bot']]),
            'api.telegram.org/bot998:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 998, 'username' => 'second_project_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];

        $push($this->message(401, '/start', 1));
        $push($this->telegramCallback(401, 'set_language:ru', 2));
        $push($this->telegramCallback(401, 'connect_project', 3));
        $push($this->message(401, 'Дизайн-школа', 4));

        $project = DB::table('bot_projects')->where('name', 'Дизайн-школа')->first();
        $this->assertNotNull($project);
        $this->assertNull($project->bot_id);
        $this->assertSame(1, (int) $project->enabled);
        $projectId = (int) $project->id;

        $createdScreen = $lastFor(401);
        $this->assertSame(BotLocale::adminText('ru', 'project_created', ['name' => 'Дизайн-школа']), $createdScreen['text']);
        $this->assertSame("p{$projectId}|connect_bot", $createdScreen['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $this->assertSame("p{$projectId}|admin:0", $createdScreen['reply_markup']['inline_keyboard'][0][1]['callback_data'] ?? null);
        $this->assertSame('projects', $createdScreen['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);

        $push($this->telegramCallback(401, 'projects', 5));
        $this->assertSame('🗂 Дизайн-школа', $lastFor(401)['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);

        $push($this->telegramCallback(401, "p{$projectId}|admin:0", 6));
        $cabinet = $lastFor(401);
        $this->assertStringContainsString(BotLocale::adminText('ru', 'project_header_no_bot', ['name' => 'Дизайн-школа']), $cabinet['text']);
        $this->assertStringContainsString(BotLocale::adminText('ru', 'admin_cabinet_title'), $cabinet['text']);
        $this->assertSame('bold', $cabinet['entities'][0]['type'] ?? null);
        $this->assertSame(14, $cabinet['entities'][0]['length'] ?? null);
        $cabinetButtons = array_column(array_merge(...$cabinet['reply_markup']['inline_keyboard']), 'callback_data');
        $this->assertContains("p{$projectId}|project_settings", $cabinetButtons);
        $this->assertNotContains("p{$projectId}|disconnect", $cabinetButtons);
        $this->assertSame('📦 Продукты', $cabinet['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);
        $this->assertSame("p{$projectId}|products:0", $cabinet['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $this->assertCount(1, $cabinet['reply_markup']['inline_keyboard'][0]);

        $push($this->telegramCallback(401, "p{$projectId}|products:0", 205));
        $productsEmpty = $lastFor(401);
        $this->assertSame(BotLocale::adminText('ru', 'products_screen'), $productsEmpty['text']);
        $this->assertSame('bold', $productsEmpty['entities'][0]['type'] ?? null);
        $this->assertSame(0, $productsEmpty['entities'][0]['offset'] ?? null);
        $this->assertSame('🆕 Создать продукт', $productsEmpty['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);
        $this->assertSame("p{$projectId}|new_product", $productsEmpty['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $this->assertSame("p{$projectId}|admin:0", $productsEmpty['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);

        // Author creates a Product before connecting a bot, then creates dedicated Resources and lessons inside it.
        $push($this->telegramCallback(401, "p{$projectId}|new_product", 7));
        $push($this->message(401, 'Продукт без бота', 8));
        $prodCard = $lastFor(401);
        $this->assertStringContainsString('🗂 Проект: Дизайн-школа', $prodCard['text']);
        $this->assertStringContainsString('📚 Продукт: Продукт без бота', $prodCard['text']);
        $this->assertStringContainsString('— ID: prt_', $prodCard['text']);
        $this->assertStringContainsString('— Уведомления: 4', $prodCard['text']);

        $push($this->telegramCallback(401, "p{$projectId}|admin:0", 206));
        $cabinetAfterCreate = array_column(array_merge(...$lastFor(401)['reply_markup']['inline_keyboard']), 'callback_data');
        $this->assertNotContains("p{$projectId}|admin_product:1", $cabinetAfterCreate);

        $push($this->telegramCallback(401, "p{$projectId}|products:0", 207));
        $productsWithItem = $lastFor(401);
        $this->assertSame('Продукт без бота', $productsWithItem['reply_markup']['inline_keyboard'][1][0]['text'] ?? null);
        $this->assertSame("p{$projectId}|admin_product:1", $productsWithItem['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);

        // Inside Product -> Resources, author creates a Resource and adds lessons before connecting a bot.
        $push($this->telegramCallback(401, "p{$projectId}|prod_res_new:1", 9));
        $push($this->message(401, 'Основной курс', 208));
        $push($this->message(401, 'Описание ресурса', 209));
        $resCard = $lastFor(401);
        $this->assertStringStartsWith("Основной курс\n\nРесурс #1", $resCard['text']);
        $this->assertSame(['➕ Добавить Урок/Товар'], array_column($resCard['reply_markup']['inline_keyboard'][0], 'text'));
        $this->assertSame(['✏️ Редактировать материалы'], array_column($resCard['reply_markup']['inline_keyboard'][1], 'text'));
        $this->assertSame(['📝 Название', '📄 Описание'], array_column($resCard['reply_markup']['inline_keyboard'][2], 'text'));
        $this->assertSame(['⚡ Действия ресурса', '⛔ Удалить'], array_column($resCard['reply_markup']['inline_keyboard'][3], 'text'));
        $resKeyboard = $resCard['reply_markup']['inline_keyboard'];
        $this->assertSame(
            ["p{$projectId}|prod_resources:1.0", "p{$projectId}|admin_product:1"],
            array_column(end($resKeyboard), 'callback_data'),
        );
        $this->assertDatabaseHas('bot_courses', ['store_id' => $projectId, 'id' => 1, 'product_id' => 1, 'title' => 'Основной курс']);
        $this->assertDatabaseHas('bot_product_resources', ['store_id' => $projectId, 'product_id' => 1, 'course_id' => 1]);

        $push($this->telegramCallback(401, "p{$projectId}|rename_course:1", 210));
        $push($this->message(401, 'Курс по растяжке', 211));
        $this->assertDatabaseHas('bot_courses', ['store_id' => $projectId, 'id' => 1, 'title' => 'Курс по растяжке']);
        $push($this->telegramCallback(401, "p{$projectId}|desc_course:1", 212));
        $push($this->message(401, 'Обновлённое описание', 213));
        $this->assertDatabaseHas('bot_courses', ['store_id' => $projectId, 'id' => 1, 'description' => 'Обновлённое описание']);

        // Bot-dependent actions fail gracefully with a prompt to connect a bot.
        $push($this->telegramCallback(401, "p{$projectId}|cb_sub_add", 12));
        $this->assertSame(BotLocale::adminText('ru', 'bot_required_for_action'), $lastFor(401)['text']);
        $push($this->telegramCallback(401, "p{$projectId}|new_lesson:1", 13));
        $push($this->message(401, 'Урок 1', 14));
        $push($this->message(401, '0', 15));
        $push([
            'update_id' => 16,
            'message' => [
                'message_id' => 16,
                'photo' => [['file_id' => 'ctrl_photo_id']],
                'chat' => ['id' => 401, 'type' => 'private'],
                'date' => time(),
            ],
        ]);
        $this->assertSame(BotLocale::adminText('ru', 'bot_required_for_media'), $lastFor(401)['text']);
        $push($this->message(401, 'Текстовый урок без бота', 17));
        $this->assertDatabaseHas('bot_lessons', ['store_id' => $projectId, 'course_id' => 1, 'title' => 'Урок 1', 'body' => 'Текстовый урок без бота']);

        $push($this->telegramCallback(401, "p{$projectId}|prod_toggle:1", 215));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/answerCallbackQuery')
            && ($request['show_alert'] ?? false) === true
            && ($request['text'] ?? '') === 'Теперь продукт доступен для совершения оплаты всем клиентам.');

        // Manage connected bot inside "Мой бот -> Статус бота" and rename/delete inside "Настройка проекта".
        $push($this->telegramCallback(401, "p{$projectId}|cb_bots", 20));
        $botsEmpty = $lastFor(401);
        $this->assertSame(BotLocale::adminText('ru', 'cb_bots_project_empty', ['name' => 'Дизайн-школа']), $botsEmpty['text']);
        $this->assertSame("p{$projectId}|connect_bot", $botsEmpty['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $this->assertSame("p{$projectId}|cb_menu", $botsEmpty['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);
        $this->assertArrayNotHasKey(2, $botsEmpty['reply_markup']['inline_keyboard']);

        $push($this->telegramCallback(401, "p{$projectId}|project_settings", 200));
        $projectSettings = $lastFor(401);
        $this->assertStringStartsWith('⚙️ Настройка проекта «Дизайн-школа»', $projectSettings['text']);
        $this->assertSame('bold', $projectSettings['entities'][0]['type'] ?? null);
        $this->assertSame(0, $projectSettings['entities'][0]['offset'] ?? null);
        $this->assertSame("p{$projectId}|rename_project", $projectSettings['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $this->assertSame("p{$projectId}|disconnect", $projectSettings['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);
        $this->assertSame('🗑 Удалить проект', $projectSettings['reply_markup']['inline_keyboard'][1][0]['text'] ?? null);
        $this->assertSame("p{$projectId}|admin:0", $projectSettings['reply_markup']['inline_keyboard'][2][0]['callback_data'] ?? null);

        $push($this->telegramCallback(401, "p{$projectId}|rename_project", 201));
        $push($this->message(401, '/cancel', 202));
        $this->assertStringStartsWith('⚙️ Настройка проекта «Дизайн-школа»', $lastFor(401)['text']);

        $push($this->telegramCallback(401, "p{$projectId}|rename_project", 21));
        $push($this->message(401, 'Школа UX/UI', 22));
        $renamedMsg = $lastFor(401);
        $this->assertSame(BotLocale::adminText('ru', 'project_renamed', ['name' => 'Школа UX/UI']), $renamedMsg['text']);
        $this->assertSame("p{$projectId}|project_settings", $renamedMsg['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $push($this->telegramCallback(401, 'projects', 23));
        $this->assertSame('🗂 Школа UX/UI', $lastFor(401)['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);

        // Connect bot 997 to the project.
        $push($this->telegramCallback(401, "p{$projectId}|connect_bot", 24));
        $push($this->message(401, '997:first_bot_secret_token', 25));
        $this->assertDatabaseHas('bot_projects', ['id' => $projectId, 'name' => 'Школа UX/UI', 'bot_id' => 997, 'username' => 'first_project_bot', 'enabled' => 1]);
        $this->artisan("bot:webhook --project={$projectId}")->assertSuccessful();
        $this->artisan('bot:webhook --project=997')->assertSuccessful();

        $push($this->telegramCallback(401, "p{$projectId}|admin_product:1", 26));
        $publicId = (string) DB::table('bot_products')->where('store_id', $projectId)->where('id', 1)->value('public_id');
        $productLink = last(explode("\n", $lastFor(401)['text']));
        $this->assertStringContainsString("checkout=telegram&store={$projectId}&", $productLink);
        $this->get($productLink)->assertRedirect("https://t.me/first_project_bot?start={$publicId}");
        $this->get(str_replace($publicId, 'utm_other', $productLink))->assertNotFound();
        $this->assertDatabaseCount('bot_telegram_events', 1);

        $push($this->telegramCallback(401, "p{$projectId}|cb_bots", 27));
        $botsConnected = $lastFor(401);
        $this->assertSame(BotLocale::adminText('ru', 'cb_bots_project_connected', [
            'name' => 'Школа UX/UI',
            'username' => 'first_project_bot',
            'bot_id' => 997,
        ]), $botsConnected['text']);
        $this->assertSame("p{$projectId}|cb_menu", $botsConnected['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);
        $this->assertArrayNotHasKey(2, $botsConnected['reply_markup']['inline_keyboard']);

        // Disconnecting ONLY the bot keeps the project and its courses active, allowing another bot to connect.
        $push($this->telegramCallback(401, "p{$projectId}|disconnect_bot", 28));
        $push($this->telegramCallback(401, "p{$projectId}|disconnect_bot_confirm", 29));
        $this->assertDatabaseHas('bot_projects', ['id' => $projectId, 'name' => 'Школа UX/UI', 'bot_id' => null, 'enabled' => 1]);
        $this->assertDatabaseHas('bot_courses', ['store_id' => $projectId, 'id' => 1]);

        $push($this->telegramCallback(401, "p{$projectId}|connect_bot", 30));
        $push($this->message(401, '998:second_bot_secret_token', 31));
        $this->assertDatabaseHas('bot_projects', ['id' => $projectId, 'name' => 'Школа UX/UI', 'bot_id' => 998, 'username' => 'second_project_bot', 'enabled' => 1]);
        $this->get($productLink)->assertNotFound();
        $this->assertDatabaseCount('bot_telegram_events', 1);

        // Deleting the entire project disables it and frees the bot.
        $push($this->telegramCallback(401, "p{$projectId}|disconnect", 32));
        $this->assertSame("p{$projectId}|project_settings", $lastFor(401)['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);
        $push($this->telegramCallback(401, "p{$projectId}|disconnect_confirm", 33));
        $this->assertDatabaseHas('bot_projects', ['id' => $projectId, 'bot_id' => null, 'enabled' => 0]);

        foreach (array_keys(BotLocale::NAMES) as $locale) {
            foreach (['home_intro'] as $buyerKey) {
                $buyerText = BotLocale::text($locale, $buyerKey);
                $this->assertStringContainsString('Jogos', $buyerText);
                $this->assertStringNotContainsString('Goodman', $buyerText);
            }
            foreach (['projects_screen', 'disconnect_confirm_text', 'ann_intro', 'ann_body_hdr'] as $brandKey) {
                $brandText = BotLocale::adminText($locale, $brandKey, ['username' => 'bot']);
                $this->assertStringContainsString('Jogos', $brandText);
                $this->assertStringNotContainsString('Goodman', $brandText);
            }
            foreach ([
                'project_name_prompt', 'project_name_invalid', 'project_created', 'project_rename_prompt', 'project_renamed',
                'btn_connect_bot', 'btn_change_bot', 'btn_disconnect_bot', 'btn_rename_project', 'btn_to_bot_settings',
                'btn_project_settings', 'project_settings_screen', 'btn_products', 'products_screen', 'btn_to_products', 'btn_create_course',
                'project_header_bot', 'project_header_no_bot', 'connect_bot_busy', 'disconnect_bot_confirm_text',
                'disconnect_bot_done', 'disconnect_project_confirm_text', 'disconnect_project_done',
                'bot_required_for_action', 'bot_required_for_media', 'cb_bots_project_connected', 'cb_bots_project_empty',
            ] as $key) {
                $this->assertNotSame("bot_admin.{$key}", BotLocale::adminText($locale, $key));
            }
        }
    }

    public function test_products_section_lists_paginated_products_on_main_bot(): void
    {
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        for ($i = 1; $i <= 9; $i++) {
            DB::table('bot_products')->insert([
                'store_id' => 0, 'id' => $i, 'public_id' => "prt_test0000000000{$i}",
                'title' => "Продукт {$i}", 'published' => 1, 'created_at' => time(),
            ]);
        }
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];

        $push($this->message(17, '/admin', 1));
        $cabinet = $lastFor(17);
        $cabinetCallbacks = array_column(array_merge(...$cabinet['reply_markup']['inline_keyboard']), 'callback_data');
        $this->assertSame('products:0', $cabinet['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $this->assertNotContains('admin_product:9', $cabinetCallbacks);

        $push($this->telegramCallback(17, 'products:0', 2));
        $page0 = $lastFor(17);
        $this->assertSame(BotLocale::adminText('ru', 'products_screen'), $page0['text']);
        $this->assertSame('new_product', $page0['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
        $this->assertSame('Продукт 9', $page0['reply_markup']['inline_keyboard'][1][0]['text'] ?? null);
        $this->assertSame('Продукт 2', $page0['reply_markup']['inline_keyboard'][8][0]['text'] ?? null);
        $this->assertSame('products:1', $page0['reply_markup']['inline_keyboard'][9][0]['callback_data'] ?? null);
        $this->assertSame('admin:0', $page0['reply_markup']['inline_keyboard'][10][0]['callback_data'] ?? null);

        $push($this->telegramCallback(17, 'products:1', 3));
        $page1 = $lastFor(17);
        $this->assertSame('Продукт 1', $page1['reply_markup']['inline_keyboard'][1][0]['text'] ?? null);
        $this->assertSame('products:0', $page1['reply_markup']['inline_keyboard'][2][0]['callback_data'] ?? null);
        $this->assertSame('admin:0', $page1['reply_markup']['inline_keyboard'][3][0]['callback_data'] ?? null);
    }

    public function test_platform_admin_menu_consolidates_admin_tools_and_blocks_non_admins(): void
    {
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];

        DB::table('bot_stores')->insert(['id' => 5]);
        DB::table('bot_projects')->insert([
            'id' => 5,
            'name' => 'Assigned Bot',
            'bot_id' => 505,
            'username' => 'assigned_bot',
            'token' => 'tok',
            'route' => 'r505',
            'secret' => 's505',
            'enabled' => 1,
        ]);
        DB::table('bot_support_tickets')->insert([
            'store_id' => 0,
            'id' => 1,
            'user_id' => 77,
            'last_side' => 'customer',
            'updated_at' => time(),
        ]);

        $push($this->message(17, '/start', 1));
        $push($this->telegramCallback(17, 'acc_start_lang:ru', 2));
        $push($this->message(17, '🛡️ Админка', 3));

        $adminMsg = $lastFor(17);
        $this->assertStringContainsString('🛡️ Админка платформы', $adminMsg['text']);
        $this->assertSame('bold', $adminMsg['entities'][0]['type'] ?? null);
        $this->assertSame(0, $adminMsg['entities'][0]['offset'] ?? null);
        $this->assertStringContainsString('Активных проектов: 1', $adminMsg['text']);
        $this->assertStringContainsString('Открытых тикетов поддержки: 1', $adminMsg['text']);
        $this->assertSame(['announcements', 'admin_support_inbox'], array_column($adminMsg['reply_markup']['inline_keyboard'][0], 'callback_data'));
        $this->assertSame(['admin_add_author', 'admin_assign_author'], array_column($adminMsg['reply_markup']['inline_keyboard'][1], 'callback_data'));
        $this->assertSame(['admin_main_bot', 'admin_payment_systems'], array_column($adminMsg['reply_markup']['inline_keyboard'][2], 'callback_data'));

        $push($this->telegramCallback(17, 'announcements', 4));
        $this->assertSame('platform_admin', $lastFor(17)['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);

        $push($this->telegramCallback(17, 'admin_add_author', 5));
        $this->assertStringContainsString('Telegram ID автора', $lastFor(17)['text']);
        $push($this->message(17, '/cancel', 6));
        $this->assertStringContainsString('🛡️ Админка платформы', $lastFor(17)['text']);

        $push($this->telegramCallback(17, 'admin_add_author', 7));
        $push($this->message(17, '555', 8));
        $this->assertDatabaseHas('bot_platform_authors', ['user_id' => 555]);
        $this->assertSame('platform_admin', $lastFor(17)['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);

        $push($this->telegramCallback(17, 'admin_assign_author', 9));
        $push($this->message(17, '@assigned_bot 555', 10));
        $this->assertDatabaseHas('bot_project_owners', ['user_id' => 555]);

        $push($this->telegramCallback(17, 'admin_main_bot', 11));
        $this->assertStringContainsString('Кабинет автора', $lastFor(17)['text']);

        $push($this->telegramCallback(17, 'admin_support_inbox', 12));
        $this->assertStringContainsString('#1 ·', $lastFor(17)['reply_markup']['inline_keyboard'][0][0]['text'] ?? '');

        $push($this->telegramCallback(17, 'admin_payment_systems', 24));
        $this->assertStringContainsString('Платёжные системы', $lastFor(17)['text']);

        $push($this->message(77, '/start', 13));
        $push($this->telegramCallback(77, 'acc_start_lang:ru', 14));
        $push($this->message(77, '🛡️ Админка', 15));
        $push($this->telegramCallback(77, 'platform_admin', 16));
        $push($this->telegramCallback(77, 'announcements', 17));
        $push($this->telegramCallback(77, 'admin_add_author', 18));
        $push($this->telegramCallback(77, 'admin_assign_author', 19));
        $push($this->telegramCallback(77, 'admin_main_bot', 20));
        $push($this->telegramCallback(77, 'admin_support_inbox', 21));
        $push($this->telegramCallback(77, 'admin_payment_systems', 25));
        $push($this->message(77, '/add_author 999', 22));
        $push($this->message(77, '/announce', 23));

        $this->assertDatabaseMissing('bot_platform_authors', ['user_id' => 999]);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 77
            && (str_contains($request['text'], 'Админка платформы')
                || str_contains($request['text'], 'Кабинет автора')
                || str_contains($request['text'], 'Объявления для всех')));

        foreach (array_keys(BotLocale::NAMES) as $locale) {
            foreach ([
                'kb_admin', 'platform_admin_screen', 'btn_to_admin', 'btn_add_author',
                'btn_assign_author', 'btn_main_bot_studio', 'btn_main_bot_menu',
                'add_author_prompt', 'assign_author_prompt',
            ] as $key) {
                $this->assertNotSame("bot_admin.{$key}", BotLocale::adminText($locale, $key));
            }
        }
    }

    public function test_env_variables_use_project_agnostic_names(): void
    {
        config([
            'bot.tochka_client_id' => 'client-123',
            'bot.tochka_client_secret' => 'secret-456',
        ]);
        $this->assertSame('client-123', BotConfig::value('TOCHKA_CLIENT_ID'));
        $this->assertSame('secret-456', BotConfig::value('TOCHKA_CLIENT_SECRET'));

        $envExample = file_get_contents(base_path('.env.example'));
        $configFile = file_get_contents(config_path('bot.php'));
        $this->assertStringNotContainsString('GOODMAN_', $envExample);
        $this->assertStringNotContainsString('GOODMAN_', $configFile);

        foreach ([
            'BOT_TOKEN', 'SERVICE_BOT_TOKEN', 'SERVICE_CHAT_ID', 'ADMIN_IDS', 'SUPPORT',
            'TERMS_URL', 'TIMEZONE', 'WEBHOOK_URL', 'WEBHOOK_SECRET', 'CHECKOUT_URL',
            'PROJECT_KEY', 'API_TOKEN', 'TOCHKA_CLIENT_ID', 'TOCHKA_CLIENT_SECRET',
            'CURRENCY_API_KEY', 'STARS_USD_SELL_RATE_X1000',
        ] as $key) {
            $this->assertStringContainsString("{$key}=", $envExample);
            $this->assertStringContainsString("env('{$key}'", $configFile);
        }

        foreach (array_keys(BotLocale::NAMES) as $locale) {
            foreach (['projects_need_config', 'pay_need_checkout', 'pay_need_checkout_short', 'pay_test_bot_only'] as $textKey) {
                $this->assertStringNotContainsString('GOODMAN_', BotLocale::adminText($locale, $textKey));
            }
        }

        config(['app.url' => 'https://bot.test/', 'bot.webhook_url' => '', 'bot.checkout_url' => '']);
        $this->assertSame('https://bot.test/api/bot/telegram', BotConfig::webhookUrl());
        $this->assertSame('https://bot.test/api/bot/checkout', BotConfig::checkout('main')['baseUrl'] ?? null);
    }

    public function test_transferring_lesson_media_preserves_filename_and_deletes_temp_message(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot995:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 995, 'username' => 'sales_project_bot']]),
            'api.telegram.org/bot995:*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/bot123:example_key/getFile' => Http::response([
                'ok' => true,
                'result' => ['file_path' => 'documents/file_1.zip', 'file_size' => 12],
            ]),
            'api.telegram.org/file/bot123:example_key/documents/file_1.zip' => Http::response('zip-content', 200),
            'api.telegram.org/bot995:*/sendDocument' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 777, 'document' => ['file_id' => 'project_doc_file_id']],
            ]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();

        $push($this->message(405, '/start', 1));
        $push($this->telegramCallback(405, 'set_language:ru', 2));
        $push($this->telegramCallback(405, 'connect_project', 3));
        $push($this->message(405, 'Школа растяжки', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Школа растяжки')->value('id');
        $push($this->telegramCallback(405, "p{$projectId}|connect_bot", 5));
        $push($this->message(405, '995:sales_bot_token_secret', 6));

        $push($this->telegramCallback(405, "p{$projectId}|new_course", 7));
        $push($this->message(405, 'Курс по растяжке', 8));
        $push($this->message(405, 'Описание курса', 9));

        $push($this->telegramCallback(405, "p{$projectId}|new_lesson:1", 10));
        $push($this->message(405, 'Урок 1', 11));
        $push($this->message(405, '0', 12));
        $push([
            'update_id' => 13,
            'message' => [
                'message_id' => 13,
                'document' => ['file_id' => 'ctrl_zip_id', 'file_name' => 'Sora.zip'],
                'caption' => 'Архив к уроку',
                'chat' => ['id' => 405, 'type' => 'private'],
                'date' => time(),
            ],
        ]);

        $this->assertDatabaseHas('bot_lessons', [
            'store_id' => $projectId,
            'course_id' => 1,
            'title' => 'Урок 1',
            'kind' => 'document',
            'file_id' => 'project_doc_file_id',
            'body' => 'Архив к уроку',
        ]);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/bot995:sales_bot_token_secret/sendDocument')
            && str_contains($request->body(), 'filename="Sora.zip"'));

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/bot995:sales_bot_token_secret/deleteMessage')
            && $request['chat_id'] === 405
            && $request['message_id'] === 777);
    }

    public function test_products_tariffs_resources_notifications_and_buyer_checkout_flow(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot994:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 994, 'username' => 'flexpower_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/bot123:example_key/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/cover.jpg', 'file_size' => 24],
            ]),
            'api.telegram.org/file/bot123:example_key/photos/cover.jpg' => Http::response('img-bytes', 200),
            'api.telegram.org/bot994:*/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/cover.jpg', 'file_size' => 24],
            ]),
            'api.telegram.org/file/bot994:flexpower_secret_token/photos/cover.jpg' => Http::response('img-bytes', 200),
            'api.telegram.org/bot994:*/sendPhoto' => Http::response([
                'ok' => true, 'result' => ['message_id' => 555, 'photo' => [['file_id' => 'project_cover_photo_id']]],
            ]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];

        // Setup author + project "Flex Power" + connected bot @flexpower_bot + WayForPay
        $push($this->message(17, '/add_author 501', 1));
        $push($this->message(501, '/start', 2));
        $push($this->telegramCallback(501, 'set_language:ru', 3));
        $push($this->telegramCallback(501, 'connect_project', 4));
        $push($this->message(501, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(501, "p{$projectId}|connect_bot", 6));
        $push($this->message(501, '994:flexpower_secret_token', 7));
        $project = DB::table('bot_projects')->where('id', $projectId)->first();

        // Create Product #1 "Онлайн-курс по растяжке для начинающих"
        $push($this->telegramCallback(501, "p{$projectId}|new_product", 8));
        $push($this->message(501, 'Онлайн-курс по растяжке для начинающих', 9));
        $card = $lastFor(501);
        $this->assertStringContainsString('🗂 Проект: Flex Power', $card['text']);
        $this->assertStringContainsString('📚 Продукт: Онлайн-курс по растяжке для начинающих', $card['text']);
        $this->assertStringContainsString('— Уведомления: 4', $card['text']);
        $this->assertSame(['🗓 Тарифные планы', '📁 Ресурсы'], array_column($card['reply_markup']['inline_keyboard'][0], 'text'));
        $this->assertSame(['💡 Уведомления', '🔐 Статус: Закрытый'], array_column($card['reply_markup']['inline_keyboard'][1], 'text'));
        $this->assertSame(['💿 Добавить медиа', '📄 Добавить описание'], array_column($card['reply_markup']['inline_keyboard'][2], 'text'));
        $this->assertSame(['📝 Название', '🖥️ Предпросмотр'], array_column($card['reply_markup']['inline_keyboard'][3], 'text'));
        $this->assertSame(['⛔ Удалить'], array_column($card['reply_markup']['inline_keyboard'][4], 'text'));
        $this->assertSame(['← Назад'], array_column($card['reply_markup']['inline_keyboard'][5], 'text'));

        // Inside Product #1 -> Resources, create Resource #1 ("Курс по растяжке") & add lesson
        $push($this->telegramCallback(501, "p{$projectId}|prod_resources:1.0", 10));
        $push($this->telegramCallback(501, "p{$projectId}|prod_res_new:1", 11));
        $push($this->message(501, 'Курс по растяжке', 12));
        $push($this->message(501, 'Разминка и шпагат', 13));
        $push($this->telegramCallback(501, "p{$projectId}|new_lesson:1", 14));
        $push($this->message(501, 'Урок 1: Введение', 15));
        $push($this->message(501, '0', 16));
        $push($this->message(501, 'Текст первого урока', 17));
        $push($this->telegramCallback(501, "p{$projectId}|prod_resources:1.0", 18));
        $p1Res = $lastFor(501);
        $this->assertSame('📁 Курс по растяжке (1)', $p1Res['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);

        // Create Product #2 and verify Product #1 and Product #2 keep isolated per-product resources
        $push($this->telegramCallback(501, "p{$projectId}|new_product", 43));
        $push($this->message(501, 'Интенсив по осанке', 44));
        $push($this->telegramCallback(501, "p{$projectId}|prod_res_quick:2", 45));
        $push($this->message(501, 'Гайд по осанке', 46));
        $push($this->message(501, '0', 47));
        $push($this->message(501, 'Файл гайда', 48));
        $push($this->telegramCallback(501, "p{$projectId}|prod_resources:2.0", 49));
        $p2ResButtons = array_column(array_merge(...$lastFor(501)['reply_markup']['inline_keyboard']), 'text');
        $this->assertContains('📁 Интенсив по осанке (1)', $p2ResButtons);
        $this->assertNotContains('📁 Курс по растяжке (1)', $p2ResButtons);
        $push($this->telegramCallback(501, "p{$projectId}|admin_product:1", 50));
        $this->assertStringContainsString('— Ресурсы: 1', $lastFor(501)['text']);

        // Add media (cover photo transferred to project bot) & description
        $push($this->telegramCallback(501, "p{$projectId}|prod_media_add:1", 19));
        $push([
            'update_id' => 20,
            'message' => [
                'message_id' => 20,
                'photo' => [['file_id' => 'ctrl_cover_id']],
                'chat' => ['id' => 501, 'type' => 'private'],
                'date' => time(),
            ],
        ]);
        $push($this->telegramCallback(501, "p{$projectId}|prod_desc_add:1", 21));
        $push($this->message(501, 'Пошаговая программа растяжки для любого уровня.', 22));
        $updatedCard = $lastFor(501);
        $this->assertStringContainsString('— Медиа: Фото', $updatedCard['text']);
        $this->assertStringContainsString('— Описание: Добавлено', $updatedCard['text']);
        $this->assertSame(['💿 Удалить медиа', '📄 Удалить описание'], array_column($updatedCard['reply_markup']['inline_keyboard'][2], 'text'));

        // Connect Telegram Stars first, then add tariff folder & tariffs (Stars + VIP Stars + Free trial)
        $push($this->telegramCallback(501, "p{$projectId}|ps_create:stars", 80));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariffs:1.0.0", 23));
        $this->assertStringContainsString('Тарифный план включает в себя цену, валюту и период подписки', $lastFor(501)['text']);
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_new:1.0", 24));
        $this->assertSame(['Обычный тариф', 'Пробный период'], array_column($lastFor(501)['reply_markup']['inline_keyboard'][0], 'text'));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_kind:1.0.regular", 25));
        $push($this->message(501, 'Доступ к курсу по растяжке', 26));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_cur:XTR", 27));
        $push($this->message(501, '75', 28));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_days:1", 29));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariffs:1.0.0", 30));
        $this->assertSame('Доступ к курсу по растяжке | 1 дн. | 75 ⭐', $lastFor(501)['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);

        // Add 2nd Stars tariff (150 XTR for 30 days)
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_new:1.0", 31));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_kind:1.0.regular", 32));
        $push($this->message(501, 'Месяц в Telegram Stars', 33));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_cur:XTR", 34));
        $push($this->message(501, '150', 35));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_days:30", 36));

        // Add Folder and move Stars tariff into it
        $push($this->telegramCallback(501, "p{$projectId}|prod_folder_new:1", 37));
        $push($this->message(501, 'VIP-тарифы', 38));
        $push($this->telegramCallback(501, "p{$projectId}|tariff_folder_set:2.1", 39));
        $this->assertDatabaseHas('bot_tariffs', ['store_id' => $projectId, 'id' => 2, 'folder_id' => 1]);

        // Inspect Notifications menu & add custom notification
        $push($this->telegramCallback(501, "p{$projectId}|prod_notify:1.0", 40));
        $notifyScreen = $lastFor(501);
        $notifyButtons = array_column(array_merge(...$notifyScreen['reply_markup']['inline_keyboard']), 'text');
        $this->assertContains('Уведомление за 3 дня', $notifyButtons);
        $this->assertContains('Уведомление за 1 день', $notifyButtons);
        $this->assertContains('Конец подписки', $notifyButtons);
        $this->assertContains('Восстановление подписок', $notifyButtons);
        $this->assertContains('🆕 Добавить', $notifyButtons);

        // Open product -> verify alert popup + status update
        $push($this->telegramCallback(501, "p{$projectId}|prod_toggle:1", 41));
        $this->assertStringContainsString('Статус: Открытый', $lastFor(501)['text']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/answerCallbackQuery')
            && ($request['show_alert'] ?? false) === true
            && ($request['text'] ?? '') === 'Теперь продукт доступен для совершения оплаты всем клиентам.');

        // Buyer opens product via ?start=prt_... on project bot & pays via test mode / Stars / Web
        $publicId = (string) DB::table('bot_products')->where('store_id', $projectId)->where('id', 1)->value('public_id');
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $lastBuyer = fn (int $chatId) => Http::recorded(
            fn ($request) => (str_ends_with($request->url(), '/sendMessage') || str_ends_with($request->url(), '/sendPhoto'))
                && ($request->data()['chat_id'] ?? null) === $chatId,
        )->last()[0];

        $pushProject($this->message(601, '/start '.$publicId, 1));
        $pushProject($this->telegramCallback(601, 'set_language:ru', 2));
        $offerMsg = $lastBuyer(601);
        $this->assertSame('project_cover_photo_id', $offerMsg['photo'] ?? null);
        $this->assertStringContainsString('Онлайн-курс по растяжке для начинающих', $offerMsg['caption'] ?? '');
        $this->assertStringNotContainsString('Доступные ресурсы:', $offerMsg['caption'] ?? '');

        // Web checkout works for product + fiat tariff 3 (200 UAH via WayForPay)
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 3, 'product_id' => 1, 'folder_id' => null, 'kind' => 'regular',
            'title' => 'Веб-тариф UAH', 'currency' => 'UAH', 'amount' => 20000, 'days' => 1,
            'trial_days' => 0, 'trial_amount' => 0, 'enabled' => 1, 'sort_order' => 0, 'created_at' => time(),
        ]);
        $checkout = new CheckoutService(StoreDatabase::store($projectId), ...BotConfig::checkout((string) $projectId));
        $checkout->saveProvider('wayforpay', 'merchant_login', 'secret_key_for_wfp');
        $this->get("/api/bot/checkout?checkout=product&store={$projectId}&product=1&tariff=3")
            ->assertOk()
            ->assertSee('Онлайн-курс по растяжке для начинающих')
            ->assertSee('WayForPay · 200.00 UAH');

        // Buyer enrolls in product tariff 2 via Telegram Stars -> receives access to Course #1 & subscription record
        $pushProject($this->telegramCallback(601, 'buy_tariff:2', 3));
        $pushProject($this->telegramCallback(601, 'tariff_terms:2', 4));
        $pushProject($this->message(601, 'buyer601@example.com', 12206));
        $payload601 = (string) DB::table('bot_orders')->where('store_id', $projectId)->where('user_id', 601)->value('payload');
        $pushProject(['update_id' => 5, 'pre_checkout_query' => [
            'id' => 'pre-601', 'from' => ['id' => 601], 'currency' => 'XTR', 'total_amount' => 150, 'invoice_payload' => $payload601,
        ]]);
        $paid601 = $this->message(601, '', 6);
        $paid601['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 150, 'invoice_payload' => $payload601, 'telegram_payment_charge_id' => 'stars-601'];
        $pushProject($paid601);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 601, 'course_id' => 1]);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 601, 'product_id' => 1, 'tariff_id' => 2]);

        // Set subscription expiry to 2 days from now -> bot:tick delivers both 3-day notification (within window) once!
        DB::table('bot_product_subscriptions')->where('store_id', $projectId)->where('user_id', 601)->update([
            'expires_at' => time() + 2 * BotConfig::DAY,
        ]);
        $this->artisan('bot:tick')->assertSuccessful();
        $this->assertDatabaseHas('bot_product_notification_logs', ['store_id' => $projectId, 'user_id' => 601, 'notification_id' => 1]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 601
            && str_contains($request['text'], 'заканчивается через 3 дня'));

        // Re-running bot:tick does NOT duplicate already sent notification for same expiry cycle
        $countBefore = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 601 && str_contains($request['text'], 'заканчивается через 3 дня'))->count();
        $this->artisan('bot:tick')->assertSuccessful();
        $countAfter = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 601 && str_contains($request['text'], 'заканчивается через 3 дня'))->count();
        $this->assertSame($countBefore, $countAfter);

        // Add 2nd isolated resource to Product #1 & verify per-tariff resource selection and access gating
        $push($this->telegramCallback(501, "p{$projectId}|prod_res_new:1", 51));
        $push($this->message(501, 'Бонус-модуль', 52));
        $push($this->message(501, 'Дополнительные материалы к курсу', 53));

        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff:1", 54));
        $tariffCardAll = $lastFor(501);
        $this->assertStringContainsString('— Ресурсы: Все (2)', $tariffCardAll['text']);
        $this->assertContains('📁 Ресурсы', array_column(array_merge(...$tariffCardAll['reply_markup']['inline_keyboard']), 'text'));

        $push($this->telegramCallback(501, "p{$projectId}|tariff_res:1.0", 55));
        $push($this->telegramCallback(501, "p{$projectId}|tariff_res_toggle:1.1.0", 56));
        $tariffResScreen = $lastFor(501);
        $this->assertStringContainsString('Выбрано ресурсов: 1 из 2', $tariffResScreen['text']);
        $tariffResButtons = array_column(array_merge(...$tariffResScreen['reply_markup']['inline_keyboard']), 'text');
        $this->assertContains('✅ Курс по растяжке', $tariffResButtons);
        $this->assertContains('Бонус-модуль', $tariffResButtons);
        $this->assertContains('🌐 Все ресурсы продукта', $tariffResButtons);
        $this->assertDatabaseHas('bot_tariff_resources', ['store_id' => $projectId, 'tariff_id' => 1, 'course_id' => 1]);
        $this->assertDatabaseMissing('bot_tariff_resources', ['store_id' => $projectId, 'tariff_id' => 1, 'course_id' => 3]);

        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff:1", 57));
        $this->assertStringContainsString('— Ресурсы: 1 из 2', $lastFor(501)['text']);

        // Buyer sees and gets ONLY selected resources for Tariff #1, while unrestricted Tariff #2 shows all 2
        $pushProject($this->message(602, '/start '.$publicId, 10));
        $pushProject($this->telegramCallback(602, 'set_language:ru', 11));
        $pushProject($this->telegramCallback(602, 'tariff:1', 12));
        $tariff1OfferText = $lastBuyer(602)['text'] ?? '';
        $this->assertStringContainsString('• Курс по растяжке', $tariff1OfferText);
        $this->assertStringNotContainsString('• Бонус-модуль', $tariff1OfferText);

        $push($this->telegramCallback(501, "p{$projectId}|tariff_res_toggle:3.1.0", 81));
        $this->get("/api/bot/checkout?checkout=product&store={$projectId}&product=1&tariff=3")
            ->assertOk()
            ->assertSee('Курс по растяжке')
            ->assertDontSee('Бонус-модуль');

        $pushProject($this->telegramCallback(602, 'tariff:2', 13));
        $tariff2OfferText = $lastBuyer(602)['text'] ?? '';
        $this->assertStringContainsString('• Курс по растяжке', $tariff2OfferText);
        $this->assertStringContainsString('• Бонус-модуль', $tariff2OfferText);

        $pushProject($this->telegramCallback(602, 'buy_tariff:1', 101));
        $pushProject($this->telegramCallback(602, 'tariff_terms:1', 102));
        $pushProject($this->message(602, 'buyer602@example.com', 12279));
        $payload602 = (string) DB::table('bot_orders')->where('store_id', $projectId)->where('user_id', 602)->value('payload');
        $pushProject(['update_id' => 103, 'pre_checkout_query' => [
            'id' => 'pre-602', 'from' => ['id' => 602], 'currency' => 'XTR', 'total_amount' => 75, 'invoice_payload' => $payload602,
        ]]);
        $paid602 = $this->message(602, '', 104);
        $paid602['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 75, 'invoice_payload' => $payload602, 'telegram_payment_charge_id' => 'stars-602'];
        $pushProject($paid602);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 602, 'course_id' => 1]);
        $this->assertDatabaseMissing('bot_access_grants', ['store_id' => $projectId, 'user_id' => 602, 'course_id' => 3]);

        // Selecting "All product resources" marks all with ✅, and button is hidden when product has <= 1 resource
        $push($this->telegramCallback(501, "p{$projectId}|tariff_res_all:1", 58));
        $allCheckedButtons = array_column(array_merge(...$lastFor(501)['reply_markup']['inline_keyboard']), 'text');
        $this->assertContains('✅ Курс по растяжке', $allCheckedButtons);
        $this->assertContains('✅ Бонус-модуль', $allCheckedButtons);
        $this->assertNotContains('🌐 Все ресурсы продукта', $allCheckedButtons);
        $this->assertStringContainsString('Выбрано ресурсов: 2 из 2', $lastFor(501)['text']);
        $this->assertDatabaseHas('bot_tariff_resources', ['store_id' => $projectId, 'tariff_id' => 1, 'course_id' => 1]);
        $this->assertDatabaseHas('bot_tariff_resources', ['store_id' => $projectId, 'tariff_id' => 1, 'course_id' => 3]);
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff:1", 59));
        $this->assertStringContainsString('— Ресурсы: Все (2)', $lastFor(501)['text']);
        $push($this->telegramCallback(501, "p{$projectId}|tariff_res_all:3", 82));
        $this->get("/api/bot/checkout?checkout=product&store={$projectId}&product=1&tariff=3")
            ->assertOk()
            ->assertSee('Курс по растяжке')
            ->assertSee('Бонус-модуль');

        // Product #2 has only 1 resource -> "🌐 Все ресурсы продукта" must NOT appear
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_new:2.0", 60));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_kind:2.0.regular", 61));
        $push($this->message(501, 'Тариф осанки', 62));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_cur:FREE", 63));
        $push($this->telegramCallback(501, "p{$projectId}|prod_tariff_days:7", 64));
        $freeTariffId = (int) DB::table('bot_tariffs')->where('store_id', $projectId)->where('product_id', 2)->value('id');
        $push($this->telegramCallback(501, "p{$projectId}|tariff_res:{$freeTariffId}.0", 65));
        $singleResButtons = array_column(array_merge(...$lastFor(501)['reply_markup']['inline_keyboard']), 'text');
        $this->assertContains('Интенсив по осанке', $singleResButtons);
        $this->assertNotContains('🌐 Все ресурсы продукта', $singleResButtons);

        // Project product preview shows link to connected seller bot & works even while closed for owner/admin
        $push($this->telegramCallback(501, "p{$projectId}|prod_toggle:1", 66));
        $push($this->telegramCallback(501, "p{$projectId}|prod_preview:1", 67));
        $previewMsg = $lastFor(501);
        $this->assertStringContainsString('🗂 Проект: Flex Power', $previewMsg['text']);
        $this->assertStringContainsString('📚 Продукт: Онлайн-курс по растяжке для начинающих', $previewMsg['text']);
        $this->assertStringContainsString('Для предпросмотра перейдите в @flexpower_bot', $previewMsg['text']);
        $this->assertSame('Перейти в @flexpower_bot', $previewMsg['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);
        $this->assertSame("https://t.me/flexpower_bot?start=preview_{$publicId}", $previewMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);
        $this->assertSame("p{$projectId}|admin_product:1", $previewMsg['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null);

        $eventsBeforePreview = DB::table('bot_telegram_events')->count();
        $pushProject($this->message(501, '/start preview_'.$publicId, 15));
        $pushProject($this->telegramCallback(501, 'set_language:ru', 16));
        $this->assertDatabaseCount('bot_telegram_events', $eventsBeforePreview);
        $adminPreviewOffer = $lastBuyer(501);
        $this->assertSame('project_cover_photo_id', $adminPreviewOffer['photo'] ?? null);
        $this->assertStringContainsString('Онлайн-курс по растяжке для начинающих', $adminPreviewOffer['caption'] ?? '');
        $pushProject($this->telegramCallback(501, 'tariff:1', 17));
        $this->assertStringContainsString('Доступ к курсу по растяжке', $lastBuyer(501)['text'] ?? '');

        $pushProject($this->message(603, '/start preview_'.$publicId, 18));
        $pushProject($this->telegramCallback(603, 'set_language:ru', 19));
        $this->assertStringContainsString('недоступен или закрыт автором', $lastBuyer(603)['text'] ?? '');

        // Preview in a project without a connected bot asks to connect a bot
        $push($this->telegramCallback(501, 'connect_project', 68));
        $push($this->message(501, 'Проект без бота', 69));
        $noBotProjectId = (int) DB::table('bot_projects')->where('name', 'Проект без бота')->value('id');
        $push($this->telegramCallback(501, "p{$noBotProjectId}|new_product", 70));
        $push($this->message(501, 'Черновик продукта', 71));
        $push($this->telegramCallback(501, "p{$noBotProjectId}|prod_preview:1", 72));
        $noBotButtons = array_column(array_merge(...$lastFor(501)['reply_markup']['inline_keyboard']), 'callback_data');
        $this->assertContains("p{$noBotProjectId}|connect_bot", $noBotButtons);

        // Sending /start again in a connected project bot sends welcome + reply keyboard and immediately opens "🗓️ Тарифные планы" without old inline menu
        $pushProject($this->message(602, '/start', 20));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 602
            && $request['text'] === "👋 Добро пожаловать! Рады видеть вас в боте.\n\nℹ️ Бот создан с помощью сервиса — @jogos360bot"
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗓️ Тарифные планы');
        $projectStartScreen = $lastBuyer(602);
        $this->assertStringContainsString('Выбор продукта', $projectStartScreen['text'] ?? '');
        $this->assertStringNotContainsString('Главное меню', $projectStartScreen['text'] ?? '');
        $this->assertArrayNotHasKey('reply_markup', $projectStartScreen);

        $push($this->telegramCallback(501, "p{$projectId}|welcome_setting:welcome_ru", 73));
        $push($this->message(501, 'Добро пожаловать в Flex Power!', 74));
        $pushProject($this->message(602, '/start', 21));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 602
            && $request['text'] === "Добро пожаловать в Flex Power!\n\nℹ️ Бот создан с помощью сервиса — @jogos360bot");

        // Sending a photo+caption right on the message slot card saves immediately & preview delivers media to controller chat
        $push($this->telegramCallback(501, "p{$projectId}|cb_msg_slot:home_intro.ru", 75));
        $push([
            'update_id' => 76,
            'message' => [
                'message_id' => 76,
                'photo' => [['file_id' => 'ctrl_home_photo_id']],
                'caption' => 'Здравствуй мой друг!',
                'chat' => ['id' => 501, 'type' => 'private'],
                'date' => time(),
            ],
        ]);
        $this->assertDatabaseHas('bot_bot_messages', [
            'store_id' => $projectId,
            'locale' => 'ru',
            'slot' => 'home_intro',
            'media_kind' => 'photo',
            'file_id' => 'project_cover_photo_id',
            'body' => 'Здравствуй мой друг!',
        ]);
        $slotAfter = $lastFor(501);
        $this->assertStringContainsString('— Медиа: Фото', $slotAfter['text']);
        $this->assertStringContainsString('— Сообщение: Задано', $slotAfter['text']);

        $push($this->telegramCallback(501, "p{$projectId}|cb_msg_preview:home_intro.ru", 77));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/bot123:example_key/sendPhoto')
            && str_contains($request->body(), 'Здравствуй мой друг!'));

        // Custom home_intro media/caption still delivers cleanly without inline menu buttons, followed by Plans catalog (never admin:0)
        $pushProject($this->message(501, '/start', 22));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendPhoto')
            && ($request->data()['chat_id'] ?? null) === 501
            && ($request->data()['photo'] ?? null) === 'project_cover_photo_id'
            && ($request->data()['caption'] ?? null) === 'Здравствуй мой друг!'
            && ! isset($request->data()['reply_markup']));
        $ownerProjectHome = $lastBuyer(501);
        $this->assertStringContainsString('Выбор продукта', $ownerProjectHome['text'] ?? '');
        $this->assertArrayNotHasKey('reply_markup', $ownerProjectHome);

        $pushProject($this->message(501, '/admin', 23));
        $adminRedirect = $lastBuyer(501);
        $this->assertStringContainsString('управляющем боте @jogos360bot', $adminRedirect['text'] ?? '');
        $this->assertSame('https://t.me/jogos360bot', $adminRedirect['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);

        $pushProject($this->telegramCallback(501, 'admin:0', 24));
        $pushProject($this->message(602, '/admin', 25));
        $this->assertStringContainsString('Кабинет доступен авторам', $lastBuyer(602)['text'] ?? '');
    }

    public function test_project_bot_message_slots_show_defaults_edit_and_deliver_to_buyers(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        $memberStatus = 'left';
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot993:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 993, 'username' => 'msg_proj_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*/getChat' => Http::response([
                'ok' => true, 'result' => ['id' => -100777, 'type' => 'channel', 'title' => 'Club Channel', 'username' => 'club_channel'],
            ]),
            'api.telegram.org/*/getChatMember' => function ($request) use (&$memberStatus) {
                $userId = $request['user_id'] ?? 0;

                return Http::response([
                    'ok' => true,
                    'result' => ['status' => $userId === 993 ? 'administrator' : $memberStatus],
                ]);
            },
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];

        // Setup project, connected bot, product, Stars tariff & test mode
        $push($this->message(17, '/add_author 510', 1));
        $push($this->message(510, '/start', 2));
        $push($this->telegramCallback(510, 'set_language:ru', 3));
        $push($this->telegramCallback(510, 'connect_project', 4));
        $push($this->message(510, 'Клуб авторов', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Клуб авторов')->value('id');
        $push($this->telegramCallback(510, "p{$projectId}|connect_bot", 6));
        $push($this->message(510, '993:msg_proj_bot_secret_token_here', 7));
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $this->assertNotNull($project->secret);

        $push($this->telegramCallback(510, "p{$projectId}|new_product", 8));
        $push($this->message(510, 'Клубный продукт', 9));
        $push($this->telegramCallback(510, "p{$projectId}|prod_res_quick:1", 10));
        $push($this->message(510, 'Урок клуба', 11));
        $push($this->message(510, '0', 12));
        $push($this->message(510, 'Материалы клуба', 13));
        $push($this->telegramCallback(510, "p{$projectId}|ps_create:stars", 119));
        $push($this->telegramCallback(510, "p{$projectId}|prod_tariff_new:1.0", 14));
        $push($this->telegramCallback(510, "p{$projectId}|prod_tariff_kind:1.0.regular", 15));
        $push($this->message(510, 'Подписка на клуб', 16));
        $push($this->telegramCallback(510, "p{$projectId}|prod_tariff_cur:XTR", 17));
        $push($this->message(510, '75', 18));
        $push($this->telegramCallback(510, "p{$projectId}|prod_tariff_days:30", 19));

        // Verify all 14 slots show default text directly on card & can be edited right away
        $customSlots = [
            'home_intro' => ['👋 Приветствие', 'Привет от нашего проекта!'],
            'tariff_plans' => ['Тарифные планы', 'Выберите удобный тариф для доступа к материалам:'],
            'course_catalog' => ['Выбор продукта', 'Выбирайте подходящий продукт:'],
            'stars_offer' => ['Разовая оплата', 'Оплата :amount звёзд на срок :term.'],
            'order_email' => ['электронную почту', 'Укажите e-mail для чека:'],
            'payment_received' => ['Вам открыт доступ!', 'Доступ успешно активирован!'],
            'support_intro' => ['Поддержка', 'Напишите в нашу службу заботы:'],
            'referral_intro' => ['Реферальная программа', 'Пригласите друга и получите 20%.'],
            'subscription_required' => ['подпишитесь на каналы', 'Подпишитесь на канал проекта, чтобы продолжить.'],
            'sales_unavailable' => ['Продажи временно закрыты', 'Набор на этот продукт временно закрыт.'],
            'user_agreement' => ['Пользовательское соглашение', 'Текст соглашения проекта'],
            'privacy_policy' => ['Политика конфиденциальности', 'Текст политики конфиденциальности проекта'],
            'public_offer' => ['Публичная оферта', 'Текст публичной оферты проекта'],
            'subscription_offer' => ['Публичная оферта о подписке', 'Текст оферты о подписке проекта'],
        ];
        $updateId = 30;
        foreach ($customSlots as $slot => [$expectedDefault, $customBody]) {
            $push($this->telegramCallback(510, "p{$projectId}|cb_msg_slot:{$slot}.ru", $updateId++));
            $cardText = $lastFor(510)['text'] ?? '';
            $this->assertStringContainsString('Текст:', $cardText);
            $this->assertStringContainsString($expectedDefault, $cardText);

            $push($this->message(510, $customBody, $updateId++));
            $updatedText = $lastFor(510)['text'] ?? '';
            $this->assertStringContainsString('— Сообщение: Задано', $updatedText);
            $this->assertStringContainsString($customBody, $updatedText);
        }

        // Required channel uses custom subscription_required; closed product uses custom sales_unavailable
        $push($this->telegramCallback(510, "p{$projectId}|cb_sub_add", $updateId++));
        $push($this->message(510, '@club_channel', $updateId++));
        $push($this->telegramCallback(510, "p{$projectId}|cb_sub_toggle:on", $updateId++));

        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $lastBuyer = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];

        $pushProject($this->message(701, '/start', 1));
        $pushProject($this->telegramCallback(701, 'set_language:ru', 2));
        $this->assertStringContainsString('Подпишитесь на канал проекта, чтобы продолжить.', $lastBuyer(701)['text'] ?? '');

        $memberStatus = 'member';
        $pushProject($this->telegramCallback(701, 'check_sub', 3));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 701
            && ($request['text'] ?? '') === 'Привет от нашего проекта!'
            && ! isset($request['reply_markup']));
        $this->assertSame('Выбирайте подходящий продукт:', $lastBuyer(701)['text'] ?? '');

        $pushProject($this->telegramCallback(701, 'catalog:0', 4));
        $this->assertSame('Выбирайте подходящий продукт:', $lastBuyer(701)['text'] ?? '');

        $pushProject($this->telegramCallback(701, 'support', 5));
        $this->assertSame('Напишите в нашу службу заботы:', $lastBuyer(701)['text'] ?? '');

        // Closed product delivers custom sales_unavailable slot
        $pushProject($this->telegramCallback(701, 'product:1', 6));
        $this->assertSame('Набор на этот продукт временно закрыт.', $lastBuyer(701)['text'] ?? '');

        // Open product -> test Stars offer, all 4 legal documents, order_email, and payment_received
        $push($this->telegramCallback(510, "p{$projectId}|prod_toggle:1", $updateId++));
        $this->enableServiceNotifications();
        $pushProject($this->telegramCallback(701, 'buy_tariff:1', 7));
        $starsOfferMsg = $lastBuyer(701);
        $this->assertSame('Оплата 75 звёзд на срок 30 дн..', $starsOfferMsg['text'] ?? '');
        $legalCallbacks = array_column(array_merge(...$starsOfferMsg['reply_markup']['inline_keyboard']), 'callback_data');
        foreach (['doc:user_agreement', 'doc:privacy_policy', 'doc:public_offer', 'doc:subscription_offer'] as $cb) {
            $this->assertContains($cb, $legalCallbacks);
            $pushProject($this->telegramCallback(701, $cb, $updateId++));
        }
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 701 && $r['text'] === 'Текст соглашения проекта');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 701 && $r['text'] === 'Текст политики конфиденциальности проекта');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 701 && $r['text'] === 'Текст публичной оферты проекта');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 701 && $r['text'] === 'Текст оферты о подписке проекта');

        $pushProject($this->telegramCallback(701, 'tariff_terms:1', 8));
        $this->assertSame('Укажите e-mail для чека:', $lastBuyer(701)['text'] ?? '');

        $pushProject($this->message(701, 'buyer701@example.com', 9));
        $payload701 = (string) DB::table('bot_orders')->where('store_id', $projectId)->where('user_id', 701)->value('payload');
        $pushProject(['update_id' => 80, 'pre_checkout_query' => [
            'id' => 'pre-701', 'from' => ['id' => 701], 'currency' => 'XTR', 'total_amount' => 75, 'invoice_payload' => $payload701,
        ]]);
        $paid701 = $this->message(701, '', 81);
        $paid701['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 75, 'invoice_payload' => $payload701, 'telegram_payment_charge_id' => 'stars-701'];
        $pushProject($paid701);
        $this->assertSame('Доступ успешно активирован!', $lastBuyer(701)['text'] ?? '');

        // Preview referral_intro & verify web-checkout manual claim also uses custom payment_received slot
        $push($this->telegramCallback(510, "p{$projectId}|cb_msg_preview:referral_intro.ru", $updateId++));
        $this->assertSame('Пригласите друга и получите 20%.', $lastFor(510)['text'] ?? '');

        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 2, 'product_id' => 1, 'folder_id' => null, 'kind' => 'regular',
            'title' => 'Обычный веб-тариф', 'currency' => 'RUB', 'amount' => 50000, 'days' => 30,
            'trial_days' => 0, 'trial_amount' => 0, 'enabled' => 1, 'sort_order' => 0, 'created_at' => time(),
        ]);
        $checkout = new CheckoutService(StoreDatabase::store($projectId), ...BotConfig::checkout((string) $projectId));
        $checkout->saveProvider('manual', 'Реквизиты перевода', '');
        $order = $checkout->createTariffOrder(1, 2, 'manual', 50000, ['email' => 'club@example.com'], 'ru');
        parse_str((string) parse_url($order['statusUrl'], PHP_URL_QUERY), $q);
        $this->post('/api/bot/checkout?checkout=status&store='.$projectId.'&code='.$q['code'], ['transfer_reference' => 'ORDER-987654'])->assertStatus(303);
        $push($this->telegramCallback(510, "p{$projectId}|ext_manual_paid:1", $updateId++));
        $this->get('/api/bot/checkout?checkout=status&store='.$projectId.'&code='.$q['code'])->assertOk();
        $pushProject($this->message(702, '/start claim_'.$q['code'], 90));
        $pushProject($this->telegramCallback(702, 'set_language:ru', 91));
        $this->assertSame('Доступ успешно активирован!', $lastBuyer(702)['text'] ?? '');

        // Automation rule card has Delete button and safely cleans up both jobs and rule
        $push($this->telegramCallback(510, "p{$projectId}|new_rule:0", $updateId++));
        $push($this->telegramCallback(510, "p{$projectId}|rule_event:start", $updateId++));
        $push($this->message(510, '0', $updateId++));
        $push($this->telegramCallback(510, "p{$projectId}|rule_step:tag", $updateId++));
        $push($this->message(510, 'Покупатель', $updateId++));
        $push($this->telegramCallback(510, "p{$projectId}|rule_step:*", $updateId++));
        $pushProject($this->message(703, '/start', 92));
        $pushProject($this->telegramCallback(703, 'set_language:ru', 93));
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => $projectId, 'rule_id' => 1, 'user_id' => 703]);

        // Returning users (701 already started earlier, and 703 repeating /start) also trigger /start rules; preview links do not
        $pushProject($this->message(701, '/start', 192));
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => $projectId, 'rule_id' => 1, 'user_id' => 701]);
        $pushProject($this->message(703, '/start', 193));
        $this->assertSame(2, DB::table('bot_automation_jobs')->where('store_id', $projectId)->where('rule_id', 1)->where('user_id', 703)->count());
        $pushProject($this->message(701, '/start preview_prt_abcdefghijkl', 194));
        $this->assertSame(1, DB::table('bot_automation_jobs')->where('store_id', $projectId)->where('rule_id', 1)->where('user_id', 701)->count());

        $push($this->telegramCallback(510, "p{$projectId}|rule_info:1", $updateId++));
        $ruleButtons = array_column(array_merge(...$lastFor(510)['reply_markup']['inline_keyboard']), 'callback_data');
        $this->assertContains("p{$projectId}|rule_del:1", $ruleButtons);

        $push($this->telegramCallback(510, "p{$projectId}|rule_del:1", $updateId++));
        $confirmText = $lastFor(510)['text'] ?? '';
        $this->assertStringContainsString('Удалить действие', $confirmText);
        $this->assertContains("p{$projectId}|rule_del_yes:1", array_column(array_merge(...$lastFor(510)['reply_markup']['inline_keyboard']), 'callback_data'));

        $push($this->telegramCallback(510, "p{$projectId}|rule_del_yes:1", $updateId++));
        $this->assertDatabaseMissing('bot_automation_rules', ['store_id' => $projectId, 'id' => 1]);
        $this->assertDatabaseMissing('bot_automation_jobs', ['store_id' => $projectId, 'rule_id' => 1]);
        $this->assertStringContainsString('Автоматические сценарии для событий всего бота.', $lastFor(510)['text'] ?? '');

        // Reset home_intro: with 1 published product, /start skips "Выбор продукта" and opens Tariff Plans directly without "Каталог" button
        $push($this->telegramCallback(510, "p{$projectId}|cb_msg_reset:home_intro.ru", $updateId++));
        $pushProject($this->message(704, '/start', 94));
        $pushProject($this->telegramCallback(704, 'set_language:ru', 95));
        $buyerStartMsg = $lastBuyer(704);
        $buyerStartCallbacks = array_column(array_merge(...$buyerStartMsg['reply_markup']['inline_keyboard']), 'callback_data');
        $this->assertSame('Выберите удобный тариф для доступа к материалам:', $buyerStartMsg['text'] ?? '');
        $this->assertSame(['tariff:2', 'tariff:1'], $buyerStartCallbacks);
        $this->assertNotContains('catalog:0', $buyerStartCallbacks);
        $this->assertNotContains('mine:0', $buyerStartCallbacks);
        $this->assertNotContains('support', $buyerStartCallbacks);
        $this->assertNotContains('support_inbox:0', $buyerStartCallbacks);
        $this->assertNotContains('notifications', $buyerStartCallbacks);
        $this->assertNotContains('language', $buyerStartCallbacks);

        // Even project owner / support agent skips product selector with 1 product and sees no Catalog/Inbox buttons
        $pushProject($this->message(510, '/start', 195));
        $pushProject($this->telegramCallback(510, 'set_language:ru', 196));
        $ownerStartCallbacks = array_column(array_merge(...$lastBuyer(510)['reply_markup']['inline_keyboard']), 'callback_data');
        $this->assertSame(['tariff:2', 'tariff:1'], $ownerStartCallbacks);
        $this->assertNotContains('catalog:0', $ownerStartCallbacks);
        $this->assertNotContains('support_inbox:0', $ownerStartCallbacks);

        // Add Day 1..Day 29 lessons to Course #1 + a separate Resource #2 whose lesson unlocks on Day 1
        DB::table('bot_lessons')->insert([
            ['store_id' => $projectId, 'id' => 2, 'course_id' => 1, 'title' => 'День 1', 'delay_days' => 1, 'kind' => 'text', 'file_id' => null, 'body' => 'День 1 контент'],
            ['store_id' => $projectId, 'id' => 3, 'course_id' => 1, 'title' => 'День 29', 'delay_days' => 29, 'kind' => 'text', 'file_id' => null, 'body' => 'День 29 контент'],
        ]);
        $push($this->telegramCallback(510, "p{$projectId}|prod_res_new:1", $updateId++));
        $push($this->message(510, 'Бонус дня 1', $updateId++));
        $push($this->message(510, 'Откроется на второй день', $updateId++));
        $push($this->telegramCallback(510, "p{$projectId}|new_lesson:2", $updateId++));
        $push($this->message(510, 'Бонус день 1', $updateId++));
        $push($this->message(510, '1', $updateId++));
        $push($this->message(510, 'Текст бонуса 1 дня', $updateId++));

        foreach (array_keys(BotLocale::NAMES) as $locale) {
            foreach (['my_resources_intro', 'my_resources_empty', 'product_default_desc', 'resource_default_unlocked', 'resource_default_offer'] as $key) {
                $this->assertNotSame("bot.{$key}", BotLocale::text($locale, $key));
            }
        }
        // Reset tariff_plans slot so opening product with empty description uses friendly default text instead of custom slot text
        $push($this->telegramCallback(510, "p{$projectId}|cb_msg_reset:tariff_plans.ru", $updateId++));
        // Opening product with empty description uses friendly default text instead of a single dry title line
        $pushProject($this->telegramCallback(704, 'product:1', 96));
        $productOfferText = $lastBuyer(704)['text'] ?? '';
        $this->assertStringContainsString('Клубный продукт', $productOfferText);
        $this->assertStringContainsString('Ознакомьтесь с доступными тарифными планами ниже', $productOfferText);

        // Empty "🗃️ Моя подписка" before purchase shows no_active_subscription; once purchased, payment_received & mine:0 redirect cleanly to my_subs:0
        $pushProject($this->message(704, '🗃️ Моя подписка', 97));
        $emptySubText = $lastBuyer(704)['text'] ?? '';
        $this->assertStringContainsString('🗃️ Подписки', $emptySubText);
        $this->assertStringContainsString('У Вас отсутствует активная подписка', $emptySubText);

        // Reset payment_received slot so post-purchase delivers warm bold heading + "Обновлён раздел «🗃️ Моя подписка»"
        $push($this->telegramCallback(510, "p{$projectId}|cb_msg_reset:payment_received.ru", $updateId++));

        // Buyer buys on Day 0 via Telegram Stars -> receives warm bold post-purchase message linking to my_subs:0, sees Course #1 in 🗃️ Моя подписка while Day 1 resource stays hidden
        $pushProject($this->telegramCallback(704, 'buy_tariff:1', 98));
        $pushProject($this->telegramCallback(704, 'tariff_terms:1', 120));
        $payload704a = (string) DB::table('bot_orders')->where('store_id', $projectId)->where('user_id', 704)->value('payload');
        $pushProject($this->telegramCallback(704, 'invoice_skip:'.$payload704a, 121));
        $pushProject(['update_id' => 122, 'pre_checkout_query' => [
            'id' => 'pre-704a', 'from' => ['id' => 704], 'currency' => 'XTR', 'total_amount' => 75, 'invoice_payload' => $payload704a,
        ]]);
        $paid704a = $this->message(704, '', 123);
        $paid704a['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 75, 'invoice_payload' => $payload704a, 'telegram_payment_charge_id' => 'stars-704a'];
        $pushProject($paid704a);
        $paidNotice = $lastBuyer(704);
        $this->assertStringStartsWith("✅ Вам открыт доступ!\n\n", $paidNotice['text'] ?? '');
        $this->assertStringContainsString('Обновлён раздел «🗃️ Моя подписка»', $paidNotice['text'] ?? '');
        $this->assertSame('bold', $paidNotice['entities'][0]['type'] ?? null);
        $this->assertSame(0, $paidNotice['entities'][0]['offset'] ?? null);
        $this->assertSame(['my_subs:0'], array_column(array_merge(...$paidNotice['reply_markup']['inline_keyboard']), 'callback_data'));

        $pushProject($this->message(704, '🗃️ Моя подписка', 99));
        $day0SubsMsg = $lastBuyer(704);
        $day0SubsButtons = array_column(array_merge(...$day0SubsMsg['reply_markup']['inline_keyboard']), 'text');
        $this->assertStringContainsString('Доступные ресурсы:', $day0SubsMsg['text'] ?? '');
        $this->assertStringContainsString('• Клубный продукт', $day0SubsMsg['text'] ?? '');
        $this->assertSame(1, substr_count($day0SubsMsg['text'] ?? '', '⏳ Доступ открыт до '));
        $this->assertStringNotContainsString('Бонус дня 1', $day0SubsMsg['text'] ?? '');
        $this->assertContains('Клубный продукт', $day0SubsButtons);
        $this->assertNotContains('Бонус дня 1', $day0SubsButtons);
        $this->assertNotContains('menu', array_column(array_merge(...$day0SubsMsg['reply_markup']['inline_keyboard']), 'callback_data'));

        $pushProject($this->telegramCallback(704, 'course:1', 100));
        $this->assertStringContainsString('Все открытые материалы этого ресурса уже ждут вас внутри', $lastBuyer(704)['text'] ?? '');

        $pushProject($this->telegramCallback(704, 'learn:1.0', 101));
        $day0LessonsMsg = $lastBuyer(704);
        $day0LessonButtons = array_column(array_merge(...$day0LessonsMsg['reply_markup']['inline_keyboard']), 'text');
        $this->assertStringContainsString('Открыто материалов — 1', $day0LessonsMsg['text'] ?? '');
        $this->assertContains('Урок клуба', $day0LessonButtons);
        $this->assertNotContains('🔒 День 1', $day0LessonButtons);
        $this->assertNotContains('День 1', $day0LessonButtons);
        $this->assertNotContains('День 29', $day0LessonButtons);
        $this->assertContains('my_subs:0', array_column(array_merge(...$day0LessonsMsg['reply_markup']['inline_keyboard']), 'callback_data'));

        // Once 1 day passes, Day 1 unlocks in both 🗃️ Моя подписка (and legacy mine:0) and learn:1.0 while Day 29 stays hidden
        DB::table('bot_enrollments')->where('store_id', $projectId)->where('user_id', 704)->update([
            'started_at' => time() - BotConfig::DAY - 60,
        ]);
        $pushProject($this->telegramCallback(704, 'mine:0', 102));
        $day1Resources = array_column(array_merge(...$lastBuyer(704)['reply_markup']['inline_keyboard']), 'text');
        $this->assertContains('Бонус дня 1', $day1Resources);

        $pushProject($this->telegramCallback(704, 'learn:1.0', 103));
        $day1Lessons = array_column(array_merge(...$lastBuyer(704)['reply_markup']['inline_keyboard']), 'text');
        $this->assertContains('День 1', $day1Lessons);
        $this->assertNotContains('День 29', $day1Lessons);

        // Active future-day-only access shows scheduled wait message in 🗃️ Моя подписка instead of "no active subscription"
        DB::table('bot_access_grants')->where('store_id', $projectId)->where('user_id', 704)->where('course_id', 1)->update([
            'expires_at' => time() - 10,
        ]);
        DB::table('bot_enrollments')->where('store_id', $projectId)->where('user_id', 704)->where('course_id', 2)->update([
            'started_at' => time(),
        ]);
        DB::table('bot_access_grants')->where('store_id', $projectId)->where('user_id', 704)->where('course_id', 2)->update([
            'expires_at' => time() + 7 * BotConfig::DAY,
        ]);
        $pushProject($this->message(704, '🗃️ Моя подписка', 105));
        $futureOnlyMsg = $lastBuyer(704);
        $this->assertStringContainsString('Здесь вам будут доступны ресурсы по вашему тарифному плану.', $futureOnlyMsg['text'] ?? '');
        $this->assertStringNotContainsString('У Вас отсутствует активная подписка', $futureOnlyMsg['text'] ?? '');

        // Once all active access grants expire, 🗃️ Моя подписка reports no active subscription
        DB::table('bot_access_grants')->where('store_id', $projectId)->where('user_id', 704)->update([
            'expires_at' => time() - 10,
        ]);
        $pushProject($this->message(704, '🗃️ Моя подписка', 106));
        $expiredMsg = $lastBuyer(704);
        $this->assertStringContainsString('У Вас отсутствует активная подписка', $expiredMsg['text'] ?? '');
        $expiredResources = array_column(array_merge(...$expiredMsg['reply_markup']['inline_keyboard']), 'text');
        $this->assertNotContains('Клубный продукт', $expiredResources);
        $this->assertNotContains('Бонус дня 1', $expiredResources);

        // Adding and publishing a 2nd product restores "Выбор продукта" and "📚 Каталог" under product tariffs, while keeping cb_msg_toggle working
        $push($this->telegramCallback(510, "p{$projectId}|new_product", $updateId++));
        $push($this->message(510, 'Второй продукт', $updateId++));
        $push($this->telegramCallback(510, "p{$projectId}|prod_toggle:2", $updateId++));
        $pushProject($this->message(704, '/start', 107));
        $twoProductsStart = $lastBuyer(704);
        $this->assertSame('Выбирайте подходящий продукт:', $twoProductsStart['text'] ?? '');
        $this->assertSame(['product:2', 'product:1'], array_column(array_merge(...$twoProductsStart['reply_markup']['inline_keyboard']), 'callback_data'));
        $pushProject($this->telegramCallback(704, 'product:1', 112));
        $this->assertContains('catalog:0', array_column(array_merge(...$lastBuyer(704)['reply_markup']['inline_keyboard']), 'callback_data'));

        // Bot-wide message slot toggle: disabling "Выбор продукта" stops sending it on /start and catalog:0 across all languages
        $push($this->telegramCallback(510, "p{$projectId}|cb_msg_toggle:course_catalog.ru", $updateId++));
        $disabledCard = $lastFor(510);
        $this->assertStringContainsString('— Статус: Отключено', $disabledCard['text']);
        $this->assertContains('🟢 Включить', array_column(array_merge(...$disabledCard['reply_markup']['inline_keyboard']), 'text'));

        $push($this->telegramCallback(510, "p{$projectId}|cb_msgs:lang.en", $updateId++));
        $this->assertContains('⏸ Выбор продукта', array_column(array_merge(...$lastFor(510)['reply_markup']['inline_keyboard']), 'text'));

        $beforeStartMsgs = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 704)->count();
        $pushProject($this->message(704, '/start', 113));
        $afterStartMsgs = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 704)->count();
        $this->assertSame($beforeStartMsgs + 1, $afterStartMsgs);
        $this->assertStringContainsString('Добро пожаловать!', $lastBuyer(704)['text'] ?? '');
        $this->assertStringNotContainsString('Выбирайте подходящий продукт', $lastBuyer(704)['text'] ?? '');

        $beforeCatalogCalls = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 704)->count();
        $pushProject($this->telegramCallback(704, 'catalog:0', 108));
        $this->assertSame($beforeCatalogCalls, Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 704)->count());

        // Disabling order_email skips email step straight to Stars invoice; disabling payment_received skips post-purchase message
        $push($this->telegramCallback(510, "p{$projectId}|cb_msg_toggle:order_email.ru", $updateId++));
        $push($this->telegramCallback(510, "p{$projectId}|cb_msg_toggle:payment_received.ru", $updateId++));
        $invoicesBeforeSkip = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendInvoice'))->count();
        $pushProject($this->telegramCallback(704, 'buy_tariff:1', 109));
        $pushProject($this->telegramCallback(704, 'tariff_terms:1', 124));
        $this->assertCount($invoicesBeforeSkip + 1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendInvoice')));

        $payload704b = (string) DB::table('bot_orders')->where('store_id', $projectId)->where('user_id', 704)->orderByDesc('issued_at')->value('payload');
        $paidMsgsBefore = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 704)->count();
        $pushProject(['update_id' => 110, 'pre_checkout_query' => [
            'id' => 'pre-704b', 'from' => ['id' => 704], 'currency' => 'XTR', 'total_amount' => 75, 'invoice_payload' => $payload704b,
        ]]);
        $paid704b = $this->message(704, '', 125);
        $paid704b['message']['successful_payment'] = ['currency' => 'XTR', 'total_amount' => 75, 'invoice_payload' => $payload704b, 'telegram_payment_charge_id' => 'stars-704b'];
        $pushProject($paid704b);
        $this->assertSame($paidMsgsBefore, Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 704)->count());

        // Re-enabling "Выбор продукта" restores catalog delivery immediately
        $push($this->telegramCallback(510, "p{$projectId}|cb_msg_toggle:course_catalog.ru", $updateId++));
        $pushProject($this->message(704, '/start', 111));
        $this->assertSame('Выбирайте подходящий продукт:', $lastBuyer(704)['text'] ?? '');
    }

    public function test_display_style_vanishing_overwrites_screens_while_keeping_greeting_and_notifications(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        $nextMsgId = 1000;
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot992:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 992, 'username' => 'vanish_shop_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/bot123:example_key/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/cover.jpg', 'file_size' => 24],
            ]),
            'api.telegram.org/file/bot123:example_key/photos/cover.jpg' => Http::response('img-bytes', 200),
            'api.telegram.org/bot992:*/sendPhoto' => function () use (&$nextMsgId) {
                return Http::response([
                    'ok' => true,
                    'result' => [
                        'message_id' => ++$nextMsgId,
                        'photo' => [['file_id' => 'project_vanish_photo_id']],
                    ],
                ]);
            },
            'api.telegram.org/bot992:*/sendMessage' => function () use (&$nextMsgId) {
                return Http::response([
                    'ok' => true,
                    'result' => ['message_id' => ++$nextMsgId],
                ]);
            },
            'api.telegram.org/bot992:*/sendInvoice' => function () use (&$nextMsgId) {
                return Http::response([
                    'ok' => true,
                    'result' => ['message_id' => ++$nextMsgId],
                ]);
            },
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];

        // Seller sets up project with 1 product (with cover photo + Stars tariff) and configures "Исчезающий" display style
        $push($this->message(17, '/add_author 520', 1));
        $push($this->message(520, '/start', 2));
        $push($this->telegramCallback(520, 'set_language:ru', 3));
        $push($this->telegramCallback(520, 'connect_project', 4));
        $push($this->message(520, 'Студия Йоги', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Студия Йоги')->value('id');
        $push($this->telegramCallback(520, "p{$projectId}|connect_bot", 6));
        $push($this->message(520, '992:vanish_secret_token_here', 7));
        $project = DB::table('bot_projects')->where('id', $projectId)->first();

        $push($this->telegramCallback(520, "p{$projectId}|new_product", 8));
        $push($this->message(520, 'Йога для спины', 9));
        $push($this->telegramCallback(520, "p{$projectId}|prod_media_add:1", 10));
        $push([
            'update_id' => 11,
            'message' => [
                'message_id' => 11,
                'photo' => [['file_id' => 'ctrl_yoga_photo']],
                'chat' => ['id' => 520, 'type' => 'private'],
                'date' => time(),
            ],
        ]);
        $push($this->telegramCallback(520, "p{$projectId}|ps_create:stars", 31));
        $push($this->telegramCallback(520, "p{$projectId}|prod_tariff_new:1.0", 12));
        $push($this->telegramCallback(520, "p{$projectId}|prod_tariff_kind:1.0.regular", 13));
        $push($this->message(520, 'Базовый', 14));
        $push($this->telegramCallback(520, "p{$projectId}|prod_tariff_cur:XTR", 15));
        $push($this->message(520, '50', 16));
        $push($this->telegramCallback(520, "p{$projectId}|prod_tariff_days:30", 17));
        $push($this->telegramCallback(520, "p{$projectId}|prod_toggle:1", 18));
        $push($this->telegramCallback(520, "p{$projectId}|cb_msg_edit:public_offer.ru", 28));
        $push($this->message(520, 'Публичная оферта студии', 29));

        // My Bot -> Message style defaults to Sequential, can be switched to Vanishing and back
        $push($this->telegramCallback(520, "p{$projectId}|cb_menu", 19));
        $this->assertContains("p{$projectId}|cb_display", array_column(array_merge(...$lastFor(520)['reply_markup']['inline_keyboard']), 'callback_data'));

        $push($this->telegramCallback(520, "p{$projectId}|cb_display", 20));
        $defaultStyle = $lastFor(520);
        $this->assertStringContainsString('Текущий режим: 📜 Последовательный', $defaultStyle['text']);
        $this->assertContains('● 📜 Последовательный', array_column(array_merge(...$defaultStyle['reply_markup']['inline_keyboard']), 'text'));

        $push($this->telegramCallback(520, "p{$projectId}|cb_display_set:vanishing", 21));
        $vanishStyle = $lastFor(520);
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => $projectId, 'name' => 'display_style', 'value' => 'vanishing']);
        $this->assertStringContainsString('Текущий режим: ✨ Исчезающий', $vanishStyle['text']);
        $this->assertContains('● ✨ Исчезающий', array_column(array_merge(...$vanishStyle['reply_markup']['inline_keyboard']), 'text'));

        // Add scheduled start notification rule to verify push notifications stay sequential & never delete greeting/screen
        $push($this->telegramCallback(520, "p{$projectId}|new_rule:0", 22));
        $push($this->telegramCallback(520, "p{$projectId}|rule_event:start", 23));
        $push($this->message(520, '0', 24));
        $push($this->telegramCallback(520, "p{$projectId}|rule_step:message", 25));
        $push($this->message(520, 'Напоминание после старта!', 26));
        $push($this->telegramCallback(520, "p{$projectId}|rule_step:*", 27));

        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $nextMsgId = 1000;

        // Buyer /start -> language prompt (#1001), selects Russian -> #1001 deleted, greeting (#1002 anchored) + product cover (#1003 tracked) sent
        $pushProject($this->message(801, '/start', 1));
        $pushProject($this->telegramCallback(801, 'set_language:ru', 2, 1001));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/deleteMessage') && $r['chat_id'] === 801 && $r['message_id'] === 1001);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/sendMessage')
            && $r['chat_id'] === 801
            && str_contains($r['text'], 'Добро пожаловать!')
            && ($r['reply_markup']['keyboard'][0][0]['text'] ?? null) === '🗓️ Тарифные планы');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/sendPhoto')
            && ($r->data()['chat_id'] ?? null) === 801);

        // Clicking tariff (#1003 photo -> #1004 text): sends tariff card (#1004) and deletes cover photo (#1003), leaving greeting (#1002) untouched!
        $pushProject($this->telegramCallback(801, 'tariff:1', 3, 1003));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/deleteMessage') && $r['chat_id'] === 801 && $r['message_id'] === 1003);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/deleteMessage') && $r['chat_id'] === 801 && $r['message_id'] === 1002);

        // Clicking buy_tariff:1 (#1004 text -> text): edits #1004 in place via editMessageText without sending a new sendMessage
        $sendMsgCountBeforeEdit = Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/sendMessage') && $r['chat_id'] === 801)->count();
        $pushProject($this->telegramCallback(801, 'buy_tariff:1', 4, 1004));
        $this->assertSame($sendMsgCountBeforeEdit, Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/sendMessage') && $r['chat_id'] === 801)->count());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/editMessageText')
            && $r['chat_id'] === 801
            && $r['message_id'] === 1004
            && str_contains($r['text'], 'Оформление оплаты'));

        // Clicking back to product:1 (#1004 text -> #1005 photo): sends new photo (#1005) and deletes #1004
        $pushProject($this->telegramCallback(801, 'product:1', 5, 1004));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/deleteMessage') && $r['chat_id'] === 801 && $r['message_id'] === 1004);

        // Tapping reply keyboard "🗃️ Моя подписка" replaces #1005 cleanly below user's message with #1006
        $pushProject($this->message(801, '🗃️ Моя подписка', 6));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/deleteMessage') && $r['chat_id'] === 801 && $r['message_id'] === 1005);

        // Issuing Telegram Stars invoice clears active buyer screen (#1006)
        $pushProject($this->telegramCallback(801, 'tariff_terms:1', 7, 1006));
        $payload = DB::table('bot_orders')->where('store_id', $projectId)->where('user_id', 801)->value('payload');
        $pushProject($this->telegramCallback(801, 'invoice_skip:'.$payload, 10007, 1006));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/sendInvoice') && $r['chat_id'] === 801);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/deleteMessage') && $r['chat_id'] === 801 && $r['message_id'] === 1006);

        // Running bot:tick delivers scheduled push notification normally without deleting greeting (#1002)
        $this->artisan('bot:tick')->assertSuccessful();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/sendMessage')
            && $r['chat_id'] === 801
            && $r['text'] === 'Напоминание после старта!');
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/deleteMessage') && $r['chat_id'] === 801 && $r['message_id'] === 1002);

        // Switching back to "Последовательный" restores normal multi-message flow (no edits/deletes on navigation)
        $push($this->telegramCallback(520, "p{$projectId}|cb_display_set:sequential", 30));
        $editsBeforeSeq = Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/editMessageText'))->count();
        $deletesBeforeSeq = Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/deleteMessage'))->count();
        $pushProject($this->message(801, '👤 Мой аккаунт', 8));
        $pushProject($this->telegramCallback(801, 'notifications', 9));
        $this->assertSame($editsBeforeSeq, Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/editMessageText'))->count());
        $this->assertSame($deletesBeforeSeq, Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot992:vanish_secret_token_here/deleteMessage'))->count());
    }

    public function test_tariff_plans_slot_customization_and_delayed_delivery(): void
    {
        config(['bot.webhook_url' => 'https://bot.test/api/bot/telegram']);
        $sequence = 500;
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot994:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 994, 'is_bot' => true, 'username' => 'plans_delay_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/bot123:example_key/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/tariff.jpg', 'file_size' => 24],
            ]),
            'api.telegram.org/file/bot123:example_key/photos/tariff.jpg' => Http::response('img-bytes', 200),
            'api.telegram.org/bot994:*/sendPhoto' => function () use (&$sequence) {
                return Http::response([
                    'ok' => true,
                    'result' => [
                        'message_id' => ++$sequence,
                        'photo' => [['file_id' => 'project_tariff_photo_id']],
                    ],
                ]);
            },
            'api.telegram.org/*/send*' => function () use (&$sequence) {
                return Http::response(['ok' => true, 'result' => ['message_id' => ++$sequence]]);
            },
            'api.telegram.org/*/editMessageText' => Http::response(['ok' => true, 'result' => ['message_id' => $sequence]]),
            'api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 994, 'is_bot' => true, 'username' => 'plans_delay_bot']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];
        $inlineActions = fn ($message): array => array_values(array_filter(
            array_column(array_merge(...($message['reply_markup']['inline_keyboard'] ?? [[]])), 'callback_data'),
        ));

        $push($this->message(17, '/add_author 530', 1));
        $push($this->message(530, '/start', 2));
        $push($this->telegramCallback(530, 'set_language:ru', 3));
        $push($this->telegramCallback(530, 'connect_project', 4));
        $push($this->message(530, 'Тест тарифов', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Тест тарифов')->value('id');
        $push($this->telegramCallback(530, "p{$projectId}|connect_bot", 6));
        $push($this->message(530, '994:plans_delay_secret_token_here', 7));
        $project = DB::table('bot_projects')->where('id', $projectId)->first();

        // Single published product with a tariff
        $push($this->telegramCallback(530, "p{$projectId}|ps_create:stars", 39));
        $push($this->telegramCallback(530, "p{$projectId}|new_product", 8));
        $push($this->message(530, 'Основной продукт', 9));
        $push($this->telegramCallback(530, "p{$projectId}|prod_tariff_new:1.0", 10));
        $push($this->telegramCallback(530, "p{$projectId}|prod_tariff_kind:1.0.regular", 11));
        $push($this->message(530, 'Базовый', 12));
        $push($this->telegramCallback(530, "p{$projectId}|prod_tariff_cur:XTR", 13));
        $push($this->message(530, '50', 14));
        $push($this->telegramCallback(530, "p{$projectId}|prod_tariff_days:30", 15));
        $push($this->telegramCallback(530, "p{$projectId}|prod_toggle:1", 16));
        $push($this->telegramCallback(530, "p{$projectId}|cb_display_set:vanishing", 17));

        // Check tariff_plans slot in menu right after home_intro, non-disableable, and shows delay
        $push($this->telegramCallback(530, "p{$projectId}|cb_msgs:menu", 18));
        $menuActions = $inlineActions($lastFor(530));
        $this->assertSame("p{$projectId}|cb_msg_slot:tariff_plans.ru", $menuActions[1]);

        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_slot:tariff_plans.ru", 19));
        $cardMsg = $lastFor(530);
        $this->assertStringContainsString('— Статус: Включено', $cardMsg['text'] ?? '');
        $this->assertStringContainsString('— Задержка отправки: Сразу (0 мин.)', $cardMsg['text'] ?? '');
        $this->assertSame([
            "p{$projectId}|cb_msg_edit:tariff_plans.ru",
            "p{$projectId}|cb_msg_reset:tariff_plans.ru",
            "p{$projectId}|cb_msg_preview:tariff_plans.ru",
            "p{$projectId}|cb_msg_delay:tariff_plans.ru",
            "p{$projectId}|cb_msgs:lang.ru",
        ], $inlineActions($cardMsg));

        // Attempt to force cb_msg_toggle does NOT disable tariff_plans
        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_toggle:tariff_plans.ru", 20));
        $this->assertDatabaseMissing('bot_bot_settings', ['store_id' => $projectId, 'name' => 'slot_disabled_tariff_plans']);

        // Configure delay presets & custom integer minutes
        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_delay:tariff_plans.ru", 21));
        $this->assertSame([
            "p{$projectId}|cb_msg_delay_set:tariff_plans.ru.0",
            "p{$projectId}|cb_msg_delay_set:tariff_plans.ru.1440",
            "p{$projectId}|cb_msg_delay_set:tariff_plans.ru.4320",
            "p{$projectId}|cb_msg_delay_set:tariff_plans.ru.10080",
            "p{$projectId}|cb_msg_slot:tariff_plans.ru",
        ], $inlineActions($lastFor(530)));

        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_delay_set:tariff_plans.ru.1440", 22));
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => $projectId, 'name' => 'tariff_plans_delay_minutes', 'value' => '1440']);
        $this->assertStringContainsString('— Задержка отправки: 1 дн. (1440 мин.)', $lastFor(530)['text'] ?? '');

        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_delay:tariff_plans.ru", 23));
        $push($this->message(530, 'abc', 24));
        $this->assertStringContainsString('0 до 525600', $lastFor(530)['text'] ?? '');
        $push($this->message(530, '45', 25));
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => $projectId, 'name' => 'tariff_plans_delay_minutes', 'value' => '45']);
        $this->assertStringContainsString('— Задержка отправки: 45 мин.', $lastFor(530)['text'] ?? '');

        // Reset delay to 0 and configure custom text + link + photo for tariff_plans
        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_delay:tariff_plans.ru", 26));
        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_delay_set:tariff_plans.ru.0", 27));
        $this->assertDatabaseMissing('bot_bot_settings', ['store_id' => $projectId, 'name' => 'tariff_plans_delay_minutes']);

        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        // With default (uncustomized) slot & delay = 0, /start sends standard product offer right away
        $pushProject($this->message(900, '/start', 1));
        $pushProject($this->telegramCallback(900, 'set_language:ru', 2));
        $this->assertStringContainsString('Основной продукт', $lastFor(900)['text'] ?? '');

        // Now configure custom text + link + photo for tariff_plans
        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_slot:tariff_plans.ru", 28));
        $push($this->message(530, "https://example.com/tariffs\nВыберите удобный тариф для доступа:", 29));
        $photoMsg = $this->message(530, '', 30);
        $photoMsg['message']['photo'] = [['file_id' => 'tariff_cover_small'], ['file_id' => 'tariff_cover_big']];
        $push($photoMsg);

        // With delay = 0, /start sends welcome & immediately sends custom tariff_plans photo/text/link + tariffs
        $pushProject($this->message(901, '/start', 3));
        $pushProject($this->telegramCallback(901, 'set_language:ru', 4));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot994:plans_delay_secret_token_here/sendPhoto')
            && ! $r->isMultipart()
            && ($r->data()['chat_id'] ?? null) === 901
            && ($r->data()['caption'] ?? '') === 'Выберите удобный тариф для доступа:'
            && ($r->data()['reply_markup']['inline_keyboard'][0][0]['url'] ?? '') === 'https://example.com/tariffs'
            && ($r->data()['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? '') === 'tariff:1');

        // Enable 3-day delay (4320 min): /start greets buyer WITHOUT sending tariffs yet
        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_delay:tariff_plans.ru", 31));
        $push($this->telegramCallback(530, "p{$projectId}|cb_msg_delay_set:tariff_plans.ru.4320", 32));

        $pushProject($this->message(902, '/start', 10));
        $pushProject($this->telegramCallback(902, 'set_language:ru', 11));
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/bot994:plans_delay_secret_token_here/sendPhoto')
            && ! $r->isMultipart()
            && ($r->data()['chat_id'] ?? null) === 902);
        $dueAt = DB::table('bot_subscribers')->where('store_id', $projectId)->where('user_id', 902)->value('tariff_plans_due_at');
        $this->assertGreaterThan(time() + 4300 * 60, (int) $dueAt);

        // Before due time, tick does NOT send tariff_plans
        $this->artisan('bot:tick')->assertSuccessful();
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/bot994:plans_delay_secret_token_here/sendPhoto')
            && ! $r->isMultipart()
            && ($r->data()['chat_id'] ?? null) === 902);

        // When due time passes, tick delivers tariff_plans, clears due timestamp, tracks vanishing screen & QueueMonitor
        DB::table('bot_subscribers')->where('store_id', $projectId)->where('user_id', 902)->update(['tariff_plans_due_at' => time() - 5]);
        $this->artisan('bot:tick')->assertSuccessful();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot994:plans_delay_secret_token_here/sendPhoto')
            && ! $r->isMultipart()
            && ($r->data()['chat_id'] ?? null) === 902
            && ($r->data()['caption'] ?? '') === 'Выберите удобный тариф для доступа:');
        $this->assertNull(DB::table('bot_subscribers')->where('store_id', $projectId)->where('user_id', 902)->value('tariff_plans_due_at'));
        $this->assertDatabaseHas('bot_queue_logs', ['store_id' => $projectId, 'queue' => 'tariff_plans', 'status' => 'sent', 'user_id' => 902]);
        $this->assertDatabaseHas('bot_bot_settings', ['store_id' => $projectId, 'name' => 'buyer_screen_902']);

        // Muted buyer due tariff_plans is cleared & logged as skipped without sending
        DB::table('bot_subscribers')->insert(['store_id' => $projectId, 'user_id' => 903, 'lang' => 'ru', 'started_at' => time(), 'tariff_plans_due_at' => time() - 5]);
        DB::table('bot_muted_users')->insert(['store_id' => $projectId, 'user_id' => 903]);
        $this->artisan('bot:tick')->assertSuccessful();
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/bot994:plans_delay_secret_token_here/sendPhoto')
            && ! $r->isMultipart()
            && ($r->data()['chat_id'] ?? null) === 903);
        $this->assertNull(DB::table('bot_subscribers')->where('store_id', $projectId)->where('user_id', 903)->value('tariff_plans_due_at'));
        $this->assertDatabaseHas('bot_queue_logs', ['store_id' => $projectId, 'queue' => 'tariff_plans', 'status' => 'skipped', 'user_id' => 903]);
    }

    public function test_payment_systems_constructor_manages_manual_pay_and_multiple_currencies(): void
    {
        config(['app.url' => 'http://localhost', 'bot.webhook_url' => 'https://bot.test/api/bot/telegram', 'bot.checkout_url' => '']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot996:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 996, 'username' => 'manual_wizard_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/bot123:example_key/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/qr.jpg', 'file_size' => 20],
            ]),
            'api.telegram.org/file/bot123:example_key/photos/qr.jpg' => Http::response('qr-bytes', 200),
            'api.telegram.org/bot996:*/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/qr.jpg', 'file_size' => 20],
            ]),
            'api.telegram.org/file/bot996:manual_wizard_secret_token/photos/qr.jpg' => Http::response('qr-bytes', 200),
            'api.telegram.org/bot996:*/sendPhoto' => Http::response([
                'ok' => true, 'result' => ['message_id' => 601, 'photo' => [['file_id' => 'project_qr_photo_id']]],
            ]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];
        $callbacks = fn ($msg): array => array_values(array_filter(
            array_column(array_merge(...($msg['reply_markup']['inline_keyboard'] ?? [[]])), 'callback_data'),
        ));

        $push($this->message(17, '/add_author 540', 1));
        $push($this->message(540, '/start', 2));
        $push($this->telegramCallback(540, 'set_language:ru', 3));
        $push($this->telegramCallback(540, 'connect_project', 4));
        $push($this->message(540, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(540, "p{$projectId}|connect_bot", 6));
        $push($this->message(540, '996:manual_wizard_secret_token', 7));

        // Open Add Payment System menu -> shows Полуавтоматический платёж button
        $push($this->telegramCallback(540, "p{$projectId}|ps_add", 8));
        $addMenu = $lastFor(540);
        $this->assertSame(["p{$projectId}|ps_create:stars", "p{$projectId}|ps_create:manual", "p{$projectId}|ps_cat:crypto", "p{$projectId}|ps_cat:services", "p{$projectId}|ext_cfg"], $callbacks($addMenu));
        $this->assertSame('Полуавтоматический платёж', $addMenu['reply_markup']['inline_keyboard'][1][0]['text']);

        // Step 1: Enter display title shown to buyers
        $push($this->telegramCallback(540, "p{$projectId}|ps_create:manual", 9));
        $step1 = $lastFor(540);
        $this->assertStringContainsString('🆕 Добавление платёжной системы: Manual Pay', $step1['text']);
        $this->assertStringContainsString('Введите название способа оплаты, которое будет отображаться для клиентов:', $step1['text']);
        $this->assertSame(["p{$projectId}|ps_add"], $callbacks($step1));
        $push($this->message(540, "Первая\nВторая строка", 10));
        $this->assertStringContainsString('от 1 до 60 символов', $lastFor(540)['text']);
        $push($this->message(540, 'Оплатить Укр. картой', 11));

        // Step 2: Enter payment details (validates non-empty text, shows card & crypto examples)
        $step2 = $lastFor(540);
        $this->assertStringContainsString('🆕 Добавление платёжной системы: Manual Pay', $step2['text']);
        $this->assertStringContainsString('Пример (карта):', $step2['text']);
        $this->assertStringContainsString('Сеть: TRC20', $step2['text']);
        $this->assertStringContainsString('Введите данные для совершения платежа:', $step2['text']);
        $this->assertSame(["p{$projectId}|ps_add"], $callbacks($step2));

        $push($this->message(540, "Банк: ПриватБанк\nКарта: 4149 0000 1111 2222", 12));

        // Step 3: Select primary currency from full 4-column palette -> creates bot_payment_systems row and opens card
        $step3 = $lastFor(540);
        $kb = $step3['reply_markup']['inline_keyboard'];
        $this->assertSame(['🇺🇸 USD', '🇪🇺 EUR', '🇺🇦 UAH', '🇰🇿 KZT'], array_column($kb[0], 'text'));
        $this->assertSame(['🇦🇲 AMD', '🇵🇱 PLN', '🇹🇯 TJS', '🇬🇪 GEL'], array_column($kb[2], 'text'));
        $this->assertSame(['🇯🇵 JPY', '🇹🇷 TRY', 'RUB', '🇧🇷 BRL'], array_column($kb[3], 'text'));
        $this->assertSame(['BTC', 'ETH'], array_slice(array_column($kb[6], 'text'), 2));
        $this->assertSame(['SOL', 'BLKSWN', '⭐ XTR'], array_column($kb[10], 'text'));
        $this->assertContains("p{$projectId}|ps_cur_new:UAH", $callbacks($step3));
        $this->assertContains("p{$projectId}|ps_cur_new:USD", $callbacks($step3));
        $this->assertContains("p{$projectId}|ps_cur_new:USDT", $callbacks($step3));
        $this->assertContains("p{$projectId}|ps_cur_new:XTR", $callbacks($step3));
        $push($this->telegramCallback(540, "p{$projectId}|ps_cur_new:UAH", 13));

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->first();
        $this->assertNotNull($ps);
        $this->assertSame('manual', $ps->provider);
        $this->assertSame('Оплатить Укр. картой', $ps->title);
        $this->assertSame('UAH', $ps->default_currency);
        $this->assertSame(['UAH'], json_decode($ps->currencies, true));
        $this->assertStringContainsString('4149 0000 1111 2222', (string) $ps->details);

        $card = $lastFor(540);
        $this->assertStringContainsString('💳 Платёжная система: Manual Pay', $card['text']);
        $this->assertStringContainsString('— Название: Оплатить Укр. картой', $card['text']);
        $this->assertStringContainsString('— Медиа: Отсутствует', $card['text']);
        $this->assertStringContainsString("Реквизиты:\nБанк: ПриватБанк\nКарта: 4149 0000 1111 2222", $card['text']);
        $this->assertSame([
            "p{$projectId}|ps_media_add:{$ps->id}",
            "p{$projectId}|ps_preview:{$ps->id}",
        ], array_column($card['reply_markup']['inline_keyboard'][2], 'callback_data'));
        $this->assertSame([
            "p{$projectId}|ps_rename:{$ps->id}",
            "p{$projectId}|ps_details:{$ps->id}",
            "p{$projectId}|ps_cur_add:{$ps->id}",
            "p{$projectId}|ps_cur_del:{$ps->id}",
            "p{$projectId}|ps_media_add:{$ps->id}",
            "p{$projectId}|ps_preview:{$ps->id}",
            "p{$projectId}|ps_del:{$ps->id}",
            "p{$projectId}|ext_cfg",
        ], $callbacks($card));

        // Preview shows buyer-facing payment instructions with details and back button
        $push($this->telegramCallback(540, "p{$projectId}|ps_preview:{$ps->id}", 40));
        $previewMsg = $lastFor(540);
        $this->assertStringContainsString('Оплатить Укр. картой', $previewMsg['text']);
        $this->assertStringContainsString('4149 0000 1111 2222', $previewMsg['text']);
        $this->assertStringContainsString('10 UAH', $previewMsg['text']);
        $this->assertSame(["p{$projectId}|ps_view:{$ps->id}"], $callbacks($previewMsg));

        // Edit details -> updates stored details
        $push($this->telegramCallback(540, "p{$projectId}|ps_details:{$ps->id}", 14));
        $push($this->message(540, "Monobank\n5375 4111 2222 3333", 15));
        $this->assertDatabaseHas('bot_payment_systems', [
            'store_id' => $projectId, 'id' => $ps->id, 'details' => "Monobank\n5375 4111 2222 3333",
        ]);

        // Add USDT & XTR currencies -> supports multiple fiat, crypto & Stars manually
        $push($this->telegramCallback(540, "p{$projectId}|ps_cur_add:{$ps->id}", 16));
        $this->assertContains("p{$projectId}|ps_cur_add_pick:{$ps->id}.USD", $callbacks($lastFor(540)));
        $this->assertContains("p{$projectId}|ps_cur_add_pick:{$ps->id}.USDT", $callbacks($lastFor(540)));
        $push($this->telegramCallback(540, "p{$projectId}|ps_cur_add_pick:{$ps->id}.USD", 17));
        $push($this->telegramCallback(540, "p{$projectId}|ps_cur_add:{$ps->id}", 18));
        $push($this->telegramCallback(540, "p{$projectId}|ps_cur_add_pick:{$ps->id}.USDT", 19));
        $this->assertSame(['UAH', 'USD', 'USDT'], json_decode((string) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('id', $ps->id)->value('currencies'), true));

        $push($this->telegramCallback(540, "p{$projectId}|ps_cur_del:{$ps->id}", 20));
        $push($this->telegramCallback(540, "p{$projectId}|ps_cur_del_pick:{$ps->id}.UAH", 21));
        $this->assertDatabaseHas('bot_payment_systems', ['store_id' => $projectId, 'id' => $ps->id, 'default_currency' => 'USD', 'currencies' => '["USD","USDT"]']);

        // Add XTR manually and create published USDT & XTR tariffs -> buyer can pay XTR via Manual Pay without native Telegram Stars enabled
        $push($this->telegramCallback(540, "p{$projectId}|ps_cur_add:{$ps->id}", 22));
        $push($this->telegramCallback(540, "p{$projectId}|ps_cur_add_pick:{$ps->id}.XTR", 23));
        $push($this->telegramCallback(540, "p{$projectId}|new_product", 24));
        $push($this->message(540, 'Мультивалютный курс', 25));
        $push($this->telegramCallback(540, "p{$projectId}|prod_tariff_new:1.0", 26));
        $push($this->telegramCallback(540, "p{$projectId}|prod_tariff_kind:1.0.regular", 27));
        $push($this->message(540, 'Оплата в USDT', 28));
        $this->assertContains("p{$projectId}|prod_tariff_cur:USDT", $callbacks($lastFor(540)));
        $push($this->telegramCallback(540, "p{$projectId}|prod_tariff_cur:USDT", 29));
        $push($this->message(540, '15.5', 30));
        $push($this->telegramCallback(540, "p{$projectId}|prod_tariff_days:30", 31));

        $push($this->telegramCallback(540, "p{$projectId}|prod_tariff_new:1.0", 32));
        $push($this->telegramCallback(540, "p{$projectId}|prod_tariff_kind:1.0.regular", 33));
        $push($this->message(540, 'Звёзды вручную', 34));
        $push($this->telegramCallback(540, "p{$projectId}|prod_tariff_cur:XTR", 35));
        $push($this->message(540, '250', 36));
        $push($this->telegramCallback(540, "p{$projectId}|prod_tariff_days:30", 37));
        $push($this->telegramCallback(540, "p{$projectId}|prod_toggle:1", 38));

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $pushProject($this->message(810, '/start', 1));
        $pushProject($this->telegramCallback(810, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(810, 'tariff:2', 3));
        $this->assertSame(["buy_manual:2.{$ps->id}", 'product:1'], $callbacks($lastFor(810)));

        // Attach media (QR photo) to Manual Pay -> transfers to project bot, previews with photo, delivers photo to buyer & deletes cleanly
        $push($this->telegramCallback(540, "p{$projectId}|ps_media_add:{$ps->id}", 41));
        $push([
            'update_id' => 42,
            'message' => [
                'message_id' => 42,
                'photo' => [['file_id' => 'ctrl_qr_photo']],
                'chat' => ['id' => 540, 'type' => 'private'],
                'date' => time(),
            ],
        ]);
        $this->assertDatabaseHas('bot_payment_systems', [
            'store_id' => $projectId, 'id' => $ps->id, 'media_kind' => 'photo', 'file_id' => 'project_qr_photo_id',
        ]);
        $mediaCard = $lastFor(540);
        $this->assertStringContainsString('— Медиа: Добавлено', $mediaCard['text']);
        $this->assertContains("p{$projectId}|ps_media_del:{$ps->id}", $callbacks($mediaCard));

        $push($this->telegramCallback(540, "p{$projectId}|ps_preview:{$ps->id}", 43));
        $previewPhotos = Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot123:example_key/sendPhoto') && $r->isMultipart());
        $this->assertCount(1, $previewPhotos);
        $previewParts = collect($previewPhotos->first()[0]->data())->keyBy('name');
        $this->assertSame('540', (string) $previewParts['chat_id']['contents']);
        $this->assertStringContainsString('Оплатить Укр. картой', (string) $previewParts['caption']['contents']);
        $this->assertStringContainsString('250 ⭐', (string) $previewParts['caption']['contents']);

        $pushProject($this->telegramCallback(810, "buy_manual:2.{$ps->id}", 4));
        $pushProject($this->message(810, 'buyer810@example.com', 13334));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot996:manual_wizard_secret_token/sendPhoto')
            && ! $r->isMultipart()
            && ($r->data()['chat_id'] ?? null) === 810
            && ($r->data()['photo'] ?? '') === 'project_qr_photo_id'
            && str_contains((string) ($r->data()['caption'] ?? ''), '5375 4111 2222 3333'));

        $push($this->telegramCallback(540, "p{$projectId}|ps_media_del:{$ps->id}", 44));
        $this->assertDatabaseHas('bot_payment_systems', [
            'store_id' => $projectId, 'id' => $ps->id, 'media_kind' => null, 'file_id' => null,
        ]);
        $this->assertContains("p{$projectId}|ps_media_add:{$ps->id}", $callbacks($lastFor(540)));
    }

    public function test_connected_project_manual_pay_checkout_receipt_approval_and_rejection(): void
    {
        $this->enableServiceNotifications();
        config(['app.url' => 'http://localhost', 'bot.webhook_url' => 'https://bot.test/api/bot/telegram', 'bot.checkout_url' => '']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot997:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 997, 'username' => 'flexpower_sales_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/bot997:manual_pay_secret_token/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/receipt.jpg', 'file_size' => 32],
            ]),
            'api.telegram.org/file/bot997:manual_pay_secret_token/photos/receipt.jpg' => Http::response('receipt-img-bytes', 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(
            fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $chatId,
        )->last()[0];
        $callbacks = fn ($msg): array => array_values(array_filter(
            array_column(array_merge(...($msg['reply_markup']['inline_keyboard'] ?? [[]])), 'callback_data'),
        ));

        // Seller creates project "Flex Power" + connected bot
        $push($this->message(17, '/add_author 550', 1));
        $push($this->message(550, '/start', 2));
        $push($this->telegramCallback(550, 'set_language:ru', 3));
        $push($this->telegramCallback(550, 'connect_project', 4));
        $push($this->message(550, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(550, "p{$projectId}|connect_bot", 6));
        $push($this->message(550, '997:manual_pay_secret_token', 7));
        $project = DB::table('bot_projects')->where('id', $projectId)->first();

        // Add Manual Pay #1 (USD): "Оплатить Укр. картой" & Manual Pay #2 (UAH only): "Крипта TRC20"
        $push($this->telegramCallback(550, "p{$projectId}|ps_create:manual", 8));
        $push($this->message(550, 'Оплатить Укр. картой', 9));
        $push($this->message(550, "Получатель: Иванов И.И.\nКарта: 4441 1111 2222 3333", 10));
        $push($this->telegramCallback(550, "p{$projectId}|ps_cur_new:USD", 11));
        $usdPsId = (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('title', 'Оплатить Укр. картой')->value('id');

        $push($this->telegramCallback(550, "p{$projectId}|ps_create:manual", 12));
        $push($this->message(550, 'Крипта TRC20', 13));
        $push($this->message(550, 'USDT TRC20: TWallet123', 14));
        $push($this->telegramCallback(550, "p{$projectId}|ps_cur_new:UAH", 15));

        // Create published product with resource, USD tariff (10 USD), and 20% promo code SAVE20
        $push($this->telegramCallback(550, "p{$projectId}|new_product", 16));
        $push($this->message(550, 'Онлайн-курс по растяжке для начинающих', 17));
        $push($this->telegramCallback(550, "p{$projectId}|prod_res_quick:1", 18));
        $push($this->message(550, 'Урок 1', 19));
        $push($this->message(550, '0', 20));
        $push($this->message(550, 'Первый урок по растяжке', 21));

        $push($this->telegramCallback(550, "p{$projectId}|prod_tariff_new:1.0", 22));
        $push($this->telegramCallback(550, "p{$projectId}|prod_tariff_kind:1.0.regular", 23));
        $push($this->message(550, 'Доступ к курсу по растяжке', 24));
        $this->assertContains("p{$projectId}|prod_tariff_cur:USD", $callbacks($lastFor(550)));
        $this->assertContains("p{$projectId}|prod_tariff_cur:UAH", $callbacks($lastFor(550)));
        $push($this->telegramCallback(550, "p{$projectId}|prod_tariff_cur:USD", 25));
        $push($this->message(550, '10', 26));
        $push($this->telegramCallback(550, "p{$projectId}|prod_tariff_days:30", 27));
        $push($this->telegramCallback(550, "p{$projectId}|prod_toggle:1", 28));

        $push($this->telegramCallback(550, "p{$projectId}|cb_promo_new", 29));
        $push($this->message(550, 'SAVE20', 30));
        $push($this->message(550, '20', 31));
        $push($this->telegramCallback(550, "p{$projectId}|cb_promo_target:0", 32));
        $push($this->message(550, '0', 33));
        $push($this->message(550, '0', 34));

        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        // Buyer #801 (@polkovnyk_denys) sees seller's custom button title for USD (not UAH crypto), applies SAVE20 -> 8 USD
        $pushProject($this->message(801, '/start', 1));
        $pushProject($this->telegramCallback(801, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(801, 'tariff:1', 3));
        $tariffMsg = $lastFor(801);
        $this->assertSame(["buy_manual:1.{$usdPsId}", 'product:1'], $callbacks($tariffMsg));
        $this->assertSame('Оплатить Укр. картой', $tariffMsg['reply_markup']['inline_keyboard'][0][0]['text']);

        $pushProject($this->telegramCallback(801, 'promo_prod:1', 4));
        $pushProject($this->message(801, 'SAVE20', 5));
        $pushProject($this->telegramCallback(801, 'tariff:1.SAVE20', 6));
        $promoTariffMsg = $lastFor(801);
        $this->assertStringContainsString('8 USD', $promoTariffMsg['text']);
        $this->assertSame(["buy_manual:1.{$usdPsId}.SAVE20", 'product:1'], $callbacks($promoTariffMsg));

        // Cancel flow clears state without creating an order, then re-open instructions
        $pushProject($this->telegramCallback(801, "buy_manual:1.{$usdPsId}.SAVE20", 7));
        $pushProject($this->message(801, 'buyer801@example.com', 13439));
        $instrMsg = $lastFor(801);
        $this->assertStringContainsString('Оплатить Укр. картой', $instrMsg['text']);
        $this->assertStringContainsString('4441 1111 2222 3333', $instrMsg['text']);
        $this->assertStringContainsString('8 USD', $instrMsg['text']);
        $this->assertSame(['buy_manual_cancel:1.SAVE20'], $callbacks($instrMsg));
        $pushProject($this->telegramCallback(801, 'buy_manual_cancel:1.SAVE20', 8));
        $this->assertSame(["buy_manual:1.{$usdPsId}.SAVE20", 'product:1'], $callbacks($lastFor(801)));

        $pushProject($this->telegramCallback(801, "buy_manual:1.{$usdPsId}.SAVE20", 9));

        // Buyer uploads photo receipt -> stored as pending & forwarded with confirmation card to seller in control bot
        $pushProject([
            'update_id' => 10,
            'message' => [
                'message_id' => 10,
                'from' => ['id' => 801, 'username' => 'polkovnyk_denys', 'first_name' => 'Denys'],
                'chat' => ['id' => 801, 'type' => 'private'],
                'photo' => [['file_id' => 'receipt_photo_file_1']],
                'caption' => 'Оплатил на карту только что',
                'date' => time(),
            ],
        ]);
        $order = DB::table('bot_manual_orders')->where('store_id', $projectId)->where('user_id', 801)->first();
        $this->assertNotNull($order);
        $this->assertSame('pending', $order->state);
        $this->assertSame('photo', $order->receipt_kind);
        $this->assertSame(800, $order->amount);
        $this->assertSame('USD', $order->currency);
        $this->assertSame('SAVE20', $order->promo_code);

        $this->assertStringContainsString('Чек отправлен на проверку', $lastFor(801)['text']);

        // Verify control bot received multipart sendPhoto with exact confirmation layout & buttons
        $adminPhotos = Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot123:example_key/sendPhoto') && $r->isMultipart());
        $this->assertCount(1, $adminPhotos);
        $parts = collect($adminPhotos->first()[0]->data())->keyBy('name');
        $this->assertSame('550', (string) $parts['chat_id']['contents']);
        $caption = (string) $parts['caption']['contents'];
        $this->assertStringContainsString('❗️ Подтверждение оплаты ❗️', $caption);
        $this->assertStringContainsString('— Telegram ID: 801', $caption);
        $this->assertStringContainsString('— Имя: @polkovnyk_denys', $caption);
        $this->assertStringContainsString('— Проект: Flex Power', $caption);
        $this->assertStringContainsString('— Продукт: Онлайн-курс по растяжке для начинающих', $caption);
        $this->assertStringContainsString('— Тарифный план: Доступ к курсу по растяжке', $caption);
        $this->assertStringContainsString('— Способ оплаты: Оплатить Укр. картой', $caption);
        $this->assertStringContainsString('— Сумма: 8 USD', $caption);
        $this->assertStringContainsString('— Комментарий: Оплатил на карту только что', $caption);
        $replyMarkup = json_decode((string) $parts['reply_markup']['contents'], true);
        $this->assertSame('https://t.me/polkovnyk_denys', $replyMarkup['inline_keyboard'][0][0]['url']);
        $this->assertSame("p{$projectId}|manual_ok:{$order->id}", $replyMarkup['inline_keyboard'][1][0]['callback_data']);
        $this->assertSame("p{$projectId}|manual_no:{$order->id}", $replyMarkup['inline_keyboard'][1][1]['callback_data']);

        // Seller can also view order in Admin -> Tariffs -> Заказы
        $push($this->telegramCallback(550, "p{$projectId}|tariff_orders:1.0", 35));
        $this->assertContains("p{$projectId}|manual_order:{$order->id}", $callbacks($lastFor(550)));
        $push($this->telegramCallback(550, "p{$projectId}|manual_order:{$order->id}", 36));
        $this->assertContains("p{$projectId}|manual_ok:{$order->id}", $callbacks($lastFor(550)));

        // Seller approves from control bot (with callback message_id) -> updates control msg, grants access & notifies buyer via PROJECT bot
        $approveUpdate = $this->telegramCallback(550, "p{$projectId}|manual_ok:{$order->id}", 37, 777);
        $approveUpdate['callback_query']['message']['caption'] = $caption;
        $push($approveUpdate);

        $this->assertDatabaseHas('bot_manual_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'reviewed_by' => 550]);
        $this->assertDatabaseHas('bot_promo_codes', ['store_id' => $projectId, 'code' => 'SAVE20', 'uses' => 1]);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 801, 'product_id' => 1, 'tariff_id' => 1, 'source' => "manual_order:{$order->id}", 'revoked' => 0]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 801, 'course_id' => 1, 'source' => "manual_order:{$order->id}"]);
        $this->assertDatabaseHas('bot_service_notifications', ['event_key' => "payment:manual_bot:{$projectId}:{$order->id}"]);

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot123:example_key/editMessageCaption')
            && ($r->data()['chat_id'] ?? null) === 550
            && ($r->data()['message_id'] ?? null) === 777
            && str_contains((string) ($r->data()['caption'] ?? ''), 'подтверждена')
            && count($r->data()['reply_markup']['inline_keyboard']) === 1);

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot997:manual_pay_secret_token/sendMessage')
            && ($r->data()['chat_id'] ?? null) === 801
            && str_contains((string) ($r->data()['text'] ?? ''), 'Вам открыт доступ')
            && ($r->data()['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'my_subs:0');

        // Re-clicking approve or reject on an already-paid order is idempotent
        $push($this->telegramCallback(550, "p{$projectId}|manual_no:{$order->id}", 38, 777));
        $this->assertDatabaseHas('bot_manual_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid']);
        $this->assertDatabaseHas('bot_promo_codes', ['store_id' => $projectId, 'code' => 'SAVE20', 'uses' => 1]);

        // Buyer #802 (without @username) sends text receipt -> seller declines -> buyer notified in project bot, no access granted
        $pushProject($this->message(802, '/start', 20));
        $pushProject($this->telegramCallback(802, 'set_language:ru', 21));
        $pushProject($this->telegramCallback(802, "buy_manual:1.{$usdPsId}", 22));
        $pushProject($this->message(802, 'buyer802@example.com', 13528));
        $pushProject([
            'update_id' => 23,
            'message' => [
                'message_id' => 23,
                'from' => ['id' => 802, 'first_name' => 'Алексей'],
                'chat' => ['id' => 802, 'type' => 'private'],
                'text' => 'TXN-998877',
                'date' => time(),
            ],
        ]);
        $rejectedOrder = DB::table('bot_manual_orders')->where('store_id', $projectId)->where('user_id', 802)->first();
        $this->assertNotNull($rejectedOrder);
        $adminNotify = $lastFor(550);
        $this->assertSame('tg://user?id=802', $adminNotify['reply_markup']['inline_keyboard'][0][0]['url']);
        $this->assertStringContainsString('— Имя: Алексей', $adminNotify['text']);
        $this->assertStringContainsString('— Комментарий: TXN-998877', $adminNotify['text']);

        $push($this->telegramCallback(550, "p{$projectId}|manual_no:{$rejectedOrder->id}", 39, 778));
        $this->assertDatabaseHas('bot_manual_orders', ['store_id' => $projectId, 'id' => $rejectedOrder->id, 'state' => 'rejected']);
        $this->assertDatabaseMissing('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 802]);
        $this->assertDatabaseMissing('bot_access_grants', ['store_id' => $projectId, 'user_id' => 802]);

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot997:manual_pay_secret_token/sendMessage')
            && ($r->data()['chat_id'] ?? null) === 802
            && str_contains((string) ($r->data()['text'] ?? ''), 'Оплата не подтверждена')
            && ($r->data()['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'tariff:1');
    }

    public function test_cryptobot_payment_system_wizard_multi_currency_checkout_and_webhook_fulfillment(): void
    {
        $this->enableServiceNotifications();
        config(['app.url' => 'https://bot.test', 'bot.webhook_url' => 'https://bot.test/api/bot/telegram', 'bot.checkout_url' => '']);
        Http::swap(new Factory);
        $invoicePaid = false;
        Http::fake([
            'api.telegram.org/bot998:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 998, 'is_bot' => true, 'username' => 'cryptoseller_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
            'pay.crypt.bot/api/createInvoice' => fn () => Http::response([
                'ok' => true,
                'result' => [
                    'invoice_id' => 778899,
                    'status' => 'active',
                    'pay_url' => 'https://pay.crypt.bot/t/IVtest778899',
                    'bot_invoice_url' => 'https://t.me/CryptoBot?start=IVtest778899',
                    'web_app_invoice_url' => 'https://pay.crypt.bot/app/IVtest778899',
                ],
            ]),
            'pay.crypt.bot/api/getInvoices' => function () use (&$invoicePaid) {
                return Http::response([
                    'ok' => true,
                    'result' => [
                        'items' => [[
                            'invoice_id' => 778899,
                            'status' => $invoicePaid ? 'paid' : 'active',
                            'currency_type' => 'crypto',
                            'asset' => 'USDT',
                            'amount' => '15.00',
                            'payload' => (string) DB::table('bot_crypto_orders')->orderByDesc('id')->value('reference'),
                        ]],
                    ],
                ]);
            },
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = static function (int $chatId): array {
            $last = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last();

            return $last ? $last[0]->data() : [];
        };
        $callbacks = static fn (array $payload): array => array_merge(...array_map(
            static fn (array $row): array => array_values(array_filter(array_map(static fn (array $b): ?string => $b['callback_data'] ?? null, $row))),
            $payload['reply_markup']['inline_keyboard'] ?? [],
        ));

        // Seller creates project & connects seller bot
        $push($this->message(17, '/add_author 560', 1));
        $push($this->message(560, '/start', 2));
        $push($this->telegramCallback(560, 'set_language:ru', 3));
        $push($this->telegramCallback(560, 'admin:0', 4));
        $push($this->telegramCallback(560, 'connect_project', 5));
        $push($this->message(560, 'Flex Power', 6));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(560, "p{$projectId}|connect_bot", 7));
        $push($this->message(560, '998:crypto_project_bot_secret', 8));

        // Payment Systems -> Add -> Crypto services -> CryptoBot instruction card
        $push($this->telegramCallback(560, "p{$projectId}|ps_add", 101));
        $addMenu = $lastFor(560);
        $this->assertSame(["p{$projectId}|ps_create:stars", "p{$projectId}|ps_create:manual", "p{$projectId}|ps_cat:crypto", "p{$projectId}|ps_cat:services", "p{$projectId}|ext_cfg"], $callbacks($addMenu));
        $this->assertSame('Crypto сервисы', $addMenu['reply_markup']['inline_keyboard'][2][0]['text']);

        $push($this->telegramCallback(560, "p{$projectId}|ps_cat:crypto", 102));
        $catMenu = $lastFor(560);
        $this->assertStringContainsString('🆕 Добавление платёжной системы: Crypto сервисы', $catMenu['text']);
        $this->assertSame(["p{$projectId}|ps_create:crypto", "p{$projectId}|ps_create:coinpayments", "p{$projectId}|ps_add"], $callbacks($catMenu));

        $push($this->telegramCallback(560, "p{$projectId}|ps_create:crypto", 103));
        $guide = $lastFor(560);
        $expectedWebhook = "https://bot.test/api/webhooks/cryptobot/{$projectId}";
        $this->assertStringContainsString('🆕 Добавление платёжной системы: CryptoBot', $guide['text']);
        $this->assertStringContainsString("4. Установите Webhook URL равным {$expectedWebhook}", $guide['text']);
        $this->assertStringContainsString('напишите в поддержку, мы Вам обязательно поможем.', $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:crypto"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            }
        }
        $this->assertSame('https://t.me/CryptoBot', $links['CryptoBot'] ?? null);
        $this->assertSame('https://t.me/support_contact', $links['поддержку'] ?? null);
        $this->assertContains('Crypto Pay', $bolds);
        $this->assertContains('Создать приложение', $bolds);
        $this->assertContains('Вебхуки', $bolds);
        $this->assertContains('Включить вебхуки', $bolds);
        $this->assertContains('Webhook URL', $bolds);
        $this->assertContains('Токен', $bolds);

        // Invalid token shows validation error and deletes admin message; valid token stores sealed credentials
        $push($this->message(560, 'bad-token', 104));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 104);
        $this->assertStringContainsString('Некорректный формат токена', $lastFor(560)['text']);

        $initialToken = '35523:BBpCq1jgQ2XTM0NJvuC52mVNkraj0lTLVNk';
        $push($this->message(560, $initialToken, 105));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 105);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'crypto')->first();
        $this->assertNotNull($ps);
        $this->assertSame('CryptoBot', $ps->title);
        $this->assertSame('USD', $ps->default_currency);
        $this->assertSame(['USD'], json_decode($ps->currencies, true));
        $this->assertNotEmpty($ps->credentials);
        $this->assertNotEquals($initialToken, $ps->credentials);

        $card = $lastFor(560);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('— 🇺🇸 USD', $card['text']);
        $this->assertSame([
            "p{$projectId}|ps_rename:{$ps->id}",
            "p{$projectId}|ps_token:{$ps->id}",
            "p{$projectId}|ps_cur_add:{$ps->id}",
            "p{$projectId}|ps_cur_del:{$ps->id}",
            "p{$projectId}|ps_del:{$ps->id}",
            "p{$projectId}|ext_cfg",
        ], $callbacks($card));

        // Update token via ps_token & add USDT currency
        $updatedToken = '99111:UpdatedCryptoPayTokenValue12345678';
        $push($this->telegramCallback(560, "p{$projectId}|ps_token:{$ps->id}", 13));
        $this->assertStringContainsString('🔑 Обновление токена: CryptoBot', $lastFor(560)['text']);
        $push($this->message(560, $updatedToken, 14));
        $this->assertDatabaseHas('bot_payment_systems', ['store_id' => $projectId, 'id' => $ps->id]);

        $push($this->telegramCallback(560, "p{$projectId}|ps_cur_add:{$ps->id}", 15));
        $curAddMenu = $lastFor(560);
        $this->assertContains("p{$projectId}|ps_cur_add_pick:{$ps->id}.USDT", $callbacks($curAddMenu));
        $this->assertContains("p{$projectId}|ps_cur_add_pick:{$ps->id}.TON", $callbacks($curAddMenu));
        $push($this->telegramCallback(560, "p{$projectId}|ps_cur_add_pick:{$ps->id}.USDT", 16));
        $this->assertSame(['USD', 'USDT'], json_decode((string) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('id', $ps->id)->value('currencies'), true));

        // Create published product + resource + USDT tariff
        $push($this->telegramCallback(560, "p{$projectId}|new_product", 17));
        $push($this->message(560, 'Крипто Клуб', 18));
        $push($this->telegramCallback(560, "p{$projectId}|prod_res_quick:1", 19));
        $push($this->message(560, 'Урок 1', 20));
        $push($this->message(560, '0', 21));
        $push($this->message(560, 'Добро пожаловать в клуб.', 22));
        $push($this->telegramCallback(560, "p{$projectId}|prod_tariff_new:1.0", 23));
        $push($this->telegramCallback(560, "p{$projectId}|prod_tariff_kind:1.0.regular", 24));
        $push($this->message(560, 'USDT Подписка', 25));
        $push($this->telegramCallback(560, "p{$projectId}|prod_tariff_cur:USDT", 26));
        $push($this->message(560, '15', 27));
        $push($this->telegramCallback(560, "p{$projectId}|prod_tariff_days:30", 28));
        $push($this->telegramCallback(560, "p{$projectId}|prod_toggle:1", 29));

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        // Buyer views tariff -> sees CryptoBot button (and no duplicate web go_to_payment button)
        $buyerBot($this->message(810, '/start', 30));
        $buyerBot($this->telegramCallback(810, 'set_language:ru', 31));
        $buyerBot($this->telegramCallback(810, 'tariff:1', 32));
        $tariffScreen = $lastFor(810);
        $this->assertSame(["buy_crypto:1.{$ps->id}", 'product:1'], $callbacks($tariffScreen));
        $this->assertSame('CryptoBot', $tariffScreen['reply_markup']['inline_keyboard'][0][0]['text']);

        // Buyer initiates CryptoBot payment -> creates invoice & shows pay URL + Check payment
        $buyerBot($this->telegramCallback(810, "buy_crypto:1.{$ps->id}", 33));
        $buyerBot($this->message(810, 'buyer810@example.com', 13732));
        Http::assertSent(function ($r) use ($updatedToken) {
            return str_ends_with($r->url(), 'pay.crypt.bot/api/createInvoice')
                && ($r->header('Crypto-Pay-API-Token')[0] ?? '') === $updatedToken
                && ($r['currency_type'] ?? '') === 'crypto'
                && ($r['asset'] ?? '') === 'USDT'
                && ($r['amount'] ?? '') === '15.00';
        });

        $order = DB::table('bot_crypto_orders')->where('store_id', $projectId)->where('user_id', 810)->first();
        $this->assertNotNull($order);
        $this->assertSame('pending', $order->state);
        $this->assertSame(1500, (int) $order->amount);
        $this->assertSame('USDT', $order->currency);

        $invoiceMsg = $lastFor(810);
        $this->assertSame('https://t.me/CryptoBot?start=IVtest778899', $invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url']);
        $this->assertSame(["crypto_check:{$order->id}", 'tariff:1'], $callbacks($invoiceMsg));

        // Checking unpaid invoice shows alert and keeps order pending
        $buyerBot($this->telegramCallback(810, "crypto_check:{$order->id}", 34));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/answerCallbackQuery')
            && ($r->data()['show_alert'] ?? false) === true
            && str_contains((string) ($r->data()['text'] ?? ''), 'Платёж ещё не поступил'));
        $this->assertDatabaseHas('bot_crypto_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'pending']);

        // Webhook with bad signature fails cleanly (403); valid CryptoBot HMAC signature activates access
        $webhookBody = json_encode([
            'update_id' => 1,
            'update_type' => 'invoice_paid',
            'payload' => [
                'invoice_id' => 778899,
                'status' => 'paid',
                'currency_type' => 'crypto',
                'asset' => 'USDT',
                'amount' => '15.00',
                'payload' => $order->reference,
            ],
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', "/api/webhooks/cryptobot/{$projectId}", [], [], [], [
            'HTTP_CRYPTO_PAY_API_SIGNATURE' => 'invalid-signature',
            'CONTENT_TYPE' => 'application/json',
        ], $webhookBody)->assertStatus(403);
        $this->assertDatabaseHas('bot_crypto_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'pending']);

        $validSig = hash_hmac('sha256', $webhookBody, hash('sha256', $updatedToken, true));
        $this->call('POST', "/api/webhooks/cryptobot/{$projectId}", [], [], [], [
            'HTTP_CRYPTO_PAY_API_SIGNATURE' => $validSig,
            'CONTENT_TYPE' => 'application/json',
        ], $webhookBody)->assertOk();

        $this->assertDatabaseHas('bot_crypto_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid']);
        $this->assertDatabaseHas('bot_product_subscriptions', [
            'store_id' => $projectId,
            'user_id' => 810,
            'product_id' => 1,
            'tariff_id' => 1,
            'revoked' => 0,
        ]);
        $this->assertDatabaseHas('bot_access_grants', [
            'store_id' => $projectId,
            'user_id' => 810,
            'course_id' => 1,
            'source' => "crypto_order:{$order->id}",
        ]);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot998:crypto_project_bot_secret/sendMessage')
            && ($r->data()['chat_id'] ?? null) === 810
            && str_contains((string) ($r->data()['text'] ?? ''), 'Вам открыт доступ'));

        // Replaying webhook remains idempotent, and Check payment button also settles orders directly via getInvoices
        $beforeCount = DB::table('bot_product_subscriptions')->where('store_id', $projectId)->where('user_id', 810)->count();
        $this->call('POST', "/api/webhooks/cryptobot/{$projectId}", [], [], [], [
            'HTTP_CRYPTO_PAY_API_SIGNATURE' => $validSig,
            'CONTENT_TYPE' => 'application/json',
        ], $webhookBody)->assertOk();
        $this->assertSame($beforeCount, DB::table('bot_product_subscriptions')->where('store_id', $projectId)->where('user_id', 810)->count());

        $buyerBot($this->telegramCallback(810, "crypto_check:{$order->id}", 35));
        $this->assertSame($beforeCount, DB::table('bot_product_subscriptions')->where('store_id', $projectId)->where('user_id', 810)->count());

        $buyerBot($this->message(811, '/start', 40));
        $buyerBot($this->telegramCallback(811, 'set_language:ru', 41));
        $buyerBot($this->telegramCallback(811, "buy_crypto:1.{$ps->id}", 42));
        $buyerBot($this->message(811, 'buyer811@example.com', 13814));
        $order2 = DB::table('bot_crypto_orders')->where('store_id', $projectId)->where('user_id', 811)->first();
        $this->assertNotNull($order2);
        $this->assertSame('pending', $order2->state);
        $invoicePaid = true;
        $buyerBot($this->telegramCallback(811, "crypto_check:{$order2->id}", 43));
        $this->assertDatabaseHas('bot_crypto_orders', ['store_id' => $projectId, 'id' => $order2->id, 'state' => 'paid']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 811, 'product_id' => 1, 'revoked' => 0]);

        // Admin views tariff orders & CryptoBot order card
        $push($this->telegramCallback(560, "p{$projectId}|tariff_orders:1.0", 36));
        $ordersList = $lastFor(560);
        $this->assertSame(["p{$projectId}|crypto_order:{$order2->id}", "p{$projectId}|crypto_order:{$order->id}", "p{$projectId}|prod_tariff:1"], $callbacks($ordersList));
        $push($this->telegramCallback(560, "p{$projectId}|crypto_order:{$order->id}", 37));
        $orderCard = $lastFor(560);
        $this->assertStringContainsString("#{$order->id}", $orderCard['text']);
        $this->assertStringContainsString('CryptoBot · 15 USDT', $orderCard['text']);

        // Deleting CryptoBot system cleans up payment system record and disables legacy checkout provider
        $push($this->telegramCallback(560, "p{$projectId}|ps_del_yes:{$ps->id}", 38));
        $this->assertDatabaseMissing('bot_payment_systems', ['store_id' => $projectId, 'id' => $ps->id]);
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'crypto', 'enabled' => 0]);
    }

    public function test_stripe_payment_system_wizard_multi_currency_checkout_and_webhook_and_refund(): void
    {
        config([
            'app.url' => 'https://bot.test',
            'bot.webhook_url' => 'https://bot.test/api/bot/telegram',
            'bot.checkout_url' => '',
            'bot.currency_api_key' => 'cur_fx_secret',
        ]);
        Http::swap(new Factory);
        $sessionStatusCalls = 0;
        $createdPayloads = [];
        Http::fake([
            'api.currencyapi.com/v3/latest*' => Http::response([
                'data' => [
                    'EUR' => ['code' => 'EUR', 'value' => 0.80],
                ],
            ]),
            'api.telegram.org/bot994:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 994, 'is_bot' => true, 'username' => 'stripeproj_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
            'api.stripe.com/v1/checkout/sessions' => function ($request) use (&$createdPayloads) {
                parse_str((string) $request->body(), $parsed);
                $createdPayloads[] = $parsed;
                $n = count($createdPayloads);

                return Http::response([
                    'id' => "cs_live_1234567890abcdef1234567890abcdef_{$n}",
                    'url' => "https://checkout.stripe.com/c/pay/cs_live_{$n}",
                ]);
            },
            'api.stripe.com/v1/checkout/sessions/*' => function ($request) use (&$sessionStatusCalls) {
                $sessionStatusCalls++;
                $ref = (string) DB::table('bot_stripe_orders')->orderBy('id')->value('reference');
                if ($sessionStatusCalls === 1) {
                    return Http::response([
                        'id' => 'cs_live_1234567890abcdef1234567890abcdef_1',
                        'livemode' => true,
                        'mode' => 'payment',
                        'status' => 'open',
                        'payment_status' => 'unpaid',
                        'currency' => 'usd',
                        'amount_total' => 1000,
                        'metadata' => ['bot_order' => $ref],
                    ]);
                }

                return Http::response([
                    'id' => 'cs_live_1234567890abcdef1234567890abcdef_1',
                    'livemode' => true,
                    'mode' => 'payment',
                    'status' => 'complete',
                    'payment_status' => 'paid',
                    'payment_intent' => 'pi_live_9876543210',
                    'currency' => 'usd',
                    'amount_total' => 1000,
                    'metadata' => ['bot_order' => $ref],
                ]);
            },
        ]);

        $this->artisan('bot:sync-currencies')->assertSuccessful();

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = static function (int $chatId): array {
            $last = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last();

            return $last ? $last[0]->data() : [];
        };
        $callbacks = static fn (array $payload): array => array_merge(...array_map(
            static fn (array $row): array => array_values(array_filter(array_map(static fn (array $b): ?string => $b['callback_data'] ?? null, $row))),
            $payload['reply_markup']['inline_keyboard'] ?? [],
        ));

        // Create author & project with connected bot
        $push($this->message(17, '/add_author 561', 1));
        $push($this->message(561, '/start', 2));
        $push($this->telegramCallback(561, 'set_language:ru', 3));
        $push($this->telegramCallback(561, 'connect_project', 4));
        $push($this->message(561, 'Stripe Academy', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Stripe Academy')->value('id');
        $push($this->telegramCallback(561, "p{$projectId}|connect_bot", 6));
        $push($this->message(561, '994:stripe_project_bot_secret', 7));

        // Payment Systems -> Add -> Payment services -> Stripe guide
        $push($this->telegramCallback(561, "p{$projectId}|ps_add", 10));
        $addMenu = $lastFor(561);
        $this->assertSame('Платёжные сервисы', $addMenu['reply_markup']['inline_keyboard'][3][0]['text']);
        $push($this->telegramCallback(561, "p{$projectId}|ps_cat:services", 11));
        $catMenu = $lastFor(561);
        $this->assertStringContainsString('🆕 Добавление платёжной системы: Платёжные сервисы', $catMenu['text']);
        $this->assertSame(['Stripe', 'WayForPay'], array_column($catMenu['reply_markup']['inline_keyboard'][0], 'text'));
        $this->assertSame(['PayPal', 'FreedomPay KZ'], array_column($catMenu['reply_markup']['inline_keyboard'][1], 'text'));
        $this->assertSame(['FreedomPay KG', 'FreedomPay UZ'], array_column($catMenu['reply_markup']['inline_keyboard'][2], 'text'));
        $this->assertSame(['ЮMoney', 'Robokassa KZ'], array_column($catMenu['reply_markup']['inline_keyboard'][3], 'text'));
        $this->assertSame(['← Назад'], array_column($catMenu['reply_markup']['inline_keyboard'][4], 'text'));
        $this->assertSame(["p{$projectId}|ps_create:stripe", "p{$projectId}|ps_create:wayforpay", "p{$projectId}|ps_create:paypal", "p{$projectId}|ps_create:freedompay_kz", "p{$projectId}|ps_create:freedompay_kg", "p{$projectId}|ps_create:freedompay_uz", "p{$projectId}|ps_create:yoomoney", "p{$projectId}|ps_create:robokassa_kz", "p{$projectId}|ps_add"], $callbacks($catMenu));

        $push($this->telegramCallback(561, "p{$projectId}|ps_create:stripe", 12));
        $guide = $lastFor(561);
        $expectedWebhook = "https://bot.test/api/webhooks/stripe/{$projectId}";
        $this->assertStringContainsString('🆕 Добавление платёжной системы: Stripe', $guide['text']);
        $this->assertStringContainsString($expectedWebhook, $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:services"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        $quotes = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'blockquote') {
                $quotes[] = $piece;
            }
        }
        $this->assertSame('https://dashboard.stripe.com', $links['Stripe'] ?? null);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);
        $this->assertContains('Developers', $bolds);
        $this->assertContains('Signing secret', $bolds);
        $this->assertContains('Пример сообщения:', $bolds);
        $expectedExample = "sk_live_51ExampleKey1234567890\nwhsec_ExampleSecret1234567890";
        $this->assertContains($expectedExample, $quotes);
        $this->assertStringContainsString("Пример сообщения:\n{$expectedExample}", $guide['text']);

        // Reject test key & invalid line format; accept live key + whsec
        $push($this->message(561, "sk_test_1234567890\nwhsec_abcdef123456", 13));
        $this->assertStringContainsString('Некорректный формат ключей', $lastFor(561)['text']);
        $push($this->message(561, "sk_live_stripekey123\nwhsec_stripesecret99", 14));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 14);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'stripe')->first();
        $this->assertNotNull($ps);
        $this->assertStringNotContainsString('sk_live_', (string) $ps->credentials);
        $this->assertStringNotContainsString('whsec_', (string) $ps->credentials);
        $this->assertSame('Stripe', $ps->title);
        $this->assertSame('USD', $ps->default_currency);
        $this->assertSame(['USD'], json_decode((string) $ps->currencies, true));
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'stripe', 'enabled' => 1]);

        $card = $lastFor(561);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('— 🇺🇸 USD', $card['text']);
        $this->assertSame([
            "p{$projectId}|ps_rename:{$ps->id}",
            "p{$projectId}|ps_keys:{$ps->id}",
            "p{$projectId}|ps_cur_add:{$ps->id}",
            "p{$projectId}|ps_cur_del:{$ps->id}",
            "p{$projectId}|ps_del:{$ps->id}",
            "p{$projectId}|ext_cfg",
        ], $callbacks($card));

        // Update keys via ps_keys preserves system record and rotates webhook secret
        $push($this->telegramCallback(561, "p{$projectId}|ps_keys:{$ps->id}", 15));
        $editGuide = $lastFor(561);
        $this->assertStringContainsString('🔑 Обновление ключей: Stripe', $editGuide['text']);
        $this->assertStringContainsString("Пример сообщения:\n{$expectedExample}", $editGuide['text']);
        $editQuotes = array_map(
            static fn (array $e): string => $entitySub($editGuide['text'], $e),
            array_filter($editGuide['entities'], static fn (array $e): bool => ($e['type'] ?? '') === 'blockquote'),
        );
        $this->assertContains($expectedExample, $editQuotes);
        $push($this->message(561, "rk_live_rotated999\nwhsec_rotatedsecret88", 16));
        $this->assertSame($ps->id, (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'stripe')->value('id'));

        // Create product + resource + EUR tariff (Stripe only enables USD -> converts 8 EUR -> 10.00 USD)
        $push($this->telegramCallback(561, "p{$projectId}|new_product", 17));
        $push($this->message(561, 'Йога ПРО', 18));
        $push($this->telegramCallback(561, "p{$projectId}|prod_res_quick:1", 19));
        $push($this->message(561, 'Вводный урок', 20));
        $push($this->message(561, '0', 21));
        $push($this->message(561, 'Контент урока', 22));
        $push($this->telegramCallback(561, "p{$projectId}|prod_tariff_new:1.0", 23));
        $push($this->telegramCallback(561, "p{$projectId}|prod_tariff_kind:1.0.regular", 24));
        $push($this->message(561, 'Премиум', 25));
        $push($this->telegramCallback(561, "p{$projectId}|prod_tariff_cur:EUR", 26));
        $push($this->message(561, '8', 27));
        $push($this->telegramCallback(561, "p{$projectId}|prod_tariff_days:30", 28));
        $push($this->telegramCallback(561, "p{$projectId}|prod_toggle:1", 29));

        // Connect refund automation rule so refund webhook queues refund task
        $push($this->telegramCallback(561, "p{$projectId}|new_rule:1", 129));
        $push($this->telegramCallback(561, "p{$projectId}|rule_event:refund", 130));
        $push($this->message(561, '0', 131));
        $push($this->telegramCallback(561, "p{$projectId}|rule_step:message", 132));
        $push($this->message(561, 'Возврат оформлен.', 133));
        $push($this->telegramCallback(561, "p{$projectId}|rule_step:*", 134));

        // Buyer starts project bot and pays with Stripe (EUR -> USD conversion)
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $buyerBot($this->message(820, '/start', 30));
        $buyerBot($this->telegramCallback(820, 'set_language:ru', 31));
        $buyerBot($this->telegramCallback(820, 'tariff:1', 32));
        $tariffMsg = $lastFor(820);
        $this->assertContains("buy_stripe:1.{$ps->id}", $callbacks($tariffMsg));

        $buyerBot($this->telegramCallback(820, "buy_stripe:1.{$ps->id}", 33));
        $this->assertSame([], $createdPayloads);
        $buyerBot($this->message(820, 'buyer820@example.com', 14040));
        $this->assertSame('usd', $createdPayloads[0]['line_items'][0]['price_data']['currency'] ?? null);
        $this->assertSame('1000', $createdPayloads[0]['line_items'][0]['price_data']['unit_amount'] ?? null);

        $order = DB::table('bot_stripe_orders')->where('store_id', $projectId)->where('user_id', 820)->first();
        $this->assertNotNull($order);
        $this->assertSame('USD', $order->currency);
        $this->assertSame(1000, (int) $order->amount);
        $this->assertSame('EUR', $order->source_currency);
        $this->assertSame(800, (int) $order->source_amount);

        $invoiceMsg = $lastFor(820);
        $this->assertStringContainsString('10 USD (8 EUR)', $invoiceMsg['text']);
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_live_1', $invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);
        $this->assertContains("stripe_check:{$order->id}", $callbacks($invoiceMsg));

        // First check -> pending alert; Second check -> paid -> grants access
        $buyerBot($this->telegramCallback(820, "stripe_check:{$order->id}", 34));
        $this->assertDatabaseHas('bot_stripe_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'pending']);

        $buyerBot($this->telegramCallback(820, "stripe_check:{$order->id}", 35));
        $this->assertDatabaseHas('bot_stripe_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'gateway_payment' => 'pi_live_9876543210']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 820, 'product_id' => 1, 'revoked' => 0]);

        // Second buyer pays via Stripe webhook
        $buyerBot($this->message(821, '/start', 36));
        $buyerBot($this->telegramCallback(821, 'set_language:ru', 37));
        $buyerBot($this->telegramCallback(821, "buy_stripe:1.{$ps->id}", 38));
        $buyerBot($this->message(821, 'buyer821@example.com', 14067));
        $order2 = DB::table('bot_stripe_orders')->where('store_id', $projectId)->where('user_id', 821)->first();
        $this->assertNotNull($order2);

        $paidPayload = json_encode([
            'livemode' => true,
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_live_1234567890abcdef1234567890abcdef_2',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'payment_intent' => 'pi_live_webhook_2',
                'currency' => 'usd',
                'amount_total' => 1000,
                'metadata' => ['bot_order' => $order2->reference],
            ]],
        ], JSON_THROW_ON_ERROR);
        $ts = time();
        $sig = 't='.$ts.',v1='.hash_hmac('sha256', "{$ts}.{$paidPayload}", 'whsec_rotatedsecret88');
        $this->call('POST', "/api/webhooks/stripe/{$projectId}", [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$ts.',v1='.hash_hmac('sha256', "{$ts}.{$paidPayload}", 'whsec_wrong'),
            'CONTENT_TYPE' => 'application/json',
        ], $paidPayload)->assertStatus(403);
        $this->call('POST', "/api/webhooks/stripe/{$projectId}", [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $paidPayload)->assertStatus(200);
        $this->assertDatabaseHas('bot_stripe_orders', ['store_id' => $projectId, 'id' => $order2->id, 'state' => 'paid', 'gateway_payment' => 'pi_live_webhook_2']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 821, 'product_id' => 1, 'revoked' => 0]);
        $this->assertStringContainsString('Вам открыт доступ!', $lastFor(821)['text']);

        // Wrong refund amount rejected; valid charge.refunded revokes access and queues refund automation
        $wrongRefund = json_encode([
            'livemode' => true,
            'type' => 'charge.refunded',
            'data' => ['object' => [
                'refunded' => true,
                'amount_refunded' => 500,
                'currency' => 'usd',
                'payment_intent' => 'pi_live_webhook_2',
                'metadata' => ['bot_order' => $order2->reference],
            ]],
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', "/api/webhooks/stripe/{$projectId}", [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$ts.',v1='.hash_hmac('sha256', "{$ts}.{$wrongRefund}", 'whsec_rotatedsecret88'),
            'CONTENT_TYPE' => 'application/json',
        ], $wrongRefund)->assertStatus(200);
        $this->assertDatabaseHas('bot_stripe_orders', ['store_id' => $projectId, 'id' => $order2->id, 'state' => 'paid']);

        $validRefund = json_encode([
            'livemode' => true,
            'type' => 'charge.refunded',
            'data' => ['object' => [
                'refunded' => true,
                'amount_refunded' => 1000,
                'currency' => 'usd',
                'payment_intent' => 'pi_live_webhook_2',
                'metadata' => ['bot_order' => $order2->reference],
            ]],
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', "/api/webhooks/stripe/{$projectId}", [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.$ts.',v1='.hash_hmac('sha256', "{$ts}.{$validRefund}", 'whsec_rotatedsecret88'),
            'CONTENT_TYPE' => 'application/json',
        ], $validRefund)->assertStatus(200);
        $this->assertDatabaseHas('bot_stripe_orders', ['store_id' => $projectId, 'id' => $order2->id, 'state' => 'refunded']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 821, 'product_id' => 1, 'revoked' => 1]);
        $this->assertDatabaseMissing('bot_access_grants', ['store_id' => $projectId, 'user_id' => 821, 'source' => "stripe_order:{$order2->id}"]);
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => $projectId, 'user_id' => 821, 'course_id' => 1, 'value' => 'Возврат оформлен.', 'state' => 'pending']);

        // Admin views tariff orders & Stripe order card, then deletes Stripe system
        $push($this->telegramCallback(561, "p{$projectId}|tariff_orders:1.0", 39));
        $ordersList = $lastFor(561);
        $this->assertSame(["p{$projectId}|stripe_order:{$order2->id}", "p{$projectId}|stripe_order:{$order->id}", "p{$projectId}|prod_tariff:1"], $callbacks($ordersList));
        $push($this->telegramCallback(561, "p{$projectId}|stripe_order:{$order2->id}", 40));
        $orderCard = $lastFor(561);
        $this->assertStringContainsString("#{$order2->id}", $orderCard['text']);
        $this->assertStringContainsString('Stripe · 10 USD (8 EUR)', $orderCard['text']);

        $push($this->telegramCallback(561, "p{$projectId}|ps_del_yes:{$ps->id}", 41));
        $this->assertDatabaseMissing('bot_payment_systems', ['store_id' => $projectId, 'id' => $ps->id]);
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'stripe', 'enabled' => 0]);
    }

    public function test_wayforpay_payment_system_wizard_multi_currency_checkout_and_webhook_and_refund(): void
    {
        config([
            'app.url' => 'https://bot.test',
            'bot.webhook_url' => 'https://bot.test/api/bot/telegram',
            'bot.checkout_url' => '',
            'bot.currency_api_key' => 'cur_fx_secret',
        ]);
        Http::swap(new Factory);
        $statusChecks = 0;
        $invoiceRequests = [];
        Http::fake([
            'api.currencyapi.com/v3/latest*' => Http::response([
                'data' => [
                    'EUR' => ['code' => 'EUR', 'value' => 0.90],
                    'UAH' => ['code' => 'UAH', 'value' => 40.50],
                ],
            ]),
            'api.telegram.org/bot991:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 991, 'is_bot' => true, 'username' => 'wfpproj_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
            'api.wayforpay.com/api' => function ($request) use (&$statusChecks, &$invoiceRequests) {
                $body = json_decode((string) $request->body(), true);
                if (($body['transactionType'] ?? '') === 'CREATE_INVOICE') {
                    $invoiceRequests[] = $body;
                    $n = count($invoiceRequests);

                    return Http::response([
                        'reason' => 'Ok',
                        'reasonCode' => 1100,
                        'invoiceUrl' => "https://secure.wayforpay.com/invoice/wfp_{$n}",
                        'qrCode' => 'https://secure.wayforpay.com/qr',
                    ]);
                }
                if (($body['transactionType'] ?? '') === 'CHECK_STATUS') {
                    $statusChecks++;
                    $ref = (string) ($body['orderReference'] ?? '');
                    $secret = 'wfp_rotated_secret_key_99';
                    if ($statusChecks === 1) {
                        $parts = ['shop_example_ua', $ref, '450.00', 'UAH', '', '', 'InProcessing', '1100'];

                        return Http::response([
                            'merchantAccount' => 'shop_example_ua',
                            'orderReference' => $ref,
                            'amount' => '450.00',
                            'currency' => 'UAH',
                            'authCode' => '',
                            'cardPan' => '',
                            'transactionStatus' => 'InProcessing',
                            'reasonCode' => 1100,
                            'merchantSignature' => hash_hmac('md5', implode(';', $parts), $secret),
                        ]);
                    }
                    $parts = ['shop_example_ua', $ref, '450.00', 'UAH', 'WFP123', '4149****2222', 'Approved', '1100'];

                    return Http::response([
                        'merchantAccount' => 'shop_example_ua',
                        'orderReference' => $ref,
                        'amount' => '450.00',
                        'currency' => 'UAH',
                        'authCode' => 'WFP123',
                        'cardPan' => '4149****2222',
                        'transactionStatus' => 'Approved',
                        'reasonCode' => 1100,
                        'merchantSignature' => hash_hmac('md5', implode(';', $parts), $secret),
                    ]);
                }

                return Http::response([], 400);
            },
        ]);

        $this->artisan('bot:sync-currencies')->assertSuccessful();

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = static function (int $chatId): array {
            $last = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last();

            return $last ? $last[0]->data() : [];
        };
        $callbacks = static fn (array $payload): array => array_merge(...array_map(
            static fn (array $row): array => array_values(array_filter(array_map(static fn (array $b): ?string => $b['callback_data'] ?? null, $row))),
            $payload['reply_markup']['inline_keyboard'] ?? [],
        ));

        // Create author & project with connected bot
        $push($this->message(17, '/add_author 562', 1));
        $push($this->message(562, '/start', 2));
        $push($this->telegramCallback(562, 'set_language:ru', 3));
        $push($this->telegramCallback(562, 'connect_project', 4));
        $push($this->message(562, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(562, "p{$projectId}|connect_bot", 6));
        $push($this->message(562, '991:wfp_project_bot_secret', 7));

        // Payment services -> WayForPay guide & entity verification
        $push($this->telegramCallback(562, "p{$projectId}|ps_cat:services", 10));
        $this->assertSame(["p{$projectId}|ps_create:stripe", "p{$projectId}|ps_create:wayforpay", "p{$projectId}|ps_create:paypal", "p{$projectId}|ps_create:freedompay_kz", "p{$projectId}|ps_create:freedompay_kg", "p{$projectId}|ps_create:freedompay_uz", "p{$projectId}|ps_create:yoomoney", "p{$projectId}|ps_create:robokassa_kz", "p{$projectId}|ps_add"], $callbacks($lastFor(562)));

        $push($this->telegramCallback(562, "p{$projectId}|ps_create:wayforpay", 11));
        $guide = $lastFor(562);
        $this->assertStringContainsString('🆕 Добавление платёжной системы: WayForPay', $guide['text']);
        $this->assertStringContainsString('8. Отправьте в данный чат скопированные параметры через двоеточие', $guide['text']);
        $expectedExample = 'fitness24x7.ua:fitness24x7_ua:4e0568fbdc8c87ed2a8a464c771bc3e3e39c290d';
        $this->assertStringContainsString($expectedExample, $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:services"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        $quotes = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'blockquote') {
                $quotes[] = $piece;
            }
        }
        $this->assertSame('https://wayforpay.com', $links['WayForPay'] ?? null);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);
        $this->assertContains('Настройки магазина', $bolds);
        $this->assertContains('Инфо', $bolds);
        $this->assertContains('Реквизиты мерчанта', $bolds);
        $this->assertContains('Merchant login', $bolds);
        $this->assertContains('Merchant secret key', $bolds);
        $this->assertContains($expectedExample, $quotes);

        // Reject invalid credentials, then accept colon-separated domain:login:secret & auto-delete message
        $push($this->message(562, 'invalid:pair', 12));
        $this->assertStringContainsString('Некорректный формат данных', $lastFor(562)['text']);
        $push($this->message(562, $expectedExample, 13));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 13);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'wayforpay')->first();
        $this->assertNotNull($ps);
        $this->assertStringNotContainsString('fitness24x7_ua', (string) $ps->credentials);
        $this->assertStringNotContainsString('4e0568fbdc8c87ed2a8a464c771bc3e3e39c290d', (string) $ps->credentials);
        $this->assertSame('WayForPay', $ps->title);
        $this->assertSame('UAH', $ps->default_currency);
        $this->assertSame(['UAH'], json_decode((string) $ps->currencies, true));
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'wayforpay', 'enabled' => 1]);

        $expectedWebhook = "https://bot.test/api/webhooks/wayforpay/{$projectId}";
        $card = $lastFor(562);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('— 🇺🇦 UAH', $card['text']);
        $this->assertSame([
            "p{$projectId}|ps_rename:{$ps->id}",
            "p{$projectId}|ps_keys:{$ps->id}",
            "p{$projectId}|ps_cur_add:{$ps->id}",
            "p{$projectId}|ps_cur_del:{$ps->id}",
            "p{$projectId}|ps_del:{$ps->id}",
            "p{$projectId}|ext_cfg",
        ], $callbacks($card));

        // Update keys via ps_keys (also accepts scheme prefix normalization)
        $push($this->telegramCallback(562, "p{$projectId}|ps_keys:{$ps->id}", 14));
        $editGuide = $lastFor(562);
        $this->assertStringContainsString('🔑 Обновление ключей: WayForPay', $editGuide['text']);
        $this->assertStringContainsString($expectedExample, $editGuide['text']);
        $push($this->message(562, 'https://shop.example.ua:shop_example_ua:wfp_rotated_secret_key_99', 15));
        $this->assertSame($ps->id, (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'wayforpay')->value('id'));

        // Product + resource + EUR tariff (10 EUR -> 450 UAH via FX rate) + refund automation rule
        $push($this->telegramCallback(562, "p{$projectId}|new_product", 16));
        $push($this->message(562, 'Фитнес PRO', 17));
        $push($this->telegramCallback(562, "p{$projectId}|prod_res_quick:1", 18));
        $push($this->message(562, 'План тренировок', 19));
        $push($this->message(562, '0', 20));
        $push($this->message(562, 'Материалы программы', 21));
        $push($this->telegramCallback(562, "p{$projectId}|prod_tariff_new:1.0", 22));
        $push($this->telegramCallback(562, "p{$projectId}|prod_tariff_kind:1.0.regular", 23));
        $push($this->message(562, 'Месячный', 24));
        $push($this->telegramCallback(562, "p{$projectId}|prod_tariff_cur:EUR", 25));
        $push($this->message(562, '10', 26));
        $push($this->telegramCallback(562, "p{$projectId}|prod_tariff_days:30", 27));
        $push($this->telegramCallback(562, "p{$projectId}|prod_toggle:1", 28));

        $push($this->telegramCallback(562, "p{$projectId}|new_rule:1", 29));
        $push($this->telegramCallback(562, "p{$projectId}|rule_event:refund", 30));
        $push($this->message(562, '0', 31));
        $push($this->telegramCallback(562, "p{$projectId}|rule_step:message", 32));
        $push($this->message(562, 'Доступ закрыт из-за возврата.', 33));
        $push($this->telegramCallback(562, "p{$projectId}|rule_step:*", 34));

        // Buyer creates WayForPay invoice (EUR -> UAH) and completes payment via CHECK_STATUS
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $buyerBot($this->message(840, '/start', 40));
        $buyerBot($this->telegramCallback(840, 'set_language:ru', 41));
        $buyerBot($this->telegramCallback(840, 'tariff:1', 42));
        $this->assertContains("buy_wayforpay:1.{$ps->id}", $callbacks($lastFor(840)));

        $buyerBot($this->telegramCallback(840, "buy_wayforpay:1.{$ps->id}", 43));
        $this->assertCount(0, $invoiceRequests);
        $buyerBot($this->message(840, 'buyer840@example.com', 14354));
        $this->assertCount(1, $invoiceRequests);
        $this->assertSame('CREATE_INVOICE', $invoiceRequests[0]['transactionType'] ?? null);
        $this->assertSame('shop_example_ua', $invoiceRequests[0]['merchantAccount'] ?? null);
        $this->assertSame('shop.example.ua', $invoiceRequests[0]['merchantDomainName'] ?? null);
        $this->assertSame('450.00', $invoiceRequests[0]['amount'] ?? null);
        $this->assertSame('UAH', $invoiceRequests[0]['currency'] ?? null);
        $this->assertSame($expectedWebhook, $invoiceRequests[0]['serviceUrl'] ?? null);

        $order = DB::table('bot_wayforpay_orders')->where('store_id', $projectId)->where('user_id', 840)->first();
        $this->assertNotNull($order);
        $this->assertSame('UAH', $order->currency);
        $this->assertSame(45000, (int) $order->amount);
        $this->assertSame('EUR', $order->source_currency);
        $this->assertSame(1000, (int) $order->source_amount);

        $invoiceMsg = $lastFor(840);
        $this->assertStringContainsString('450 UAH (10 EUR)', $invoiceMsg['text']);
        $this->assertSame('https://secure.wayforpay.com/invoice/wfp_1', $invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);
        $this->assertContains("wayforpay_check:{$order->id}", $callbacks($invoiceMsg));

        $buyerBot($this->telegramCallback(840, "wayforpay_check:{$order->id}", 44));
        $this->assertDatabaseHas('bot_wayforpay_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'pending']);

        $buyerBot($this->telegramCallback(840, "wayforpay_check:{$order->id}", 45));
        $this->assertDatabaseHas('bot_wayforpay_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'gateway_payment' => 'WFP123']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 840, 'product_id' => 1, 'revoked' => 0]);

        // Second buyer pays via signed WayForPay serviceUrl webhook & verifies refund webhook
        $buyerBot($this->message(841, '/start', 46));
        $buyerBot($this->telegramCallback(841, 'set_language:ru', 47));
        $buyerBot($this->telegramCallback(841, "buy_wayforpay:1.{$ps->id}", 48));
        $buyerBot($this->message(841, 'buyer841@example.com', 14385));
        $order2 = DB::table('bot_wayforpay_orders')->where('store_id', $projectId)->where('user_id', 841)->first();
        $this->assertNotNull($order2);

        $signWfp = static function (array $payload, string $secret): string {
            $parts = [];
            foreach (['merchantAccount', 'orderReference', 'amount', 'currency', 'authCode', 'cardPan', 'transactionStatus', 'reasonCode'] as $field) {
                $parts[] = (string) ($payload[$field] ?? '');
            }

            return json_encode($payload + ['merchantSignature' => hash_hmac('md5', implode(';', $parts), $secret)], JSON_THROW_ON_ERROR);
        };

        $badPayload = $signWfp([
            'merchantAccount' => 'shop_example_ua',
            'orderReference' => $order2->reference,
            'amount' => '450.00',
            'currency' => 'UAH',
            'authCode' => 'WFP_BAD',
            'cardPan' => '4149****0000',
            'transactionStatus' => 'Approved',
            'reasonCode' => 1100,
        ], 'wrong_secret');
        $this->call('POST', "/api/webhooks/wayforpay/{$projectId}", [], [], [], ['CONTENT_TYPE' => 'application/json'], $badPayload)->assertStatus(403);

        $paidPayload = $signWfp([
            'merchantAccount' => 'shop_example_ua',
            'orderReference' => $order2->reference,
            'amount' => '450.00',
            'currency' => 'UAH',
            'authCode' => 'WFP999',
            'cardPan' => '4149****9999',
            'transactionStatus' => 'Approved',
            'reasonCode' => 1100,
        ], 'wfp_rotated_secret_key_99');
        $ackRes = $this->call('POST', "/api/webhooks/wayforpay/{$projectId}", [], [], [], ['CONTENT_TYPE' => 'application/json'], $paidPayload);
        $ackRes->assertStatus(200);
        $ackJson = $ackRes->json();
        $this->assertSame($order2->reference, $ackJson['orderReference'] ?? null);
        $this->assertSame('accept', $ackJson['status'] ?? null);
        $this->assertSame(
            hash_hmac('md5', "{$order2->reference};accept;{$ackJson['time']}", 'wfp_rotated_secret_key_99'),
            $ackJson['signature'] ?? null,
        );
        $this->assertDatabaseHas('bot_wayforpay_orders', ['store_id' => $projectId, 'id' => $order2->id, 'state' => 'paid', 'gateway_payment' => 'WFP999']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 841, 'product_id' => 1, 'revoked' => 0]);
        $this->assertStringContainsString('Вам открыт доступ!', $lastFor(841)['text']);

        // Refund webhook revokes access and enqueues refund job
        $refundPayload = $signWfp([
            'merchantAccount' => 'shop_example_ua',
            'orderReference' => $order2->reference,
            'amount' => '450.00',
            'currency' => 'UAH',
            'authCode' => 'WFP999',
            'cardPan' => '4149****9999',
            'transactionStatus' => 'Refunded',
            'reasonCode' => 1100,
        ], 'wfp_rotated_secret_key_99');
        $this->call('POST', "/api/webhooks/wayforpay/{$projectId}", [], [], [], ['CONTENT_TYPE' => 'application/json'], $refundPayload)->assertStatus(200);
        $this->assertDatabaseHas('bot_wayforpay_orders', ['store_id' => $projectId, 'id' => $order2->id, 'state' => 'refunded']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 841, 'product_id' => 1, 'revoked' => 1]);
        $this->assertDatabaseMissing('bot_access_grants', ['store_id' => $projectId, 'user_id' => 841, 'source' => "wayforpay_order:{$order2->id}"]);
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => $projectId, 'user_id' => 841, 'course_id' => 1, 'value' => 'Доступ закрыт из-за возврата.', 'state' => 'pending']);

        // Admin views tariff orders & WayForPay order card, then deletes system
        $push($this->telegramCallback(562, "p{$projectId}|tariff_orders:1.0", 50));
        $this->assertSame(["p{$projectId}|wayforpay_order:{$order2->id}", "p{$projectId}|wayforpay_order:{$order->id}", "p{$projectId}|prod_tariff:1"], $callbacks($lastFor(562)));
        $push($this->telegramCallback(562, "p{$projectId}|wayforpay_order:{$order2->id}", 51));
        $orderCard = $lastFor(562);
        $this->assertStringContainsString("#{$order2->id}", $orderCard['text']);
        $this->assertStringContainsString('WayForPay · 450 UAH (10 EUR)', $orderCard['text']);

        $push($this->telegramCallback(562, "p{$projectId}|ps_del_yes:{$ps->id}", 52));
        $this->assertDatabaseMissing('bot_payment_systems', ['store_id' => $projectId, 'id' => $ps->id]);
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'wayforpay', 'enabled' => 0]);
    }

    public function test_tariff_payment_methods_configuration_filters_buyer_checkout_options(): void
    {
        config(['app.url' => 'https://bot.test', 'bot.webhook_url' => 'https://bot.test/api/bot/telegram', 'bot.checkout_url' => '']);
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot995:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 995, 'is_bot' => true, 'username' => 'tariffpay_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
            'pay.crypt.bot/api/createInvoice' => fn () => Http::response([
                'ok' => true,
                'result' => [
                    'invoice_id' => 554433,
                    'status' => 'active',
                    'bot_invoice_url' => 'https://t.me/CryptoBot?start=IVfxtest',
                ],
            ]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = static function (int $chatId): array {
            $last = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last();

            return $last ? $last[0]->data() : [];
        };
        $callbacks = static fn (array $payload): array => array_merge(...array_map(
            static fn (array $row): array => array_values(array_filter(array_map(static fn (array $b): ?string => $b['callback_data'] ?? null, $row))),
            $payload['reply_markup']['inline_keyboard'] ?? [],
        ));

        $push($this->message(17, '/add_author 570', 1));
        $push($this->message(570, '/start', 2));
        $push($this->telegramCallback(570, 'set_language:ru', 3));
        $push($this->telegramCallback(570, 'connect_project', 4));
        $push($this->message(570, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(570, "p{$projectId}|connect_bot", 6));
        $push($this->message(570, '995:tariff_pay_bot_secret', 7));

        // Connect Telegram Stars, Manual Pay (USD), and CryptoBot (USD)
        $push($this->telegramCallback(570, "p{$projectId}|ps_create:stars", 8));
        $starsId = (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'stars')->value('id');

        $push($this->telegramCallback(570, "p{$projectId}|ps_create:manual", 9));
        $push($this->message(570, 'Оплатить Укр. картой', 10));
        $push($this->message(570, '4441 1111 2222 3333', 11));
        $push($this->telegramCallback(570, 'p'.$projectId.'|ps_cur_new:USD', 12));
        $manualId = (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'manual')->value('id');

        $push($this->telegramCallback(570, "p{$projectId}|ps_create:crypto", 13));
        $push($this->message(570, '35523:BBpCq1jgQ2XTM0NJvuC52mVNkraj0lTLVNk', 14));
        $cryptoId = (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'crypto')->value('id');
        // Replace USD on CryptoBot with BTC & USDT only -> tariff in USD must still accept CryptoBot via conversion
        $push($this->telegramCallback(570, "p{$projectId}|ps_cur_add_pick:{$cryptoId}.BTC", 141));
        $push($this->telegramCallback(570, "p{$projectId}|ps_cur_add_pick:{$cryptoId}.USDT", 142));
        $push($this->telegramCallback(570, "p{$projectId}|ps_cur_del_pick:{$cryptoId}.USD", 143));

        // Product with USD tariff (#1), XTR tariff (#2), and FREE tariff (#3)
        $push($this->telegramCallback(570, "p{$projectId}|new_product", 15));
        $push($this->message(570, 'Курс по растяжке', 16));
        $push($this->telegramCallback(570, "p{$projectId}|prod_res_quick:1", 17));
        $push($this->message(570, 'Урок 1', 18));
        $push($this->message(570, '0', 19));
        $push($this->message(570, 'Инструкция', 20));

        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_new:1.0", 21));
        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_kind:1.0.regular", 22));
        $push($this->message(570, 'Базовый USD', 23));
        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_cur:USD", 24));
        $push($this->message(570, '10', 25));
        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_days:30", 26));

        $card = $lastFor(570);
        $this->assertStringContainsString('— Методы оплаты: Все (3)', $card['text']);
        $this->assertContains("p{$projectId}|tariff_pay:1.0", $callbacks($card));

        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_new:1.0", 27));
        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_kind:1.0.regular", 28));
        $push($this->message(570, 'Максимальный XTR', 29));
        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_cur:XTR", 30));
        $push($this->message(570, '50', 31));
        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_days:30", 32));

        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_new:1.0", 33));
        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_kind:1.0.regular", 34));
        $push($this->message(570, 'Бесплатный', 35));
        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_cur:FREE", 36));
        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff_days:30", 37));
        $freeCard = $lastFor(570);
        $this->assertStringContainsString('— Методы оплаты: Не требуются', $freeCard['text']);
        $this->assertContains("p{$projectId}|tariff_pay:3.0", $callbacks($freeCard));
        $push($this->telegramCallback(570, "p{$projectId}|tariff_pay:3.0", 38));
        $this->assertStringContainsString('Для бесплатного тарифа настройка способов оплаты не требуется.', $lastFor(570)['text']);

        $push($this->telegramCallback(570, "p{$projectId}|prod_toggle:1", 39));

        // Open Payment Methods on USD tariff -> shows Telegram Stars, Manual Pay (USD), and CryptoBot (BTC, USDT) checked
        $push($this->telegramCallback(570, "p{$projectId}|tariff_pay:1.0", 40));
        $payMenu = $lastFor(570);
        $this->assertStringContainsString('📝 Редактирование тарифного плана: Базовый USD', $payMenu['text']);
        $this->assertStringContainsString('Выберите способы оплаты:', $payMenu['text']);
        $this->assertStringNotContainsString('Показаны способы оплаты', $payMenu['text']);
        $this->assertSame([
            "p{$projectId}|tariff_pay_toggle:1.{$starsId}.0",
            "p{$projectId}|tariff_pay_toggle:1.{$manualId}.0",
            "p{$projectId}|tariff_pay_toggle:1.{$cryptoId}.0",
            "p{$projectId}|prod_tariff:1",
        ], $callbacks($payMenu));
        $this->assertSame('✅ Telegram Stars ⭐', $payMenu['reply_markup']['inline_keyboard'][0][0]['text']);
        $this->assertSame('✅ Оплатить Укр. картой', $payMenu['reply_markup']['inline_keyboard'][1][0]['text']);
        $this->assertSame('✅ CryptoBot', $payMenu['reply_markup']['inline_keyboard'][2][0]['text']);

        // Uncheck CryptoBot and Stars -> only Manual Pay stays checked (1 из 3)
        $push($this->telegramCallback(570, "p{$projectId}|tariff_pay_toggle:1.{$cryptoId}.0", 41));
        $push($this->telegramCallback(570, "p{$projectId}|tariff_pay_toggle:1.{$starsId}.0", 411));
        $payMenuAfterUncheck = $lastFor(570);
        $this->assertSame('Telegram Stars ⭐', $payMenuAfterUncheck['reply_markup']['inline_keyboard'][0][0]['text']);
        $this->assertSame('✅ Оплатить Укр. картой', $payMenuAfterUncheck['reply_markup']['inline_keyboard'][1][0]['text']);
        $this->assertSame('CryptoBot', $payMenuAfterUncheck['reply_markup']['inline_keyboard'][2][0]['text']);
        $this->assertDatabaseHas('bot_tariffs', ['store_id' => $projectId, 'id' => 1, 'restrict_payments' => 1]);
        $this->assertDatabaseHas('bot_tariff_payment_systems', ['store_id' => $projectId, 'tariff_id' => 1, 'payment_system_id' => $manualId]);
        $this->assertDatabaseMissing('bot_tariff_payment_systems', ['store_id' => $projectId, 'tariff_id' => 1, 'payment_system_id' => $cryptoId]);
        $this->assertDatabaseMissing('bot_tariff_payment_systems', ['store_id' => $projectId, 'tariff_id' => 1, 'payment_system_id' => $starsId]);

        $push($this->telegramCallback(570, "p{$projectId}|prod_tariff:1", 42));
        $this->assertStringContainsString('— Методы оплаты: 1 из 3', $lastFor(570)['text']);

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $buyerBot($this->message(820, '/start', 1));
        $buyerBot($this->telegramCallback(820, 'set_language:ru', 2));
        $buyerBot($this->telegramCallback(820, 'tariff:1', 3));
        $this->assertSame(["buy_manual:1.{$manualId}", 'product:1'], $callbacks($lastFor(820)));

        // Direct callback to disabled CryptoBot method is rejected safely
        $buyerBot($this->telegramCallback(820, "buy_crypto:1.{$cryptoId}", 4));
        $this->assertDatabaseCount('bot_crypto_orders', 0);

        // Disabling Manual Pay leaves 0 compatible methods -> buyer sees sales_unavailable
        $push($this->telegramCallback(570, "p{$projectId}|tariff_pay_toggle:1.{$manualId}.0", 43));
        $buyerBot($this->telegramCallback(820, 'tariff:1', 5));
        $this->assertSame(['product:1'], $callbacks($lastFor(820)));

        // Enabling CryptoBot -> buyer sees ONLY CryptoBot and invoice passes USD + accepted_assets BTC,USDT
        $push($this->telegramCallback(570, "p{$projectId}|tariff_pay_toggle:1.{$cryptoId}.0", 44));
        $buyerBot($this->telegramCallback(820, 'tariff:1', 6));
        $this->assertSame(["buy_crypto:1.{$cryptoId}", 'product:1'], $callbacks($lastFor(820)));
        $buyerBot($this->telegramCallback(820, "buy_crypto:1.{$cryptoId}", 7));
        $buyerBot($this->message(820, 'buyer820@example.com', 14613));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'pay.crypt.bot/api/createInvoice')
            && ($r['currency_type'] ?? '') === 'fiat'
            && ($r['fiat'] ?? '') === 'USD'
            && ($r['amount'] ?? '') === '10.00'
            && ($r['accepted_assets'] ?? '') === 'BTC,USDT');

        // XTR tariff (#2) still allows Stars until disabled per-tariff
        $buyerBot($this->telegramCallback(820, 'tariff:2', 8));
        $this->assertSame(['buy_tariff:2', 'product:1'], $callbacks($lastFor(820)));
        $push($this->telegramCallback(570, "p{$projectId}|tariff_pay:2.0", 45));
        $push($this->telegramCallback(570, "p{$projectId}|tariff_pay_toggle:2.{$starsId}.0", 46));
        $buyerBot($this->telegramCallback(820, 'tariff:2', 9));
        $this->assertSame(['product:1'], $callbacks($lastFor(820)));
        $buyerBot($this->telegramCallback(820, 'buy_tariff:2', 10));
        $this->assertSame(['product:1'], $callbacks($lastFor(820)));

        // Switching currency preserves seller's per-tariff payment method choices
        $push($this->telegramCallback(570, "p{$projectId}|tariff_cur_set:1.EUR", 47));
        $this->assertDatabaseHas('bot_tariffs', ['store_id' => $projectId, 'id' => 1, 'currency' => 'EUR', 'restrict_payments' => 1]);
        $this->assertDatabaseHas('bot_tariff_payment_systems', ['store_id' => $projectId, 'tariff_id' => 1, 'payment_system_id' => $cryptoId]);
    }

    public function test_manual_payment_converts_tariff_currency_to_payment_system_currency_using_stored_rates(): void
    {
        config([
            'app.url' => 'https://bot.test',
            'bot.webhook_url' => 'https://bot.test/api/bot/telegram',
            'bot.checkout_url' => '',
            'bot.currency_api_key' => 'cur_fx_secret',
        ]);
        Http::swap(new Factory);
        Http::fake([
            'api.currencyapi.com/v3/latest*' => Http::response([
                'data' => [
                    'EUR' => ['code' => 'EUR', 'value' => 0.90],
                    'UAH' => ['code' => 'UAH', 'value' => 40.50],
                ],
            ]),
            'api.telegram.org/bot992:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 992, 'is_bot' => true, 'username' => 'fx_seller_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $this->artisan('bot:sync-currencies')->assertSuccessful();

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = static function (int $chatId): array {
            $last = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last();

            return $last ? $last[0]->data() : [];
        };
        $callbacks = static fn (array $payload): array => array_merge(...array_map(
            static fn (array $row): array => array_values(array_filter(array_map(static fn (array $b): ?string => $b['callback_data'] ?? null, $row))),
            $payload['reply_markup']['inline_keyboard'] ?? [],
        ));

        // Seller creates project & configures Manual Pay in UAH
        $push($this->message(17, '/add_author 580', 1));
        $push($this->message(580, '/start', 2));
        $push($this->telegramCallback(580, 'set_language:ru', 3));
        $push($this->telegramCallback(580, 'connect_project', 4));
        $push($this->message(580, 'FX Studio', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'FX Studio')->value('id');
        $push($this->telegramCallback(580, "p{$projectId}|connect_bot", 6));
        $push($this->message(580, '992:fx_seller_secret_token_here', 7));

        $push($this->telegramCallback(580, "p{$projectId}|ps_create:manual", 8));
        $push($this->message(580, 'Карта Приват (UAH)', 9));
        $push($this->message(580, '5168 7422 0000 1111', 10));
        $push($this->telegramCallback(580, "p{$projectId}|ps_cur_new:UAH", 11));
        $psId = (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->value('id');

        // Product & EUR tariff (10 EUR) -> Manual Pay (UAH) is automatically available via FX rate (1 EUR = 45 UAH -> 450 UAH)
        $push($this->telegramCallback(580, "p{$projectId}|new_product", 12));
        $push($this->message(580, 'Евро курс', 13));
        $push($this->telegramCallback(580, "p{$projectId}|prod_res_quick:1", 14));
        $push($this->message(580, 'Урок 1', 15));
        $push($this->message(580, '0', 16));
        $push($this->message(580, 'Контент', 17));
        $push($this->telegramCallback(580, "p{$projectId}|prod_tariff_new:1.0", 18));
        $push($this->telegramCallback(580, "p{$projectId}|prod_tariff_kind:1.0.regular", 19));
        $push($this->message(580, 'Стандарт EUR', 20));
        $push($this->telegramCallback(580, "p{$projectId}|prod_tariff_cur:EUR", 21));
        $push($this->message(580, '10', 22));
        $push($this->telegramCallback(580, "p{$projectId}|prod_tariff_days:30", 23));

        $tariffCard = $lastFor(580);
        $this->assertStringContainsString('— Методы оплаты: Все (1)', $tariffCard['text']);
        $push($this->telegramCallback(580, "p{$projectId}|tariff_pay:1.0", 24));
        $this->assertSame(["p{$projectId}|tariff_pay_toggle:1.{$psId}.0", "p{$projectId}|prod_tariff:1"], $callbacks($lastFor(580)));

        $push($this->telegramCallback(580, "p{$projectId}|prod_toggle:1", 25));

        // Seller preview of Manual Pay displays converted UAH + original EUR price
        $push($this->telegramCallback(580, "p{$projectId}|ps_preview:{$psId}", 26));
        $this->assertStringContainsString('450 UAH (10 EUR)', $lastFor(580)['text']);

        // Add 20% promo SAVE20 -> 10 EUR becomes 8 EUR -> converts to 360 UAH
        $push($this->telegramCallback(580, "p{$projectId}|cb_promo_new", 27));
        $push($this->message(580, 'SAVE20', 28));
        $push($this->message(580, '20', 29));
        $push($this->telegramCallback(580, "p{$projectId}|cb_promo_target:0", 30));
        $push($this->message(580, '0', 31));
        $push($this->message(580, '0', 32));

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $buyerBot($this->message(830, '/start', 1));
        $buyerBot($this->telegramCallback(830, 'set_language:ru', 2));
        $buyerBot($this->telegramCallback(830, 'promo_prod:1', 3));
        $buyerBot($this->message(830, 'SAVE20', 4));
        $buyerBot($this->telegramCallback(830, 'tariff:1.SAVE20', 5));
        $this->assertSame(["buy_manual:1.{$psId}.SAVE20", 'product:1'], $callbacks($lastFor(830)));

        $buyerBot($this->telegramCallback(830, "buy_manual:1.{$psId}.SAVE20", 6));
        $buyerBot($this->message(830, 'buyer830@example.com', 14732));
        $instr = $lastFor(830);
        $this->assertStringContainsString('К оплате: 360 UAH (8 EUR)', $instr['text']);

        // Even if FX rate changes while buyer transfers, submitted order records the quoted 360 UAH amount
        DB::table('bot_currency_rates')->where('code', 'UAH')->update(['rate_per_usd' => 45.0]);
        $buyerBot($this->message(830, 'Чек TXN-360UAH', 7));
        $this->assertDatabaseHas('bot_manual_orders', [
            'store_id' => $projectId,
            'user_id' => 830,
            'currency' => 'UAH',
            'amount' => 36000,
            'state' => 'pending',
        ]);
        $this->assertStringContainsString('— Сумма: 360 UAH', $lastFor(580)['text']);
    }

    public function test_telegram_stars_converts_fiat_tariff_price_via_fx_and_custom_rate(): void
    {
        config([
            'app.url' => 'https://bot.test',
            'bot.webhook_url' => 'https://bot.test/api/bot/telegram',
            'bot.checkout_url' => '',
            'bot.currency_api_key' => 'cur_fx_stars',
            'bot.stars_usd_sell_rate_x1000' => 1300,
        ]);
        Http::swap(new Factory);
        Http::fake([
            'api.currencyapi.com/v3/latest*' => Http::response([
                'data' => [
                    'EUR' => ['code' => 'EUR', 'value' => 0.90],
                ],
            ]),
            'api.telegram.org/bot993:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 993, 'is_bot' => true, 'username' => 'stars_fx_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $this->artisan('bot:sync-currencies')->assertSuccessful();

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = static function (int $chatId): array {
            $last = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last();

            return $last ? $last[0]->data() : [];
        };
        $callbacks = static fn (array $payload): array => array_merge(...array_map(
            static fn (array $row): array => array_values(array_filter(array_map(static fn (array $b): ?string => $b['callback_data'] ?? null, $row))),
            $payload['reply_markup']['inline_keyboard'] ?? [],
        ));

        $push($this->message(17, '/add_author 590', 1));
        $push($this->message(590, '/start', 2));
        $push($this->telegramCallback(590, 'set_language:ru', 3));
        $push($this->telegramCallback(590, 'connect_project', 4));
        $push($this->message(590, 'Stars EUR Studio', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Stars EUR Studio')->value('id');
        $push($this->telegramCallback(590, "p{$projectId}|connect_bot", 6));
        $push($this->message(590, '993:stars_fx_bot_secret_token', 7));
        $push($this->telegramCallback(590, "p{$projectId}|cb_gift_toggle:on", 8));

        // Connect Telegram Stars and Manual Pay (EUR)
        $push($this->telegramCallback(590, "p{$projectId}|ps_create:stars", 9));
        $starsId = (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'stars')->value('id');

        $push($this->telegramCallback(590, "p{$projectId}|ps_create:manual", 10));
        $push($this->message(590, 'Карта EUR', 11));
        $push($this->message(590, 'DE89 3704 0044', 12));
        $push($this->telegramCallback(590, "p{$projectId}|ps_cur_new:EUR", 13));
        $manualId = (int) DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'manual')->value('id');

        // Create product with 4.99 EUR tariff -> 4.99 EUR / 0.90 = $5.544 -> ceil(426.495...) = 427 Stars
        $push($this->telegramCallback(590, "p{$projectId}|new_product", 14));
        $push($this->message(590, 'Курс по растяжке', 15));
        $push($this->telegramCallback(590, "p{$projectId}|prod_res_quick:1", 16));
        $push($this->message(590, 'Урок 1', 17));
        $push($this->message(590, '0', 18));
        $push($this->message(590, 'Контент', 19));
        $push($this->telegramCallback(590, "p{$projectId}|prod_tariff_new:1.0", 20));
        $push($this->telegramCallback(590, "p{$projectId}|prod_tariff_kind:1.0.regular", 21));
        $push($this->message(590, 'Базовый', 22));
        $push($this->telegramCallback(590, "p{$projectId}|prod_tariff_cur:EUR", 23));
        $push($this->message(590, '4.99', 24));
        $push($this->telegramCallback(590, "p{$projectId}|prod_tariff_days:30", 25));

        $card = $lastFor(590);
        $this->assertStringContainsString('— Методы оплаты: Все (2)', $card['text']);
        $push($this->telegramCallback(590, "p{$projectId}|tariff_pay:1.0", 26));
        $payMenu = $lastFor(590);
        $this->assertSame([
            "p{$projectId}|tariff_pay_toggle:1.{$starsId}.0",
            "p{$projectId}|tariff_pay_toggle:1.{$manualId}.0",
            "p{$projectId}|prod_tariff:1",
        ], $callbacks($payMenu));
        $this->assertSame('✅ Telegram Stars ⭐', $payMenu['reply_markup']['inline_keyboard'][0][0]['text']);

        // Add 20% promo code & publish product
        $push($this->telegramCallback(590, "p{$projectId}|cb_promo_new", 27));
        $push($this->message(590, 'STARS20', 28));
        $push($this->message(590, '20', 29));
        $push($this->telegramCallback(590, "p{$projectId}|cb_promo_target:0", 30));
        $push($this->message(590, '0', 31));
        $push($this->message(590, '0', 32));
        $push($this->telegramCallback(590, "p{$projectId}|prod_toggle:1", 33));

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        // Buyer sees converted 427 ⭐ button for 4.99 EUR tariff and pays via sendInvoice
        $buyerBot($this->message(840, '/start', 1));
        $buyerBot($this->telegramCallback(840, 'set_language:ru', 2));
        $buyerBot($this->telegramCallback(840, 'tariff:1', 3));
        $tariffView = $lastFor(840);
        $this->assertSame('Купить за 427 ⭐', $tariffView['reply_markup']['inline_keyboard'][0][0]['text']);
        $this->assertSame(['buy_tariff:1', "buy_manual:1.{$manualId}", 'product:1'], $callbacks($tariffView));

        $buyerBot($this->telegramCallback(840, 'buy_tariff:1', 4));
        $this->assertStringContainsString('427 ⭐', $lastFor(840)['text']);
        $buyerBot($this->telegramCallback(840, 'tariff_terms:1', 5));
        $buyerBot($this->message(840, 'buyer840@example.com', 14853));
        $payload = (string) DB::table('bot_orders')->where('store_id', $projectId)->where('user_id', 840)->value('payload');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot993:stars_fx_bot_secret_token/sendInvoice')
            && $r['chat_id'] === 840 && $r['currency'] === 'XTR' && $r['prices'][0]['amount'] === 427);

        // Even if FX rate ticks mid-checkout, open invoice completes cleanly at quoted 427 ⭐
        DB::table('bot_currency_rates')->where('code', 'EUR')->update(['rate_per_usd' => 0.95]);
        $buyerBot(['update_id' => 6, 'pre_checkout_query' => [
            'id' => 'pre-eur-stars-1', 'from' => ['id' => 840], 'currency' => 'XTR', 'total_amount' => 427, 'invoice_payload' => $payload,
        ]]);
        $paid = $this->message(840, '', 7);
        $paid['message']['successful_payment'] = [
            'currency' => 'XTR', 'total_amount' => 427, 'invoice_payload' => $payload, 'telegram_payment_charge_id' => 'chg_eur_stars_1',
        ];
        $buyerBot($paid);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 840, 'product_id' => 1, 'tariff_id' => 1, 'revoked' => 0]);

        // Seller sees the Stars payment inside non-XTR tariff's Заказы list
        $push($this->telegramCallback(590, "p{$projectId}|tariff_orders:1.0", 34));
        $this->assertContains("p{$projectId}|refund_info:1", $callbacks($lastFor(590)));

        // Custom Stars rate override ($16.00 / 1000 ⭐) + 20% promo (4.99 -> 3.99 EUR = 399 cents -> ceil(399*1000 / (0.95*1600)) = 263 ⭐)
        $push($this->telegramCallback(590, "p{$projectId}|ps_stars_rate:{$starsId}", 35));
        $push($this->message(590, '16.00', 36));
        $buyerBot($this->message(841, '/start', 101));
        $buyerBot($this->telegramCallback(841, 'set_language:ru', 102));
        $buyerBot($this->telegramCallback(841, 'promo_prod:1', 103));
        $buyerBot($this->message(841, 'STARS20', 104));
        $buyerBot($this->telegramCallback(841, 'tariff:1.STARS20', 105));
        $this->assertSame('Купить за 263 ⭐', $lastFor(841)['reply_markup']['inline_keyboard'][0][0]['text']);

        // Gift menu for EUR tariff also offers Stars gift at current rate (ceil(499*1000 / (0.95*1600)) = 329 ⭐)
        $buyerBot($this->telegramCallback(841, 'gift_prod:1', 106));
        $giftMenu = $lastFor(841);
        $this->assertSame('🎁 Базовый · 30 дн. (329 ⭐)', $giftMenu['reply_markup']['inline_keyboard'][0][0]['text']);
        $buyerBot($this->telegramCallback(841, 'gift_tariff_stars:1', 107));
        $buyerBot($this->message(841, 'buyer841@example.com', 14888));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot993:stars_fx_bot_secret_token/sendInvoice')
            && $r['chat_id'] === 841 && $r['currency'] === 'XTR' && $r['prices'][0]['amount'] === 329);

        // Unlimited tariff (days = 0) omits "без ограничения срока" on admin, buyer, and gift buttons
        DB::table('bot_tariffs')->where('store_id', $projectId)->where('id', 1)->update(['days' => 0]);
        $push($this->telegramCallback(590, "p{$projectId}|prod_tariffs:1.0.0", 37));
        $this->assertSame('Базовый | 4.99 EUR', $lastFor(590)['reply_markup']['inline_keyboard'][0][0]['text']);
        $buyerBot($this->telegramCallback(841, 'product:1', 108));
        $this->assertSame('Базовый · 4.99 EUR', $lastFor(841)['reply_markup']['inline_keyboard'][0][0]['text']);
        $buyerBot($this->telegramCallback(841, 'gift_prod:1', 109));
        $this->assertSame('🎁 Базовый (329 ⭐)', $lastFor(841)['reply_markup']['inline_keyboard'][0][0]['text']);
    }

    public function test_tariff_visibility_modes_tag_picker_and_storefront_filtering(): void
    {
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot994:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 994, 'is_bot' => true, 'username' => 'vis_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = static function (int $chatId): array {
            $last = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last();

            return $last ? $last[0]->data() : [];
        };
        $callbacks = static fn (array $payload): array => array_merge(...array_map(
            static fn (array $row): array => array_values(array_filter(array_map(static fn (array $b): ?string => $b['callback_data'] ?? null, $row))),
            $payload['reply_markup']['inline_keyboard'] ?? [],
        ));

        $push($this->message(17, '/add_author 595', 1));
        $push($this->message(595, '/start', 2));
        $push($this->telegramCallback(595, 'set_language:ru', 3));
        $push($this->telegramCallback(595, 'connect_project', 4));
        $push($this->message(595, 'Visibility Academy', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Visibility Academy')->value('id');
        $push($this->telegramCallback(595, "p{$projectId}|connect_bot", 6));
        $push($this->message(595, '994:vis_bot_secret_token', 7));
        $push($this->telegramCallback(595, "p{$projectId}|ps_create:stars", 8));

        // Product 1 with course resource + Folder 1
        $push($this->telegramCallback(595, "p{$projectId}|new_product", 9));
        $push($this->message(595, 'Курс по растяжке', 10));
        $push($this->telegramCallback(595, "p{$projectId}|prod_res_quick:1", 11));
        $push($this->message(595, 'Урок 1', 12));
        $push($this->message(595, '0', 13));
        $push($this->message(595, 'Материалы', 14));
        $push($this->telegramCallback(595, "p{$projectId}|prod_folder_new:1", 15));
        $push($this->message(595, 'VIP-папка', 16));
        $push($this->telegramCallback(595, "p{$projectId}|prod_toggle:1", 17));

        // Product 2 (single product-scoped new-only tariff + promo)
        $push($this->telegramCallback(595, "p{$projectId}|new_product", 18));
        $push($this->message(595, 'Курс по питанию', 19));
        $push($this->telegramCallback(595, "p{$projectId}|prod_toggle:2", 20));

        // Seed existing tags (subscriber tag + automation rule tag)
        DB::table('bot_subscriber_tags')->insert([
            'store_id' => $projectId,
            'user_id' => 905,
            'tag' => 'VIP',
        ]);
        DB::table('bot_automation_rules')->insert([
            'store_id' => $projectId,
            'id' => 1,
            'event' => 'start',
            'course_id' => 0,
            'delay_minutes' => 0,
            'kind' => 'tag',
            'value' => 'EarlyBird',
            'locale' => '*',
            'enabled' => 1,
        ]);

        // Create 6 tariffs on Product 1 + 1 tariff on Product 2
        $now = time();
        $insertTariff = fn (int $id, int $productId, ?int $folderId, string $title, string $visibility = 'all', ?string $tag = null) => DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => $id, 'product_id' => $productId, 'folder_id' => $folderId,
            'kind' => 'regular', 'title' => $title, 'currency' => 'XTR', 'amount' => 50,
            'days' => 30, 'trial_days' => 0, 'trial_amount' => 0, 'enabled' => 1, 'sort_order' => 0,
            'visibility' => $visibility, 'visibility_tag' => $tag, 'created_at' => $now,
        ]);
        $insertTariff(1, 1, null, 'Старт');
        $insertTariff(2, 1, null, 'Пробный');
        $insertTariff(3, 1, null, 'Базовый повтор');
        $insertTariff(4, 1, null, 'Продление');
        $insertTariff(5, 1, null, 'Возврат');
        $insertTariff(6, 1, 1, 'Закрытый VIP');
        $insertTariff(7, 2, null, 'Питание Новым', 'new');

        // Default visibility on tariff card is "Всем" with button p{projectId}|tariff_vis:1
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff:1", 21));
        $card1 = $lastFor(595);
        $this->assertStringContainsString('— Видимость: Всем', $card1['text']);
        $this->assertContains("p{$projectId}|tariff_vis:1", $callbacks($card1));
        $this->assertContains('🎟 Видимость: Всем', array_column(array_merge(...$card1['reply_markup']['inline_keyboard']), 'text'));

        // Opening visibility sub-screen explains every mode above buttons
        $push($this->telegramCallback(595, "p{$projectId}|tariff_vis:2", 22));
        $visScreen = $lastFor(595);
        $this->assertStringContainsString('Всем —', $visScreen['text']);
        $this->assertStringContainsString('Новым —', $visScreen['text']);
        $this->assertStringContainsString('Купившим —', $visScreen['text']);
        $this->assertStringContainsString('Активным —', $visScreen['text']);
        $this->assertStringContainsString('Неактивным —', $visScreen['text']);
        $this->assertStringContainsString('По тегу —', $visScreen['text']);
        $this->assertSame([
            "p{$projectId}|tariff_vis_set:2.all",
            "p{$projectId}|tariff_vis_set:2.new",
            "p{$projectId}|tariff_vis_set:2.purchased",
            "p{$projectId}|tariff_vis_set:2.active",
            "p{$projectId}|tariff_vis_set:2.inactive",
            "p{$projectId}|tariff_vis_set:2.tag",
            "p{$projectId}|prod_tariff:2",
        ], $callbacks($visScreen));
        $this->assertSame('● Всем', $visScreen['reply_markup']['inline_keyboard'][0][0]['text']);

        // Configure visibility modes via admin callbacks
        $push($this->telegramCallback(595, "p{$projectId}|tariff_vis_set:2.new", 23));
        $this->assertDatabaseHas('bot_tariffs', ['store_id' => $projectId, 'id' => 2, 'visibility' => 'new', 'visibility_tag' => null]);
        $this->assertStringContainsString('— Видимость: Новым', $lastFor(595)['text']);

        $push($this->telegramCallback(595, "p{$projectId}|tariff_vis_set:3.purchased", 24));
        $this->assertDatabaseHas('bot_tariffs', ['store_id' => $projectId, 'id' => 3, 'visibility' => 'purchased']);
        $push($this->telegramCallback(595, "p{$projectId}|tariff_vis_set:4.active", 25));
        $this->assertDatabaseHas('bot_tariffs', ['store_id' => $projectId, 'id' => 4, 'visibility' => 'active']);
        $push($this->telegramCallback(595, "p{$projectId}|tariff_vis_set:5.inactive", 26));
        $this->assertDatabaseHas('bot_tariffs', ['store_id' => $projectId, 'id' => 5, 'visibility' => 'inactive']);

        // "By tag" screen shows existing store tags AND accepts text tag input
        $push($this->telegramCallback(595, "p{$projectId}|tariff_vis_set:6.tag", 27));
        $tagPrompt = $lastFor(595);
        $this->assertSame([
            "p{$projectId}|tariff_vis_tag:6.0",
            "p{$projectId}|tariff_vis_tag:6.1",
            "p{$projectId}|tariff_vis:6",
        ], $callbacks($tagPrompt));
        $tagLabels = array_column(array_merge(...$tagPrompt['reply_markup']['inline_keyboard']), 'text');
        $this->assertContains('EarlyBird', $tagLabels);
        $this->assertContains('VIP', $tagLabels);

        // Reject invalid (>64 chars) tag text, then accept valid text tag
        $push($this->message(595, str_repeat('a', 65), 28));
        $this->assertSame(BotLocale::adminText('ru', 'tariff_vis_tag_invalid'), $lastFor(595)['text']);
        $push($this->message(595, 'Ambassador', 29));
        $this->assertDatabaseHas('bot_tariffs', ['store_id' => $projectId, 'id' => 6, 'visibility' => 'tag', 'visibility_tag' => 'Ambassador']);
        $this->assertStringContainsString('— Видимость: По тегу (Ambassador)', $lastFor(595)['text']);

        // Switch tariff 6 to existing "VIP" tag via button
        $push($this->telegramCallback(595, "p{$projectId}|tariff_vis_set:6.tag", 30));
        $tagScreen2 = $lastFor(595);
        $vipCallback = null;
        foreach (array_merge(...$tagScreen2['reply_markup']['inline_keyboard']) as $btn) {
            if (($btn['text'] ?? '') === 'VIP') {
                $vipCallback = $btn['callback_data'];
            }
        }
        $this->assertNotNull($vipCallback);
        $push($this->telegramCallback(595, $vipCallback, 31));
        $this->assertDatabaseHas('bot_tariffs', ['store_id' => $projectId, 'id' => 6, 'visibility' => 'tag', 'visibility_tag' => 'VIP']);
        $this->assertStringContainsString('— Видимость: По тегу (VIP)', $lastFor(595)['text']);

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $prepBuyer = function (int $buyerId, int $seq) use ($buyerBot): void {
            $buyerBot($this->message($buyerId, '/start', $seq));
            $buyerBot($this->telegramCallback($buyerId, 'set_language:ru', $seq + 1));
        };

        // Seed buyer subscription states on Product 1:
        // 901 = new (no subscription), 902 = active sub, 903 = expired sub, 904 = revoked-only sub, 905 = VIP tag only
        DB::table('bot_product_subscriptions')->insert([
            [
                'store_id' => $projectId, 'id' => 1, 'user_id' => 902, 'product_id' => 1,
                'tariff_id' => 1, 'source' => 'stars:902', 'started_at' => $now - 3600,
                'expires_at' => $now + 86400, 'revoked' => 0,
            ],
            [
                'store_id' => $projectId, 'id' => 2, 'user_id' => 903, 'product_id' => 1,
                'tariff_id' => 1, 'source' => 'stars:903', 'started_at' => $now - 10 * 86400,
                'expires_at' => $now - 60, 'revoked' => 0,
            ],
            [
                'store_id' => $projectId, 'id' => 3, 'user_id' => 904, 'product_id' => 1,
                'tariff_id' => 1, 'source' => 'stars:904', 'started_at' => $now - 10 * 86400,
                'expires_at' => $now + 86400, 'revoked' => 1,
            ],
        ]);

        // 901 (new): sees all (1) and new (2); VIP folder (6), purchased (3), active (4), inactive (5) hidden
        $prepBuyer(901, 100);
        $buyerBot($this->telegramCallback(901, 'product:1', 102));
        $p1New = $lastFor(901);
        $this->assertContains('tariff:1', $callbacks($p1New));
        $this->assertContains('tariff:2', $callbacks($p1New));
        $this->assertNotContains('tariff:3', $callbacks($p1New));
        $this->assertNotContains('tariff:4', $callbacks($p1New));
        $this->assertNotContains('tariff:5', $callbacks($p1New));
        $this->assertNotContains('prod_folder:1.1', $callbacks($p1New));

        // Direct callback to hidden tariff is blocked with tariff_visibility_unavailable
        $buyerBot($this->telegramCallback(901, 'tariff:4', 103));
        $this->assertSame(BotLocale::text('ru', 'tariff_visibility_unavailable'), $lastFor(901)['text']);
        $buyerBot($this->telegramCallback(901, 'buy_tariff:4', 104));
        $this->assertSame(BotLocale::text('ru', 'tariff_visibility_unavailable'), $lastFor(901)['text']);

        // 902 (active on Product 1): sees all (1), purchased (3), active (4); STILL counts as "new" on Product 2!
        $prepBuyer(902, 200);
        $buyerBot($this->telegramCallback(902, 'product:1', 202));
        $p1Active = $lastFor(902);
        $this->assertContains('tariff:1', $callbacks($p1Active));
        $this->assertContains('tariff:3', $callbacks($p1Active));
        $this->assertContains('tariff:4', $callbacks($p1Active));
        $this->assertNotContains('tariff:2', $callbacks($p1Active));
        $this->assertNotContains('tariff:5', $callbacks($p1Active));
        $this->assertNotContains('prod_folder:1.1', $callbacks($p1Active));

        $buyerBot($this->telegramCallback(902, 'product:2', 203));
        $this->assertContains('tariff:7', $callbacks($lastFor(902)));

        // Once 902 gets Product 2 too, Product 2 has 0 visible tariffs -> shows notice and hides tariff:7
        DB::table('bot_product_subscriptions')->insert([
            'store_id' => $projectId, 'id' => 4, 'user_id' => 902, 'product_id' => 2,
            'tariff_id' => 7, 'source' => 'stars:902-p2', 'started_at' => $now - 10,
            'expires_at' => $now + 86400, 'revoked' => 0,
        ]);
        $buyerBot($this->telegramCallback(902, 'product:2', 204));
        $p2After = $lastFor(902);
        $this->assertNotContains('tariff:7', $callbacks($p2After));
        $this->assertStringContainsString(BotLocale::text('ru', 'no_visible_tariffs'), $p2After['text']);

        // 903 (expired on Product 1): sees all (1), purchased (3), inactive (5); does NOT see new (2) or active (4)
        $prepBuyer(903, 300);
        $buyerBot($this->telegramCallback(903, 'product:1', 302));
        $p1Inactive = $lastFor(903);
        $this->assertContains('tariff:1', $callbacks($p1Inactive));
        $this->assertContains('tariff:3', $callbacks($p1Inactive));
        $this->assertContains('tariff:5', $callbacks($p1Inactive));
        $this->assertNotContains('tariff:2', $callbacks($p1Inactive));
        $this->assertNotContains('tariff:4', $callbacks($p1Inactive));

        // 904 (revoked-only on Product 1): treated as not purchased (sees new, not purchased/inactive)
        $prepBuyer(904, 400);
        $buyerBot($this->telegramCallback(904, 'product:1', 402));
        $p1Revoked = $lastFor(904);
        $this->assertContains('tariff:1', $callbacks($p1Revoked));
        $this->assertContains('tariff:2', $callbacks($p1Revoked));
        $this->assertNotContains('tariff:3', $callbacks($p1Revoked));
        $this->assertNotContains('tariff:5', $callbacks($p1Revoked));

        // 905 (carries 'VIP' tag): sees VIP folder and tariff 6 inside it, and can open tariff:6
        $prepBuyer(905, 500);
        $buyerBot($this->telegramCallback(905, 'product:1', 502));
        $this->assertContains('prod_folder:1.1', $callbacks($lastFor(905)));
        $buyerBot($this->telegramCallback(905, 'prod_folder:1.1', 503));
        $this->assertContains('tariff:6', $callbacks($lastFor(905)));
        $buyerBot($this->telegramCallback(905, 'tariff:6', 504));
        $this->assertContains('buy_tariff:6', $callbacks($lastFor(905)));

        // Pre-checkout rejects a stale "new"-only Stars invoice if the user gained a subscription mid-checkout
        $buyerBot($this->telegramCallback(901, 'tariff_terms:2', 105));
        $stalePayload = (string) DB::table('bot_orders')->where('store_id', $projectId)->where('user_id', 901)->value('payload');
        DB::table('bot_product_subscriptions')->insert([
            'store_id' => $projectId, 'id' => 5, 'user_id' => 901, 'product_id' => 1,
            'tariff_id' => 1, 'source' => 'midcheckout', 'started_at' => $now, 'expires_at' => $now + 86400, 'revoked' => 0,
        ]);
        $buyerBot(['update_id' => 106, 'pre_checkout_query' => [
            'id' => 'pre-vis-stale', 'from' => ['id' => 901], 'currency' => 'XTR', 'total_amount' => 50, 'invoice_payload' => $stalePayload,
        ]]);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/answerPreCheckoutQuery')
            && $r['pre_checkout_query_id'] === 'pre-vis-stale' && $r['ok'] === false);

        // Seller product preview bypasses visibility filters and shows all tariffs + VIP folder
        $product1PublicId = (string) DB::table('bot_products')->where('store_id', $projectId)->where('id', 1)->value('public_id');
        $prepBuyer(595, 600);
        $buyerBot($this->message(595, '/start preview_'.$product1PublicId, 602));
        $previewScreen = $lastFor(595);
        $this->assertContains('prod_folder:1.1', $callbacks($previewScreen));
        $this->assertContains('tariff:2', $callbacks($previewScreen));
        $this->assertContains('tariff:3', $callbacks($previewScreen));
        $this->assertContains('tariff:4', $callbacks($previewScreen));
        $this->assertContains('tariff:5', $callbacks($previewScreen));
    }

    private function enableStarsPaymentSystem(int $storeId = 0): void
    {
        $nextId = 1 + (int) DB::table('bot_payment_systems')->where('store_id', $storeId)->max('id');
        DB::table('bot_payment_systems')->insert([
            'store_id' => $storeId,
            'id' => $nextId,
            'public_id' => 'ps_teststars'.str_pad((string) $storeId, 4, '0', STR_PAD_LEFT).$nextId,
            'provider' => 'stars',
            'title' => 'Telegram Stars ⭐',
            'default_currency' => 'XTR',
            'currencies' => json_encode(['XTR'], JSON_THROW_ON_ERROR),
            'created_at' => time(),
        ]);
    }

    public function test_paypal_payment_system_wizard_multi_currency_checkout_and_webhook(): void
    {
        $paypalStatus = 'APPROVED';
        $captureStatus = 'COMPLETED';
        $createdRef = '';
        $createdCurrency = '';
        $createdValue = '';

        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$paypalStatus, &$captureStatus, &$createdRef, &$createdCurrency, &$createdValue) {
            $url = $request->url();
            if (str_ends_with($url, '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['id' => 992, 'username' => 'paypal_project_bot', 'is_bot' => true]]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }
            if ($url === 'https://api-m.paypal.com/v1/oauth2/token') {
                return Http::response(['access_token' => 'pp_live_token_123', 'token_type' => 'Bearer']);
            }
            if ($url === 'https://api-m.paypal.com/v2/checkout/orders') {
                $body = json_decode($request->body(), true);
                $unit = $body['purchase_units'][0] ?? [];
                $createdRef = (string) ($unit['reference_id'] ?? '');
                $createdCurrency = (string) ($unit['amount']['currency_code'] ?? '');
                $createdValue = (string) ($unit['amount']['value'] ?? '');

                return Http::response([
                    'id' => 'PP-ORDER-777',
                    'status' => 'PAYER_ACTION_REQUIRED',
                    'links' => [
                        ['rel' => 'payer-action', 'href' => 'https://www.paypal.com/checkoutnow?token=PP-ORDER-777'],
                    ],
                ]);
            }
            if ($url === 'https://api-m.paypal.com/v2/checkout/orders/PP-ORDER-777/capture') {
                $paypalStatus = 'COMPLETED';

                return Http::response(['id' => 'PP-ORDER-777', 'status' => 'COMPLETED']);
            }
            if ($url === 'https://api-m.paypal.com/v2/checkout/orders/PP-ORDER-777') {
                $unit = [
                    'reference_id' => $createdRef,
                    'amount' => ['currency_code' => $createdCurrency, 'value' => $createdValue],
                ];
                if ($paypalStatus === 'COMPLETED') {
                    $unit['payments'] = [
                        'captures' => [[
                            'id' => 'CAP-777',
                            'status' => $captureStatus,
                            'amount' => ['currency_code' => $createdCurrency, 'value' => $createdValue],
                        ]],
                    ];
                }

                return Http::response([
                    'id' => 'PP-ORDER-777',
                    'status' => $paypalStatus,
                    'purchase_units' => [$unit],
                ]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        config(['bot.admin_id' => 1]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };

        // Seller creates project & connects bot
        $push($this->message(563, '/start', 1));
        $push($this->telegramCallback(563, 'set_language:ru', 2));
        $push($this->message(563, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(563, 'connect_project', 4));
        $push($this->message(563, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(563, "p{$projectId}|connect_bot", 6));
        $push($this->message(563, '992:paypal_project_bot_secret', 7));

        // Payment services -> PayPal guide & entity verification (including blockquote)
        $push($this->telegramCallback(563, "p{$projectId}|ps_cat:services", 10));
        $this->assertSame(["p{$projectId}|ps_create:stripe", "p{$projectId}|ps_create:wayforpay", "p{$projectId}|ps_create:paypal", "p{$projectId}|ps_create:freedompay_kz", "p{$projectId}|ps_create:freedompay_kg", "p{$projectId}|ps_create:freedompay_uz", "p{$projectId}|ps_create:yoomoney", "p{$projectId}|ps_create:robokassa_kz", "p{$projectId}|ps_add"], $callbacks($lastFor(563)));

        $push($this->telegramCallback(563, "p{$projectId}|ps_create:paypal", 11));
        $guide = $lastFor(563);
        $this->assertStringContainsString('🆕 Добавление платёжной системы: PayPal', $guide['text']);
        $this->assertStringContainsString('8. Отправьте в данный чат скопированные параметры через двоеточие', $guide['text']);
        $expectedExample = 'AbhlelxTb7rOnHLNCdBJbdIEzY5MyKnkSV7rpMipkzGzl3H3JammYUfurspOhfZkOMPsLYK99De5WkD3:MLdfDqcBGWHUF7OGrE6kWegd253003mHafr3KIx4dhj5xeQxCek0Lw5DcturtbHZ0bOzxSTTrGvKhk3O';
        $this->assertStringContainsString($expectedExample, $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:services"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        $quotes = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'blockquote') {
                $quotes[] = $piece;
            }
        }
        $this->assertSame('https://developer.paypal.com/dashboard/applications/live', $links['PayPal'] ?? null);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);
        $this->assertContains('Apps & Credentials', $bolds);
        $this->assertContains('Live', $bolds);
        $this->assertContains('REST API apps', $bolds);
        $this->assertContains('Create App', $bolds);
        $this->assertContains('App Name', $bolds);
        $this->assertContains('Jogos', $bolds);
        $this->assertContains('Client ID', $bolds);
        $this->assertContains('Secret', $bolds);
        $this->assertContains($expectedExample, $quotes);

        // Reject invalid credentials, then accept ClientID:Secret & auto-delete message
        $push($this->message(563, 'short:bad', 12));
        $this->assertStringContainsString('Некорректный формат данных', $lastFor(563)['text']);
        $push($this->message(563, $expectedExample, 13));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 13);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'paypal')->first();
        $this->assertNotNull($ps);
        $this->assertStringNotContainsString('AbhlelxTb7rOnHLNCdBJbdIEzY5MyKnkSV7rpMipkzGzl3H3JammYUfurspOhfZkOMPsLYK99De5WkD3', (string) $ps->credentials);
        $this->assertSame('PayPal', $ps->title);
        $this->assertSame('USD', $ps->default_currency);
        $this->assertSame(['USD'], json_decode((string) $ps->currencies, true));
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'paypal', 'enabled' => 1]);

        $expectedWebhook = "https://bot.test/api/webhooks/paypal/{$projectId}";
        $card = $lastFor(563);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('— 🇺🇸 USD', $card['text']);

        // Rotate keys also renders blockquote example
        $push($this->telegramCallback(563, "p{$projectId}|ps_keys:{$ps->id}", 14));
        $editGuide = $lastFor(563);
        $this->assertStringContainsString('🔑 Обновление ключей: PayPal', $editGuide['text']);
        $editQuotes = array_map(
            static fn (array $e): string => $entitySub($editGuide['text'], $e),
            array_filter($editGuide['entities'], static fn (array $e): bool => ($e['type'] ?? '') === 'blockquote'),
        );
        $this->assertContains($expectedExample, $editQuotes);
        $push($this->message(563, 'LiveClientIdRotated123456:LiveSecretRotated987654', 15));

        // Create product + EUR tariff (converted to USD via stored FX rate)
        DB::table('bot_currency_rates')->upsert([
            ['code' => 'USD', 'rate_per_usd' => 1.0, 'updated_at' => time()],
            ['code' => 'EUR', 'rate_per_usd' => 0.92, 'updated_at' => time()],
        ], ['code'], ['rate_per_usd', 'updated_at']);

        DB::table('bot_courses')->insert([
            'store_id' => $projectId, 'id' => 1, 'title' => 'Yoga Course', 'description' => 'Desc', 'stars' => 0, 'days' => 30, 'published' => 1,
        ]);
        DB::table('bot_products')->insert([
            'store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_paypal1', 'title' => 'Yoga Pack', 'published' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_product_resources')->insert([
            'store_id' => $projectId, 'product_id' => 1, 'course_id' => 1,
        ]);
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 1, 'product_id' => 1,
            'title' => 'Pro EUR', 'currency' => 'EUR', 'amount' => 9200, 'days' => 30, 'enabled' => 1, 'created_at' => time(),
        ]);

        // Buyer checks out via PayPal in project bot (with order_email disabled for direct flow)
        DB::table('bot_bot_settings')->insert([
            'store_id' => $projectId, 'name' => 'slot_disabled_order_email', 'value' => '1',
        ]);
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $pushProject($this->message(801, '/start', 1));
        $pushProject($this->telegramCallback(801, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(801, 'tariff:1', 3));
        $this->assertContains("buy_paypal:1.{$ps->id}", $callbacks($lastFor(801)));

        $pushProject($this->telegramCallback(801, "buy_paypal:1.{$ps->id}", 4));
        $invoiceMsg = $lastFor(801);
        $this->assertStringContainsString('Оплата через PayPal', $invoiceMsg['text']);
        $this->assertSame('USD', $createdCurrency);
        $this->assertSame('100.00', $createdValue);
        $this->assertSame('https://www.paypal.com/checkoutnow?token=PP-ORDER-777', $invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);

        $order = DB::table('bot_paypal_orders')->where('store_id', $projectId)->where('user_id', 801)->first();
        $this->assertNotNull($order);
        $this->assertSame('pending', $order->state);
        $this->assertSame('PP-ORDER-777', $order->gateway_id);

        // Buyer taps "Check payment" -> captures APPROVED order & grants access
        $pushProject($this->telegramCallback(801, "paypal_check:{$order->id}", 5));
        $this->assertDatabaseHas('bot_paypal_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'gateway_payment' => 'CAP-777']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 801, 'product_id' => 1, 'revoked' => 0]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 801, 'course_id' => 1]);

        // PayPal refund webhook verifies via API and revokes access
        $captureStatus = 'REFUNDED';
        $this->postJson("/api/webhooks/paypal/{$projectId}", [
            'event_type' => 'PAYMENT.CAPTURE.REFUNDED',
            'resource' => [
                'supplementary_data' => [
                    'related_ids' => ['order_id' => 'PP-ORDER-777'],
                ],
            ],
        ])->assertOk();
        $this->assertDatabaseHas('bot_paypal_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'refunded']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 801, 'product_id' => 1, 'revoked' => 1]);
        $this->assertDatabaseMissing('bot_access_grants', ['store_id' => $projectId, 'user_id' => 801, 'course_id' => 1]);
    }

    public function test_freedompay_kz_payment_system_wizard_multi_currency_checkout_and_webhook(): void
    {
        $secret = 'Xk8qV2mL9pT4rZ7w';
        $fpSign = static function (string $script, array $data, string $key): string {
            unset($data['pg_sig']);
            ksort($data, SORT_STRING);

            return md5(implode(';', [$script, ...array_values($data), $key]));
        };
        $createdRef = '';
        $createdCurrency = '';
        $createdAmount = '';

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($fpSign, &$secret, &$createdRef, &$createdCurrency, &$createdAmount) {
            $url = $request->url();
            if (str_ends_with($url, '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['id' => 993, 'username' => 'fpkz_project_bot', 'is_bot' => true]]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }
            if ($url === 'https://api.freedompay.kz/init_payment') {
                parse_str($request->body(), $fields);
                $createdRef = (string) ($fields['pg_order_id'] ?? '');
                $createdCurrency = (string) ($fields['pg_currency'] ?? '');
                $createdAmount = (string) ($fields['pg_amount'] ?? '');
                $reply = [
                    'pg_status' => 'ok',
                    'pg_payment_id' => '908070',
                    'pg_redirect_url' => 'https://api.freedompay.kz/pay.html?customer=908070',
                    'pg_salt' => 'resp_salt_1',
                ];
                $reply['pg_sig'] = $fpSign('init_payment', $reply, $secret);
                $xml = '<response>';
                foreach ($reply as $k => $v) {
                    $xml .= "<{$k}>".htmlspecialchars($v, ENT_XML1, 'UTF-8')."</{$k}>";
                }
                $xml .= '</response>';

                return Http::response($xml, 200, ['Content-Type' => 'application/xml']);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        config(['bot.admin_id' => 1]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };

        // Seller creates project & connects bot
        $push($this->message(564, '/start', 1));
        $push($this->telegramCallback(564, 'set_language:ru', 2));
        $push($this->message(564, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(564, 'connect_project', 4));
        $push($this->message(564, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(564, "p{$projectId}|connect_bot", 6));
        $push($this->message(564, '993:fpkz_project_bot_secret', 7));

        // Payment services -> FreedomPay KZ guide & entity verification (including blockquote)
        $push($this->telegramCallback(564, "p{$projectId}|ps_cat:services", 10));
        $this->assertSame(["p{$projectId}|ps_create:stripe", "p{$projectId}|ps_create:wayforpay", "p{$projectId}|ps_create:paypal", "p{$projectId}|ps_create:freedompay_kz", "p{$projectId}|ps_create:freedompay_kg", "p{$projectId}|ps_create:freedompay_uz", "p{$projectId}|ps_create:yoomoney", "p{$projectId}|ps_create:robokassa_kz", "p{$projectId}|ps_add"], $callbacks($lastFor(564)));

        $push($this->telegramCallback(564, "p{$projectId}|ps_create:freedompay_kz", 11));
        $guide = $lastFor(564);
        $this->assertStringContainsString('🆕 Добавление платёжной системы: FreedomPay KZ', $guide['text']);
        $this->assertStringContainsString('4. Отправьте в данный чат скопированные параметры через двоеточие', $guide['text']);
        $expectedExample = '548712:Xk8qV2mL9pT4rZ7w';
        $this->assertStringContainsString($expectedExample, $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:services"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        $quotes = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'blockquote') {
                $quotes[] = $piece;
            }
        }
        $this->assertSame('https://my.freedompay.kz', $links['FreedomPay KZ'] ?? null);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);
        $this->assertContains('Settings → Merchants', $bolds);
        $this->assertContains('Merchant ID', $bolds);
        $this->assertContains('Developers', $bolds);
        $this->assertContains('секретный ключ для приёма платежей', $bolds);
        $this->assertContains($expectedExample, $quotes);

        // Reject invalid credentials, then accept MerchantID:Secret & auto-delete message
        $push($this->message(564, 'abc:short', 12));
        $this->assertStringContainsString('Некорректный формат данных', $lastFor(564)['text']);
        $push($this->message(564, $expectedExample, 13));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 13);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'freedompay_kz')->first();
        $this->assertNotNull($ps);
        $this->assertStringNotContainsString($secret, (string) $ps->credentials);
        $this->assertSame('FreedomPay KZ', $ps->title);
        $this->assertSame('KZT', $ps->default_currency);
        $this->assertSame(['KZT'], json_decode((string) $ps->currencies, true));
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'freedompay_kz', 'enabled' => 1]);

        $expectedWebhook = "https://bot.test/api/webhooks/freedompay_kz/{$projectId}";
        $card = $lastFor(564);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('— 🇰🇿 KZT', $card['text']);

        // Create product + USD tariff (converted to KZT via stored FX rate)
        DB::table('bot_currency_rates')->upsert([
            ['code' => 'USD', 'rate_per_usd' => 1.0, 'updated_at' => time()],
            ['code' => 'KZT', 'rate_per_usd' => 500.0, 'updated_at' => time()],
        ], ['code'], ['rate_per_usd', 'updated_at']);

        DB::table('bot_courses')->insert([
            'store_id' => $projectId, 'id' => 1, 'title' => 'Stretch Course', 'description' => 'Desc', 'stars' => 0, 'days' => 30, 'published' => 1,
        ]);
        DB::table('bot_products')->insert([
            'store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_fpkz1', 'title' => 'Stretch Pack', 'published' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_product_resources')->insert([
            'store_id' => $projectId, 'product_id' => 1, 'course_id' => 1,
        ]);
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 1, 'product_id' => 1,
            'title' => 'Pro USD', 'currency' => 'USD', 'amount' => 1000, 'days' => 30, 'enabled' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_bot_settings')->insert([
            'store_id' => $projectId, 'name' => 'slot_disabled_order_email', 'value' => '1',
        ]);

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $pushProject($this->message(802, '/start', 1));
        $pushProject($this->telegramCallback(802, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(802, 'tariff:1', 3));
        $this->assertContains("buy_freedompay_kz:1.{$ps->id}", $callbacks($lastFor(802)));

        $pushProject($this->telegramCallback(802, "buy_freedompay_kz:1.{$ps->id}", 4));
        $invoiceMsg = $lastFor(802);
        $this->assertStringContainsString('Оплата через FreedomPay KZ', $invoiceMsg['text']);
        $this->assertSame('KZT', $createdCurrency);
        $this->assertSame('5000.00', $createdAmount);
        $this->assertSame('https://api.freedompay.kz/pay.html?customer=908070', $invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);

        $order = DB::table('bot_freedompay_kz_orders')->where('store_id', $projectId)->where('user_id', 802)->first();
        $this->assertNotNull($order);
        $this->assertSame('pending', $order->state);
        $this->assertSame('908070', $order->gateway_id);

        // Signed FreedomPay KZ webhook grants access & returns signed XML acknowledgment
        $callbackPayload = [
            'pg_order_id' => $createdRef,
            'pg_payment_id' => '908070',
            'pg_amount' => '5000.00',
            'pg_currency' => 'KZT',
            'pg_result' => '1',
            'pg_testing_mode' => '0',
            'pg_salt' => 'cb_salt_99',
        ];
        $callbackPayload['pg_sig'] = $fpSign((string) $projectId, $callbackPayload, $secret);
        $webhookRes = $this->call(
            'POST',
            "/api/webhooks/freedompay_kz/{$projectId}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($callbackPayload),
        );
        $webhookRes->assertOk();
        $this->assertStringContainsString('<pg_status>ok</pg_status>', $webhookRes->getContent());
        $this->assertDatabaseHas('bot_freedompay_kz_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'gateway_payment' => '908070']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 802, 'product_id' => 1, 'revoked' => 0]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 802, 'course_id' => 1]);
    }

    public function test_freedompay_kg_payment_system_wizard_multi_currency_checkout_and_webhook(): void
    {
        $secret = 'Xk8qV2mL9pT4rZ7w';
        $fpSign = static function (string $script, array $data, string $key): string {
            unset($data['pg_sig']);
            ksort($data, SORT_STRING);

            return md5(implode(';', [$script, ...array_values($data), $key]));
        };
        $createdRef = '';
        $createdCurrency = '';
        $createdAmount = '';

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($fpSign, &$secret, &$createdRef, &$createdCurrency, &$createdAmount) {
            $url = $request->url();
            if (str_ends_with($url, '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['id' => 994, 'username' => 'fpkg_project_bot', 'is_bot' => true]]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }
            if ($url === 'https://api.freedompay.kg/init_payment.php') {
                parse_str($request->body(), $fields);
                $createdRef = (string) ($fields['pg_order_id'] ?? '');
                $createdCurrency = (string) ($fields['pg_currency'] ?? '');
                $createdAmount = (string) ($fields['pg_amount'] ?? '');
                $reply = [
                    'pg_status' => 'ok',
                    'pg_payment_id' => '918171',
                    'pg_redirect_url' => 'https://api.freedompay.kg/pay.html?customer=918171',
                    'pg_salt' => 'resp_salt_kg1',
                ];
                $reply['pg_sig'] = $fpSign('init_payment.php', $reply, $secret);
                $xml = '<response>';
                foreach ($reply as $k => $v) {
                    $xml .= "<{$k}>".htmlspecialchars($v, ENT_XML1, 'UTF-8')."</{$k}>";
                }
                $xml .= '</response>';

                return Http::response($xml, 200, ['Content-Type' => 'application/xml']);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        config(['bot.admin_id' => 1]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };

        // Seller creates project & connects bot
        $push($this->message(565, '/start', 1));
        $push($this->telegramCallback(565, 'set_language:ru', 2));
        $push($this->message(565, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(565, 'connect_project', 4));
        $push($this->message(565, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(565, "p{$projectId}|connect_bot", 6));
        $push($this->message(565, '994:fpkg_project_bot_secret', 7));

        // Payment services -> FreedomPay KG guide & entity verification (including blockquote)
        $push($this->telegramCallback(565, "p{$projectId}|ps_cat:services", 10));
        $this->assertSame(["p{$projectId}|ps_create:stripe", "p{$projectId}|ps_create:wayforpay", "p{$projectId}|ps_create:paypal", "p{$projectId}|ps_create:freedompay_kz", "p{$projectId}|ps_create:freedompay_kg", "p{$projectId}|ps_create:freedompay_uz", "p{$projectId}|ps_create:yoomoney", "p{$projectId}|ps_create:robokassa_kz", "p{$projectId}|ps_add"], $callbacks($lastFor(565)));

        $push($this->telegramCallback(565, "p{$projectId}|ps_create:freedompay_kg", 11));
        $guide = $lastFor(565);
        $this->assertStringContainsString('🆕 Добавление платёжной системы: FreedomPay KG', $guide['text']);
        $expectedExample = '548712:Xk8qV2mL9pT4rZ7w';
        $this->assertStringContainsString($expectedExample, $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:services"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        $quotes = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'blockquote') {
                $quotes[] = $piece;
            }
        }
        $this->assertSame('https://my.freedompay.kg', $links['FreedomPay KG'] ?? null);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);
        $this->assertContains('Settings → Merchants', $bolds);
        $this->assertContains('Merchant ID', $bolds);
        $this->assertContains('Developers', $bolds);
        $this->assertContains('секретный ключ для приёма платежей', $bolds);
        $this->assertContains($expectedExample, $quotes);

        // Reject invalid credentials, then accept MerchantID:Secret & auto-delete message
        $push($this->message(565, 'bad:key', 12));
        $this->assertStringContainsString('Некорректный формат данных', $lastFor(565)['text']);
        $push($this->message(565, '#'.$expectedExample, 13));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 13);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'freedompay_kg')->first();
        $this->assertNotNull($ps);
        $this->assertStringNotContainsString($secret, (string) $ps->credentials);
        $this->assertSame('FreedomPay KG', $ps->title);
        $this->assertSame('KGS', $ps->default_currency);
        $this->assertSame(['KGS'], json_decode((string) $ps->currencies, true));
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'freedompay_kg', 'enabled' => 1]);

        $expectedWebhook = "https://bot.test/api/webhooks/freedompay_kg/{$projectId}";
        $card = $lastFor(565);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('— 🇰🇬 KGS', $card['text']);

        // Create product + USD tariff (converted to KGS via stored FX rate)
        DB::table('bot_currency_rates')->upsert([
            ['code' => 'USD', 'rate_per_usd' => 1.0, 'updated_at' => time()],
            ['code' => 'KGS', 'rate_per_usd' => 87.0, 'updated_at' => time()],
        ], ['code'], ['rate_per_usd', 'updated_at']);

        DB::table('bot_courses')->insert([
            'store_id' => $projectId, 'id' => 1, 'title' => 'Stretch Course', 'description' => 'Desc', 'stars' => 0, 'days' => 30, 'published' => 1,
        ]);
        DB::table('bot_products')->insert([
            'store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_fpkg1', 'title' => 'Stretch Pack', 'published' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_product_resources')->insert([
            'store_id' => $projectId, 'product_id' => 1, 'course_id' => 1,
        ]);
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 1, 'product_id' => 1,
            'title' => 'Pro USD', 'currency' => 'USD', 'amount' => 1000, 'days' => 30, 'enabled' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_bot_settings')->insert([
            'store_id' => $projectId, 'name' => 'slot_disabled_order_email', 'value' => '1',
        ]);

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $pushProject($this->message(803, '/start', 1));
        $pushProject($this->telegramCallback(803, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(803, 'tariff:1', 3));
        $this->assertContains("buy_freedompay_kg:1.{$ps->id}", $callbacks($lastFor(803)));

        $pushProject($this->telegramCallback(803, "buy_freedompay_kg:1.{$ps->id}", 4));
        $invoiceMsg = $lastFor(803);
        $this->assertStringContainsString('Оплата через FreedomPay KG', $invoiceMsg['text']);
        $this->assertSame('KGS', $createdCurrency);
        $this->assertSame('870.00', $createdAmount);
        $this->assertSame('https://api.freedompay.kg/pay.html?customer=918171', $invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);

        $order = DB::table('bot_freedompay_kg_orders')->where('store_id', $projectId)->where('user_id', 803)->first();
        $this->assertNotNull($order);
        $this->assertSame('pending', $order->state);
        $this->assertSame('918171', $order->gateway_id);

        // Signed FreedomPay KG webhook grants access & returns signed XML acknowledgment
        $callbackPayload = [
            'pg_order_id' => $createdRef,
            'pg_payment_id' => '918171',
            'pg_amount' => '870.00',
            'pg_currency' => 'KGS',
            'pg_result' => '1',
            'pg_testing_mode' => '0',
            'pg_salt' => 'cb_salt_kg99',
        ];
        $callbackPayload['pg_sig'] = $fpSign((string) $projectId, $callbackPayload, $secret);
        $webhookRes = $this->call(
            'POST',
            "/api/webhooks/freedompay_kg/{$projectId}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($callbackPayload),
        );
        $webhookRes->assertOk();
        $this->assertStringContainsString('<pg_status>ok</pg_status>', $webhookRes->getContent());
        $this->assertDatabaseHas('bot_freedompay_kg_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'gateway_payment' => '918171']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 803, 'product_id' => 1, 'revoked' => 0]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 803, 'course_id' => 1]);
    }

    public function test_freedompay_uz_payment_system_wizard_multi_currency_checkout_and_webhook(): void
    {
        $secret = 'Xk8qV2mL9pT4rZ7w';
        $fpSign = static function (string $script, array $data, string $key): string {
            unset($data['pg_sig']);
            ksort($data, SORT_STRING);

            return md5(implode(';', [$script, ...array_values($data), $key]));
        };
        $createdRef = '';
        $createdCurrency = '';
        $createdAmount = '';

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($fpSign, &$secret, &$createdRef, &$createdCurrency, &$createdAmount) {
            $url = $request->url();
            if (str_ends_with($url, '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['id' => 996, 'username' => 'fpuz_project_bot', 'is_bot' => true]]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }
            if ($url === 'https://api.freedompay.uz/init_payment.php') {
                parse_str($request->body(), $fields);
                $createdRef = (string) ($fields['pg_order_id'] ?? '');
                $createdCurrency = (string) ($fields['pg_currency'] ?? '');
                $createdAmount = (string) ($fields['pg_amount'] ?? '');
                $reply = [
                    'pg_status' => 'ok',
                    'pg_payment_id' => '928272',
                    'pg_redirect_url' => 'https://api.freedompay.uz/pay.html?customer=928272',
                    'pg_salt' => 'resp_salt_uz1',
                ];
                $reply['pg_sig'] = $fpSign('init_payment.php', $reply, $secret);
                $xml = '<response>';
                foreach ($reply as $k => $v) {
                    $xml .= "<{$k}>".htmlspecialchars($v, ENT_XML1, 'UTF-8')."</{$k}>";
                }
                $xml .= '</response>';

                return Http::response($xml, 200, ['Content-Type' => 'application/xml']);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        config(['bot.admin_id' => 1]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };

        // Seller creates project & connects bot
        $push($this->message(566, '/start', 1));
        $push($this->telegramCallback(566, 'set_language:ru', 2));
        $push($this->message(566, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(566, 'connect_project', 4));
        $push($this->message(566, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(566, "p{$projectId}|connect_bot", 6));
        $push($this->message(566, '996:fpuz_project_bot_secret', 7));

        // Payment services -> FreedomPay UZ guide & entity verification (including blockquote)
        $push($this->telegramCallback(566, "p{$projectId}|ps_cat:services", 10));
        $this->assertSame(["p{$projectId}|ps_create:stripe", "p{$projectId}|ps_create:wayforpay", "p{$projectId}|ps_create:paypal", "p{$projectId}|ps_create:freedompay_kz", "p{$projectId}|ps_create:freedompay_kg", "p{$projectId}|ps_create:freedompay_uz", "p{$projectId}|ps_create:yoomoney", "p{$projectId}|ps_create:robokassa_kz", "p{$projectId}|ps_add"], $callbacks($lastFor(566)));

        $push($this->telegramCallback(566, "p{$projectId}|ps_create:freedompay_uz", 11));
        $guide = $lastFor(566);
        $this->assertStringContainsString('🆕 Добавление платёжной системы: FreedomPay UZ', $guide['text']);
        $expectedExample = '548712:Xk8qV2mL9pT4rZ7w';
        $this->assertStringContainsString($expectedExample, $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:services"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        $quotes = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'blockquote') {
                $quotes[] = $piece;
            }
        }
        $this->assertSame('https://my.freedompay.uz', $links['FreedomPay UZ'] ?? null);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);
        $this->assertContains('Settings → Merchants', $bolds);
        $this->assertContains('Merchant ID', $bolds);
        $this->assertContains('Developers', $bolds);
        $this->assertContains('секретный ключ для приёма платежей', $bolds);
        $this->assertContains($expectedExample, $quotes);

        // Reject invalid credentials, then accept MerchantID:Secret & auto-delete message
        $push($this->message(566, 'bad:key', 12));
        $this->assertStringContainsString('Некорректный формат данных', $lastFor(566)['text']);
        $push($this->message(566, $expectedExample, 13));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 13);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'freedompay_uz')->first();
        $this->assertNotNull($ps);
        $this->assertStringNotContainsString($secret, (string) $ps->credentials);
        $this->assertSame('FreedomPay UZ', $ps->title);
        $this->assertSame('UZS', $ps->default_currency);
        $this->assertSame(['UZS'], json_decode((string) $ps->currencies, true));
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'freedompay_uz', 'enabled' => 1]);

        $expectedWebhook = "https://bot.test/api/webhooks/freedompay_uz/{$projectId}";
        $card = $lastFor(566);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('— 🇺🇿 UZS', $card['text']);

        // Create product + USD tariff (converted to UZS via stored FX rate)
        DB::table('bot_currency_rates')->upsert([
            ['code' => 'USD', 'rate_per_usd' => 1.0, 'updated_at' => time()],
            ['code' => 'UZS', 'rate_per_usd' => 12800.0, 'updated_at' => time()],
        ], ['code'], ['rate_per_usd', 'updated_at']);

        DB::table('bot_courses')->insert([
            'store_id' => $projectId, 'id' => 1, 'title' => 'Stretch Course', 'description' => 'Desc', 'stars' => 0, 'days' => 30, 'published' => 1,
        ]);
        DB::table('bot_products')->insert([
            'store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_fpuz1', 'title' => 'Stretch Pack', 'published' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_product_resources')->insert([
            'store_id' => $projectId, 'product_id' => 1, 'course_id' => 1,
        ]);
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 1, 'product_id' => 1,
            'title' => 'Pro USD', 'currency' => 'USD', 'amount' => 1000, 'days' => 30, 'enabled' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_bot_settings')->insert([
            'store_id' => $projectId, 'name' => 'slot_disabled_order_email', 'value' => '1',
        ]);

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $pushProject($this->message(804, '/start', 1));
        $pushProject($this->telegramCallback(804, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(804, 'tariff:1', 3));
        $this->assertContains("buy_freedompay_uz:1.{$ps->id}", $callbacks($lastFor(804)));

        $pushProject($this->telegramCallback(804, "buy_freedompay_uz:1.{$ps->id}", 4));
        $invoiceMsg = $lastFor(804);
        $this->assertStringContainsString('Оплата через FreedomPay UZ', $invoiceMsg['text']);
        $this->assertSame('UZS', $createdCurrency);
        $this->assertSame('128000.00', $createdAmount);
        $this->assertSame('https://api.freedompay.uz/pay.html?customer=928272', $invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);

        $order = DB::table('bot_freedompay_uz_orders')->where('store_id', $projectId)->where('user_id', 804)->first();
        $this->assertNotNull($order);
        $this->assertSame('pending', $order->state);
        $this->assertSame('928272', $order->gateway_id);

        // Signed FreedomPay UZ webhook grants access & returns signed XML acknowledgment
        $callbackPayload = [
            'pg_order_id' => $createdRef,
            'pg_payment_id' => '928272',
            'pg_amount' => '128000.00',
            'pg_currency' => 'UZS',
            'pg_result' => '1',
            'pg_testing_mode' => '0',
            'pg_salt' => 'cb_salt_uz99',
        ];
        $callbackPayload['pg_sig'] = $fpSign((string) $projectId, $callbackPayload, $secret);
        $webhookRes = $this->call(
            'POST',
            "/api/webhooks/freedompay_uz/{$projectId}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($callbackPayload),
        );
        $webhookRes->assertOk();
        $this->assertStringContainsString('<pg_status>ok</pg_status>', $webhookRes->getContent());
        $this->assertDatabaseHas('bot_freedompay_uz_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'gateway_payment' => '928272']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 804, 'product_id' => 1, 'revoked' => 0]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 804, 'course_id' => 1]);
    }

    public function test_yoomoney_payment_system_wizard_multi_currency_checkout_and_webhook(): void
    {
        $secret = 'tKuSM410BmG97Qp3gl7G6HJ3';

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_ends_with($url, '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['id' => 997, 'username' => 'ym_project_bot', 'is_bot' => true]]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        config(['bot.admin_id' => 1]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };

        // Seller creates project & connects bot
        $push($this->message(567, '/start', 1));
        $push($this->telegramCallback(567, 'set_language:ru', 2));
        $push($this->message(567, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(567, 'connect_project', 4));
        $push($this->message(567, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(567, "p{$projectId}|connect_bot", 6));
        $push($this->message(567, '997:ym_project_bot_secret', 7));

        // Payment services -> ЮMoney guide & entity verification (including extra link & blockquote)
        $push($this->telegramCallback(567, "p{$projectId}|ps_cat:services", 10));
        $this->assertSame(["p{$projectId}|ps_create:stripe", "p{$projectId}|ps_create:wayforpay", "p{$projectId}|ps_create:paypal", "p{$projectId}|ps_create:freedompay_kz", "p{$projectId}|ps_create:freedompay_kg", "p{$projectId}|ps_create:freedompay_uz", "p{$projectId}|ps_create:yoomoney", "p{$projectId}|ps_create:robokassa_kz", "p{$projectId}|ps_add"], $callbacks($lastFor(567)));

        $push($this->telegramCallback(567, "p{$projectId}|ps_create:yoomoney", 11));
        $guide = $lastFor(567);
        $expectedWebhook = "https://bot.test/api/webhooks/yoomoney/{$projectId}";
        $expectedExample = '4111116744723509:tKuSM410BmG97Qp3gl7G6HJ3';
        $this->assertStringContainsString('🆕 Добавление платёжной системы: ЮMoney', $guide['text']);
        $this->assertStringContainsString($expectedWebhook, $guide['text']);
        $this->assertStringContainsString($expectedExample, $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:services"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        $quotes = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'blockquote') {
                $quotes[] = $piece;
            }
        }
        $this->assertSame('https://yoomoney.ru', $links['ЮMoney'] ?? null);
        $this->assertSame('https://yoomoney.ru/transfer/myservices/http-notification', $links['серверных уведомлений'] ?? null);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);
        $this->assertContains('Мой аккаунт', $bolds);
        $this->assertContains('Идентификатор кошелька', $bolds);
        $this->assertContains('Куда отправлять (URL сайта)', $bolds);
        $this->assertContains('Отправлять HTTP-уведомления', $bolds);
        $this->assertContains('Секрет для проверки подлинности', $bolds);
        $this->assertContains('Готово', $bolds);
        $this->assertContains($expectedExample, $quotes);

        // Reject invalid credentials, then accept WalletID:Secret & auto-delete message
        $push($this->message(567, '123:short', 12));
        $this->assertStringContainsString('Некорректный формат данных', $lastFor(567)['text']);
        $push($this->message(567, $expectedExample, 13));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 13);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'yoomoney')->first();
        $this->assertNotNull($ps);
        $this->assertStringNotContainsString($secret, (string) $ps->credentials);
        $this->assertSame('ЮMoney', $ps->title);
        $this->assertSame('RUB', $ps->default_currency);
        $this->assertSame(['RUB'], json_decode((string) $ps->currencies, true));
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'yoomoney', 'enabled' => 1]);

        $card = $lastFor(567);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('RUB', $card['text']);

        // Create product + USD tariff (converted to RUB via stored FX rate)
        DB::table('bot_currency_rates')->upsert([
            ['code' => 'USD', 'rate_per_usd' => 1.0, 'updated_at' => time()],
            ['code' => 'RUB', 'rate_per_usd' => 90.0, 'updated_at' => time()],
        ], ['code'], ['rate_per_usd', 'updated_at']);

        DB::table('bot_courses')->insert([
            'store_id' => $projectId, 'id' => 1, 'title' => 'Stretch Course', 'description' => 'Desc', 'stars' => 0, 'days' => 30, 'published' => 1,
        ]);
        DB::table('bot_products')->insert([
            'store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_ym1', 'title' => 'Stretch Pack', 'published' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_product_resources')->insert([
            'store_id' => $projectId, 'product_id' => 1, 'course_id' => 1,
        ]);
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 1, 'product_id' => 1,
            'title' => 'Pro USD', 'currency' => 'USD', 'amount' => 1000, 'days' => 30, 'enabled' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_bot_settings')->insert([
            'store_id' => $projectId, 'name' => 'slot_disabled_order_email', 'value' => '1',
        ]);

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $pushProject($this->message(805, '/start', 1));
        $pushProject($this->telegramCallback(805, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(805, 'tariff:1', 3));
        $this->assertContains("buy_yoomoney:1.{$ps->id}", $callbacks($lastFor(805)));

        $pushProject($this->telegramCallback(805, "buy_yoomoney:1.{$ps->id}", 4));
        $invoiceMsg = $lastFor(805);
        $this->assertStringContainsString('Оплата через ЮMoney', $invoiceMsg['text']);
        $payUrl = (string) ($invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? '');
        $this->assertStringStartsWith('https://yoomoney.ru/quickpay/confirm?', $payUrl);
        $this->assertStringContainsString('receiver=4111116744723509', $payUrl);
        $this->assertStringContainsString('sum=900.00', $payUrl);

        $order = DB::table('bot_yoomoney_orders')->where('store_id', $projectId)->where('user_id', 805)->first();
        $this->assertNotNull($order);
        $this->assertSame('pending', $order->state);

        // Standard YooMoney sha1_hash webhook grants access
        $notification = [
            'notification_type' => 'card-incoming',
            'operation_id' => 'op_ym_555',
            'amount' => '882.00',
            'withdraw_amount' => '900.00',
            'currency' => '643',
            'datetime' => '2026-12-15T12:00:00Z',
            'sender' => '',
            'codepro' => 'false',
            'unaccepted' => 'false',
            'label' => $order->reference,
        ];
        $notification['sha1_hash'] = sha1(implode('&', [
            $notification['notification_type'],
            $notification['operation_id'],
            $notification['amount'],
            $notification['currency'],
            $notification['datetime'],
            $notification['sender'],
            $notification['codepro'],
            $secret,
            $notification['label'],
        ]));
        $this->call(
            'POST',
            "/api/webhooks/yoomoney/{$projectId}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($notification),
        )->assertOk();

        $this->assertDatabaseHas('bot_yoomoney_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'gateway_payment' => 'op_ym_555']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 805, 'product_id' => 1, 'revoked' => 0]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 805, 'course_id' => 1]);
    }

    public function test_robokassa_kz_payment_system_wizard_multi_currency_checkout_and_webhook(): void
    {
        $password1 = 'mWEE8kjUMQSI6Ts9b92L';
        $password2 = 't1rjI0YUCGX01FA5eXaZ';

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_ends_with($url, '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['id' => 998, 'username' => 'rk_project_bot', 'is_bot' => true]]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        config(['bot.admin_id' => 1]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };

        // Seller creates project & connects bot
        $push($this->message(568, '/start', 1));
        $push($this->telegramCallback(568, 'set_language:ru', 2));
        $push($this->message(568, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(568, 'connect_project', 4));
        $push($this->message(568, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(568, "p{$projectId}|connect_bot", 6));
        $push($this->message(568, '998:rk_project_bot_secret', 7));

        // Payment services -> Robokassa KZ guide & entity verification (including webhook, bot_url & blockquote)
        $push($this->telegramCallback(568, "p{$projectId}|ps_cat:services", 10));
        $this->assertSame(["p{$projectId}|ps_create:stripe", "p{$projectId}|ps_create:wayforpay", "p{$projectId}|ps_create:paypal", "p{$projectId}|ps_create:freedompay_kz", "p{$projectId}|ps_create:freedompay_kg", "p{$projectId}|ps_create:freedompay_uz", "p{$projectId}|ps_create:yoomoney", "p{$projectId}|ps_create:robokassa_kz", "p{$projectId}|ps_add"], $callbacks($lastFor(568)));

        $push($this->telegramCallback(568, "p{$projectId}|ps_create:robokassa_kz", 11));
        $guide = $lastFor(568);
        $expectedWebhook = "https://bot.test/api/webhooks/robokassa_kz/{$projectId}";
        $expectedExample = "fitness24x7:{$password1}:{$password2}";
        $this->assertStringContainsString('🆕 Добавление платёжной системы: Robokassa KZ', $guide['text']);
        $this->assertStringContainsString($expectedWebhook, $guide['text']);
        $botUsername = (string) DB::table('bot_projects')->where('id', $projectId)->value('username');
        $this->assertNotSame('', $botUsername);
        $this->assertStringContainsString("https://t.me/{$botUsername}", $guide['text']);
        $this->assertStringContainsString($expectedExample, $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:services"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        $quotes = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'blockquote') {
                $quotes[] = $piece;
            }
        }
        $this->assertSame('https://robokassa.kz', $links['Robokassa KZ'] ?? null);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);
        $this->assertContains('Технические настройки', $bolds);
        $this->assertContains('Идентификатор магазина', $bolds);
        $this->assertContains('Алгоритм расчета хеша', $bolds);
        $this->assertContains('MD5', $bolds);
        $this->assertContains('Пароль #1', $bolds);
        $this->assertContains('Пароль #2', $bolds);
        $this->assertContains('Result Url', $bolds);
        $this->assertContains('POST', $bolds);
        $this->assertContains('Success Url', $bolds);
        $this->assertContains('Fail Url', $bolds);
        $this->assertContains($expectedExample, $quotes);

        // Reject invalid credentials, then accept Login:Pass1:Pass2 & auto-delete message
        $push($this->message(568, 'only:two', 12));
        $this->assertStringContainsString('Некорректный формат данных', $lastFor(568)['text']);
        $push($this->message(568, $expectedExample, 13));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 13);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'robokassa_kz')->first();
        $this->assertNotNull($ps);
        $this->assertStringNotContainsString($password1, (string) $ps->credentials);
        $this->assertStringNotContainsString($password2, (string) $ps->credentials);
        $this->assertSame('Robokassa KZ', $ps->title);
        $this->assertSame('KZT', $ps->default_currency);
        $this->assertSame(['KZT'], json_decode((string) $ps->currencies, true));
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'robokassa_kz', 'enabled' => 1]);

        $card = $lastFor(568);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('— 🇰🇿 KZT', $card['text']);

        // Create product + USD tariff (converted to KZT via stored FX rate)
        DB::table('bot_currency_rates')->upsert([
            ['code' => 'USD', 'rate_per_usd' => 1.0, 'updated_at' => time()],
            ['code' => 'KZT', 'rate_per_usd' => 500.0, 'updated_at' => time()],
        ], ['code'], ['rate_per_usd', 'updated_at']);

        DB::table('bot_courses')->insert([
            'store_id' => $projectId, 'id' => 1, 'title' => 'Stretch Course', 'description' => 'Desc', 'stars' => 0, 'days' => 30, 'published' => 1,
        ]);
        DB::table('bot_products')->insert([
            'store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_rk1', 'title' => 'Stretch Pack', 'published' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_product_resources')->insert([
            'store_id' => $projectId, 'product_id' => 1, 'course_id' => 1,
        ]);
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 1, 'product_id' => 1,
            'title' => 'Pro USD', 'currency' => 'USD', 'amount' => 1000, 'days' => 30, 'enabled' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_bot_settings')->insert([
            'store_id' => $projectId, 'name' => 'slot_disabled_order_email', 'value' => '1',
        ]);

        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $pushProject($this->message(806, '/start', 1));
        $pushProject($this->telegramCallback(806, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(806, 'tariff:1', 3));
        $this->assertContains("buy_robokassa_kz:1.{$ps->id}", $callbacks($lastFor(806)));

        $pushProject($this->telegramCallback(806, "buy_robokassa_kz:1.{$ps->id}", 4));
        $invoiceMsg = $lastFor(806);
        $this->assertStringContainsString('Оплата через Robokassa KZ', $invoiceMsg['text']);
        $payUrl = (string) ($invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? '');
        $this->assertStringStartsWith('https://auth.robokassa.kz/Merchant/Index.aspx?', $payUrl);
        $this->assertStringContainsString('MerchantLogin=fitness24x7', $payUrl);
        $this->assertStringContainsString('OutSum=5000.00', $payUrl);

        $order = DB::table('bot_robokassa_kz_orders')->where('store_id', $projectId)->where('user_id', 806)->first();
        $this->assertNotNull($order);
        $this->assertSame('pending', $order->state);

        // MD5 signed Result URL webhook returns OK{InvId} and grants access
        $callbackPayload = [
            'OutSum' => '5000.00',
            'InvId' => $order->gateway_id,
            'Shp_order' => $order->reference,
        ];
        $callbackPayload['SignatureValue'] = strtoupper(md5(implode(':', [
            $callbackPayload['OutSum'],
            $callbackPayload['InvId'],
            $password2,
            'Shp_order='.$callbackPayload['Shp_order'],
        ])));
        $webhookRes = $this->call(
            'POST',
            "/api/webhooks/robokassa_kz/{$projectId}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($callbackPayload),
        );
        $webhookRes->assertOk();
        $this->assertSame('OK'.$order->gateway_id, $webhookRes->getContent());
        $this->assertDatabaseHas('bot_robokassa_kz_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'gateway_payment' => $order->gateway_id]);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 806, 'product_id' => 1, 'revoked' => 0]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 806, 'course_id' => 1]);
    }

    public function test_coinpayments_payment_system_wizard_multi_currency_checkout_and_webhook(): void
    {
        $cpStatus = 'pending';
        $createdCurrencyId = '';
        $createdRef = '';
        $createdTotal = '';
        $createdWebhookUrl = '';
        $signedRequestSeen = false;

        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$cpStatus, &$createdCurrencyId, &$createdRef, &$createdTotal, &$createdWebhookUrl, &$signedRequestSeen) {
            $url = $request->url();
            if (str_ends_with($url, '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['id' => 999, 'username' => 'cp_project_bot', 'is_bot' => true]]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }
            if (str_starts_with($url, 'https://a-api.coinpayments.net/api/v1/currencies')) {
                return Http::response([
                    'items' => [
                        ['id' => '5057', 'symbol' => 'USD', 'type' => 'fiat', 'name' => 'United States Dollar', 'status' => 'active'],
                        ['id' => '4:0xdac17f', 'symbol' => 'USDT', 'type' => 'token', 'name' => 'Tether USD', 'status' => 'active'],
                    ],
                ]);
            }
            if ($url === 'https://a-api.coinpayments.net/api/v2/merchant/invoices') {
                $body = json_decode($request->body(), true);
                $createdCurrencyId = (string) ($body['currency'] ?? '');
                $createdRef = (string) ($body['invoiceId'] ?? '');
                $createdTotal = (string) ($body['amount']['total'] ?? '');
                $createdWebhookUrl = (string) ($body['webhooks'][0]['notificationsUrl'] ?? '');
                $signedRequestSeen = $request->hasHeader('X-CoinPayments-Client')
                    && $request->hasHeader('X-CoinPayments-Timestamp')
                    && $request->hasHeader('X-CoinPayments-Signature');
                $invId = $cpStatus === 'timedOut' ? 'CP-INV-901' : 'CP-INV-900';

                return Http::response([
                    'invoices' => [[
                        'id' => $invId,
                        'checkoutLink' => "https://checkout.coinpayments.net/invoice/{$invId}",
                    ]],
                ]);
            }
            if ($url === 'https://a-api.coinpayments.net/api/v2/merchant/invoices/CP-INV-900') {
                return Http::response([
                    'id' => 'CP-INV-900',
                    'invoiceId' => $createdRef,
                    'status' => $cpStatus,
                    'currency' => ['id' => '5057', 'symbol' => 'USD'],
                    'amount' => ['total' => $createdTotal],
                ]);
            }
            if ($url === 'https://a-api.coinpayments.net/api/v2/merchant/invoices/CP-INV-901') {
                return Http::response([
                    'id' => 'CP-INV-901',
                    'invoiceId' => $createdRef,
                    'status' => 'timedOut',
                    'currency' => ['id' => '5057', 'symbol' => 'USD'],
                    'amount' => ['total' => $createdTotal],
                ]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        config(['bot.admin_id' => 1]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };

        // Seller creates project & connects bot
        $push($this->message(569, '/start', 1));
        $push($this->telegramCallback(569, 'set_language:ru', 2));
        $push($this->message(569, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(569, 'connect_project', 4));
        $push($this->message(569, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(569, "p{$projectId}|connect_bot", 6));
        $push($this->message(569, '999:cp_project_bot_secret', 7));

        // Crypto services menu shows CryptoBot + CoinPayments -> open CoinPayments guide
        $push($this->telegramCallback(569, "p{$projectId}|ps_cat:crypto", 10));
        $catMenu = $lastFor(569);
        $this->assertSame(["p{$projectId}|ps_create:crypto", "p{$projectId}|ps_create:coinpayments", "p{$projectId}|ps_add"], $callbacks($catMenu));

        $push($this->telegramCallback(569, "p{$projectId}|ps_create:coinpayments", 11));
        $guide = $lastFor(569);
        $expectedExample = '4f8b9d2e-1234-5678-9abc-def012345678:Xk8qV2mL9pT4rZ7wYc3NfH6sJb1Dg5Ua';
        $this->assertStringContainsString('🆕 Добавление платёжной системы: CoinPayments', $guide['text']);
        $this->assertStringContainsString('2. Пройдите верификацию KYC. Без неё нельзя принимать реальные криптовалюты.', $guide['text']);
        $this->assertStringContainsString('8. Отправьте в данный чат скопированные параметры через двоеточие', $guide['text']);
        $this->assertStringContainsString($expectedExample, $guide['text']);
        $this->assertSame(["p{$projectId}|ps_cat:crypto"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $links = [];
        $bolds = [];
        $quotes = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            } elseif ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'blockquote') {
                $quotes[] = $piece;
            }
        }
        $this->assertSame('https://www.coinpayments.net', $links['CoinPayments'] ?? null);
        $this->assertSame('https://dash.coinpayments.net', $links['верификацию KYC'] ?? null);
        $this->assertSame('https://dash.coinpayments.net', $links['Integrations'] ?? null);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);
        $this->assertContains('Add Integration', $bolds);
        $this->assertContains('API Integrations', $bolds);
        $this->assertContains('Name', $bolds);
        $this->assertContains('Store URL', $bolds);
        $this->assertContains('Client ID', $bolds);
        $this->assertContains('Client Secret', $bolds);
        $this->assertContains($expectedExample, $quotes);

        // Reject invalid input, then save valid Client ID:Secret and delete credential message
        $push($this->message(569, 'short:bad', 12));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 12);
        $this->assertStringContainsString('Некорректный формат данных', $lastFor(569)['text']);

        $push($this->message(569, $expectedExample, 13));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && ($r->data()['message_id'] ?? null) === 13);

        $ps = DB::table('bot_payment_systems')->where('store_id', $projectId)->where('provider', 'coinpayments')->first();
        $this->assertNotNull($ps);
        $this->assertSame('CoinPayments', $ps->title);
        $this->assertSame('USD', $ps->default_currency);
        $this->assertSame(['USD'], json_decode((string) $ps->currencies, true));
        $this->assertStringNotContainsString('4f8b9d2e-1234-5678-9abc-def012345678', (string) $ps->credentials);
        $this->assertDatabaseHas('bot_external_providers', ['store_id' => $projectId, 'provider' => 'coinpayments', 'enabled' => 1]);

        $expectedWebhook = "https://bot.test/api/webhooks/coinpayments/{$projectId}";
        $card = $lastFor(569);
        $this->assertStringContainsString("— Вебхук: {$expectedWebhook}", $card['text']);
        $this->assertStringContainsString('— 🇺🇸 USD', $card['text']);

        // Rotate keys
        $push($this->telegramCallback(569, "p{$projectId}|ps_keys:{$ps->id}", 14));
        $editGuide = $lastFor(569);
        $this->assertStringContainsString('🔑 Обновление ключей: CoinPayments', $editGuide['text']);
        $rotatedClient = '1a2b3c4d-5678-90ab-cdef-1234567890ab';
        $rotatedSecret = 'RotatedSecretKey9876543210';
        $push($this->message(569, "{$rotatedClient}:{$rotatedSecret}", 15));

        // Create product + EUR tariff (converted to USD via FX rate)
        DB::table('bot_currency_rates')->upsert([
            ['code' => 'USD', 'rate_per_usd' => 1.0, 'updated_at' => time()],
            ['code' => 'EUR', 'rate_per_usd' => 0.92, 'updated_at' => time()],
        ], ['code'], ['rate_per_usd', 'updated_at']);

        DB::table('bot_courses')->insert([
            'store_id' => $projectId, 'id' => 1, 'title' => 'Crypto Academy', 'description' => 'Desc', 'stars' => 0, 'days' => 30, 'published' => 1,
        ]);
        DB::table('bot_products')->insert([
            'store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_cp1', 'title' => 'Crypto Pack', 'published' => 1, 'created_at' => time(),
        ]);
        DB::table('bot_product_resources')->insert([
            'store_id' => $projectId, 'product_id' => 1, 'course_id' => 1,
        ]);
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 1, 'product_id' => 1,
            'title' => 'Pro EUR', 'currency' => 'EUR', 'amount' => 9200, 'days' => 30, 'enabled' => 1, 'created_at' => time(),
        ]);

        // Buyer checks out via CoinPayments in project bot
        DB::table('bot_bot_settings')->insert([
            'store_id' => $projectId, 'name' => 'slot_disabled_order_email', 'value' => '1',
        ]);
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $pushProject($this->message(807, '/start', 1));
        $pushProject($this->telegramCallback(807, 'set_language:ru', 2));
        $pushProject($this->telegramCallback(807, 'tariff:1', 3));
        $this->assertContains("buy_coinpayments:1.{$ps->id}", $callbacks($lastFor(807)));

        $pushProject($this->telegramCallback(807, "buy_coinpayments:1.{$ps->id}", 4));
        $invoiceMsg = $lastFor(807);
        $this->assertTrue($signedRequestSeen);
        $this->assertSame('5057', $createdCurrencyId);
        $this->assertSame('100.00', $createdTotal);
        $this->assertSame($expectedWebhook, $createdWebhookUrl);
        $this->assertStringContainsString('Оплата через CoinPayments', $invoiceMsg['text']);
        $this->assertSame('https://checkout.coinpayments.net/invoice/CP-INV-900', $invoiceMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);

        $order = DB::table('bot_coinpayments_orders')->where('store_id', $projectId)->where('user_id', 807)->first();
        $this->assertNotNull($order);
        $this->assertSame('pending', $order->state);
        $this->assertSame('CP-INV-900', $order->gateway_id);
        $this->assertSame(["coinpayments_check:{$order->id}", 'tariff:1'], array_values(array_filter([
            $invoiceMsg['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? null,
            $invoiceMsg['reply_markup']['inline_keyboard'][2][0]['callback_data'] ?? null,
        ])));

        // Polling while still pending keeps state pending
        $pushProject($this->telegramCallback(807, "coinpayments_check:{$order->id}", 5));
        $this->assertDatabaseHas('bot_coinpayments_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'pending']);

        // Bad CoinPayments HMAC webhook signature fails with 403
        $webhookBody = json_encode(['type' => 'InvoiceCompleted', 'invoice' => ['id' => 'CP-INV-900']], JSON_THROW_ON_ERROR);
        $cpStatus = 'completed';
        $this->call('POST', "/api/webhooks/coinpayments/{$projectId}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_COINPAYMENTS_CLIENT' => $rotatedClient,
            'HTTP_X_COINPAYMENTS_TIMESTAMP' => '2026-12-17T10:00:00',
            'HTTP_X_COINPAYMENTS_SIGNATURE' => 'forged-signature',
        ], $webhookBody)->assertForbidden();
        $this->assertDatabaseHas('bot_coinpayments_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'pending']);

        // Valid signed webhook verifies invoice server-to-server, fulfills order & unlocks product
        $ts = gmdate('Y-m-d\TH:i:s');
        $sig = base64_encode(hash_hmac('sha256', "\xEF\xBB\xBFPOST{$expectedWebhook}{$rotatedClient}{$ts}{$webhookBody}", $rotatedSecret, true));
        $this->call('POST', "/api/webhooks/coinpayments/{$projectId}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_COINPAYMENTS_CLIENT' => $rotatedClient,
            'HTTP_X_COINPAYMENTS_TIMESTAMP' => $ts,
            'HTTP_X_COINPAYMENTS_SIGNATURE' => $sig,
        ], $webhookBody)->assertOk();

        $this->assertDatabaseHas('bot_coinpayments_orders', ['store_id' => $projectId, 'id' => $order->id, 'state' => 'paid', 'gateway_payment' => 'CP-INV-900']);
        $this->assertDatabaseHas('bot_product_subscriptions', ['store_id' => $projectId, 'user_id' => 807, 'product_id' => 1, 'revoked' => 0]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => $projectId, 'user_id' => 807, 'course_id' => 1]);

        // Timed-out invoice marks order as expired on check
        $cpStatus = 'timedOut';
        $pushProject($this->message(808, '/start', 10));
        $pushProject($this->telegramCallback(808, 'set_language:ru', 11));
        $pushProject($this->telegramCallback(808, "buy_coinpayments:1.{$ps->id}", 12));
        $order2 = DB::table('bot_coinpayments_orders')->where('store_id', $projectId)->where('user_id', 808)->first();
        $this->assertNotNull($order2);
        $pushProject($this->telegramCallback(808, "coinpayments_check:{$order2->id}", 13));
        $this->assertDatabaseHas('bot_coinpayments_orders', ['store_id' => $projectId, 'id' => $order2->id, 'state' => 'expired']);

        // Admin views tariff orders list & CoinPayments order card
        $push($this->telegramCallback(569, "p{$projectId}|tariff_orders:1.0", 20));
        $ordersList = $lastFor(569);
        $this->assertContains("p{$projectId}|coinpayments_order:{$order->id}", $callbacks($ordersList));
        $push($this->telegramCallback(569, "p{$projectId}|coinpayments_order:{$order->id}", 21));
        $this->assertStringContainsString('CoinPayments · 100 USD (92 EUR)', $lastFor(569)['text']);
    }

    public function test_product_group_and_channel_resources_attach_guide_get_id_icons_and_access(): void
    {
        $canRestrict = false;
        $mainPrefix = '/bot'.config('bot.bot_token').'/';
        Http::swap(new Factory());
        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$canRestrict, $mainPrefix) {
            $url = $request->url();
            $data = $request->data();
            $isProjectBot = str_contains($url, '/bot987:');
            $isMainBot = str_contains($url, $mainPrefix);
            if (str_ends_with($url, '/getMe')) {
                return Http::response([
                    'ok' => true,
                    'result' => $isProjectBot
                        ? ['id' => 987, 'username' => 'club_res_bot', 'is_bot' => true]
                        : ['id' => 1000, 'username' => 'jogos360bot', 'is_bot' => true],
                ]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }
            if ($isProjectBot && (str_ends_with($url, '/getChat') || str_ends_with($url, '/createChatInviteLink') || str_ends_with($url, '/approveChatJoinRequest') || str_ends_with($url, '/declineChatJoinRequest'))) {
                return Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: project bot must not manage communities'], 400);
            }
            if (str_ends_with($url, '/getChat')) {
                if ((int) ($data['chat_id'] ?? 0) === -100999888777) {
                    return Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401);
                }
                if ((int) ($data['chat_id'] ?? 0) === -100111222333) {
                    return Http::response(['ok' => true, 'result' => ['id' => -100111222333, 'type' => 'supergroup', 'title' => 'Чат поддержки']]);
                }
                if ((int) ($data['chat_id'] ?? 0) === -100444555666) {
                    return Http::response(['ok' => true, 'result' => ['id' => -100444555666, 'type' => 'channel', 'title' => 'Закрытый канал']]);
                }

                return Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400);
            }
            if (str_ends_with($url, '/getChatMember')) {
                $uid = (int) ($data['user_id'] ?? 0);
                if ($uid === 987) {
                    return Http::response(['ok' => true, 'result' => ['status' => 'left']]);
                }
                if ($uid === 777) {
                    return Http::response(['ok' => true, 'result' => ['status' => 'member']]);
                }
                if (in_array($uid, [575, 999], true)) {
                    return Http::response(['ok' => true, 'result' => ['status' => 'administrator']]);
                }

                return Http::response([
                    'ok' => true,
                    'result' => [
                        'status' => $isMainBot ? 'administrator' : 'left',
                        'can_invite_users' => true,
                        'can_restrict_members' => $canRestrict,
                    ],
                ]);
            }
            if (str_ends_with($url, '/createChatInviteLink')) {
                $chatId = (int) ($data['chat_id'] ?? 0);

                return Http::response([
                    'ok' => true,
                    'result' => ['invite_link' => 'https://t.me/+inv_'.abs($chatId)],
                ]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        config(['bot.admin_id' => 1]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };
        $labels = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    $out[] = $btn['text'];
                }
            }

            return $out;
        };

        // Seller creates project, connects bot, creates product and a regular resource
        $push($this->message(575, '/start', 1));
        $push($this->telegramCallback(575, 'set_language:ru', 2));
        $push($this->message(575, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(575, 'connect_project', 4));
        $push($this->message(575, 'Flex Power', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(575, "p{$projectId}|connect_bot", 6));
        $push($this->message(575, '987:club_res_bot_secret_12', 7));

        $push($this->telegramCallback(575, "p{$projectId}|new_product", 8));
        $push($this->message(575, 'Курс по растяжке', 9));

        $push($this->telegramCallback(575, "p{$projectId}|prod_res_new:1", 10));
        $push($this->message(575, 'Модуль 1', 11));
        $push($this->message(575, 'Вводный модуль', 12));

        // Product resources menu shows "➕ Добавить Группу/Канал" instead of "➕ Добавить Урок/Товар"
        $push($this->telegramCallback(575, "p{$projectId}|prod_resources:1.0", 13));
        $resMenu = $lastFor(575);
        $menuLabels = $labels($resMenu);
        $this->assertContains('📁 Модуль 1 (0)', $menuLabels);
        $this->assertContains('➕ Добавить Группу/Канал', $menuLabels);
        $this->assertNotContains('➕ Добавить Урок/Товар', $menuLabels);
        $this->assertContains("p{$projectId}|prod_res_community:1", $callbacks($resMenu));

        // Tapping "➕ Добавить Группу/Канал" prompts for custom resource title first, then renders @jogos360bot /get_id guide
        $push($this->telegramCallback(575, "p{$projectId}|prod_res_community:1", 14));
        $titlePrompt = $lastFor(575);
        $this->assertStringContainsString('🆕 Привязка ресурса', $titlePrompt['text']);
        $this->assertStringContainsString('Введите название ресурса (от 1 до 40 символов)', $titlePrompt['text']);
        $this->assertSame(["p{$projectId}|prod_resources:1.0"], $callbacks($titlePrompt));

        $push($this->message(575, str_repeat('А', 41), 908));
        $this->assertStringContainsString('до 40', $lastFor(575)['text']);

        $push($this->message(575, 'Чат учеников', 909));
        $guide = $lastFor(575);
        $this->assertStringContainsString('🆕 Привязка ресурса', $guide['text']);
        $this->assertStringContainsString('1. Добавить @jogos360bot в администраторы подключаемой группы или канала', $guide['text']);
        $this->assertStringNotContainsString('@club_res_bot', $guide['text']);
        $this->assertStringContainsString('2. Разместить в группе или канале сообщение с командой: /get_id', $guide['text']);
        $this->assertStringContainsString('3. Скопировать предоставленный идентификатор и отправить в данный чат.', $guide['text']);
        $this->assertSame(["p{$projectId}|prod_resources:1.0"], $callbacks($guide));

        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $bolds = [];
        $links = [];
        foreach ($guide['entities'] as $entity) {
            $piece = $entitySub($guide['text'], $entity);
            if ($entity['type'] === 'bold') {
                $bolds[] = $piece;
            } elseif ($entity['type'] === 'text_link') {
                $links[$piece] = $entity['url'];
            }
        }
        $this->assertContains('администраторы', $bolds);
        $this->assertContains('Добавление подписчиков', $bolds);
        $this->assertContains('Пригласительные ссылки', $bolds);
        $this->assertContains('Блокировка пользователей', $bolds);
        $this->assertSame('https://t.me/'.ltrim((string) config('bot.support'), '@'), $links['поддержку'] ?? null);

        // /get_id works ONLY via @jogos360bot, requires seller/admin + chat admin rights in groups, and supports channel_post
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $pushProject = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $beforeGroupGetId = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === -100111222333)->count();
        // Non-seller group admin (999) is ignored
        $push([
            'update_id' => 910,
            'message' => [
                'message_id' => 48,
                'from' => ['id' => 999],
                'chat' => ['id' => -100111222333, 'type' => 'supergroup', 'title' => 'Чат поддержки'],
                'text' => '/get_id',
                'date' => time(),
            ],
        ]);
        // Non-admin seller (777) is ignored
        DB::table('bot_platform_authors')->insert(['user_id' => 777, 'seen_at' => time()]);
        $push([
            'update_id' => 911,
            'message' => [
                'message_id' => 49,
                'from' => ['id' => 777],
                'chat' => ['id' => -100111222333, 'type' => 'supergroup', 'title' => 'Чат поддержки'],
                'text' => '/get_id',
                'date' => time(),
            ],
        ]);
        // Storefront project bot ignores /get_id
        $pushProject([
            'update_id' => 1,
            'message' => [
                'message_id' => 50,
                'from' => ['id' => 575],
                'chat' => ['id' => -100111222333, 'type' => 'supergroup', 'title' => 'Чат поддержки'],
                'text' => '/get_id',
                'date' => time(),
            ],
        ]);
        $this->assertSame($beforeGroupGetId, Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === -100111222333)->count());

        $push([
            'update_id' => 912,
            'message' => [
                'message_id' => 51,
                'from' => ['id' => 575],
                'chat' => ['id' => -100111222333, 'type' => 'supergroup', 'title' => 'Чат поддержки'],
                'text' => '/get_id',
                'date' => time(),
            ],
        ]);
        $groupIdMsg = $lastFor(-100111222333);
        $this->assertSame('-100111222333', $groupIdMsg['text']);
        $this->assertSame('code', $groupIdMsg['entities'][0]['type'] ?? null);
        $this->assertSame('-100111222333', $entitySub($groupIdMsg['text'], $groupIdMsg['entities'][0]));

        $push([
            'update_id' => 913,
            'channel_post' => [
                'message_id' => 52,
                'chat' => ['id' => -100444555666, 'type' => 'channel', 'title' => 'Закрытый канал'],
                'text' => '/get_id@jogos360bot',
                'date' => time(),
            ],
        ]);
        $channelIdMsg = $lastFor(-100444555666);
        $this->assertSame('-100444555666', $channelIdMsg['text']);
        $this->assertSame('code', $channelIdMsg['entities'][0]['type'] ?? null);

        // Reject malformed chat target, non-400/403 API errors, and missing @jogos360bot rights before accepting Group and Channel
        $push($this->message(575, 'not_a_chat_id', 15));
        $this->assertStringContainsString('Укажите числовой ID группы или канала', $lastFor(575)['text']);

        $push($this->message(575, '-100999888777', 914));
        $this->assertStringContainsString('Не удалось проверить группу или канал', $lastFor(575)['text']);

        $push($this->message(575, '-100000000000', 915));
        $this->assertStringContainsString('Не удалось проверить группу или канал', $lastFor(575)['text']);

        $push($this->message(575, '-100111222333', 16));
        $this->assertStringContainsString('Добавьте @jogos360bot администратором', $lastFor(575)['text']);

        $canRestrict = true;
        $push($this->message(575, '-100111222333', 17));
        $groupCard = $lastFor(575);
        $this->assertStringContainsString('🗂 Проект:', $groupCard['text']);
        $this->assertStringContainsString('📁 Ресурс: Группа «Чат учеников»', $groupCard['text']);
        $this->assertStringContainsString('Информация:', $groupCard['text']);
        $this->assertMatchesRegularExpression('/— ID: cha_[A-Za-z0-9]{16}/', $groupCard['text']);
        $this->assertStringContainsString('— Telegram ID: -100111222333', $groupCard['text']);
        $this->assertStringContainsString('— Ссылка: https://t.me/', $groupCard['text']);
        $this->assertSame(['🔁 Проверить', '📝 Название', '⛔ Удалить', '← Назад'], $labels($groupCard));
        $this->assertNotContains('➕ Добавить Урок/Товар', $labels($groupCard));
        $groupEntityTypes = array_column($groupCard['entities'] ?? [], 'type');
        $this->assertContains('bold', $groupEntityTypes);
        $this->assertContains('italic', $groupEntityTypes);

        $groupCheckCb = array_merge(...$groupCard['reply_markup']['inline_keyboard'])[0]['callback_data'];
        $groupRenameCb = array_merge(...$groupCard['reply_markup']['inline_keyboard'])[1]['callback_data'];
        $push($this->telegramCallback(575, $groupCheckCb, 901));
        $groupAlert = Http::recorded(fn ($r) => str_ends_with($r->url(), '/answerCallbackQuery'))->last();
        $this->assertTrue((bool) ($groupAlert[0]['show_alert'] ?? false));
        $this->assertSame('Проверка прошла успешно, группа привязана к проекту.', $groupAlert[0]['text'] ?? null);

        // Rename attached Group resource and verify check_community preserves custom title
        $push($this->telegramCallback(575, $groupRenameCb, 920));
        $this->assertSame('Введите новое название ресурса (от 1 до 40 символов):', $lastFor(575)['text']);
        $push($this->message(575, 'Чат для учеников VIP', 921));
        $renamedGroupCard = $lastFor(575);
        $this->assertStringContainsString('📁 Ресурс: Группа «Чат для учеников VIP»', $renamedGroupCard['text']);
        $this->assertSame(['🔁 Проверить', '📝 Название', '⛔ Удалить', '← Назад'], $labels($renamedGroupCard));

        $push($this->telegramCallback(575, $groupCheckCb, 922));
        $groupCheckAlert2 = Http::recorded(fn ($r) => str_ends_with($r->url(), '/answerCallbackQuery'))->last();
        $this->assertSame('Проверка прошла успешно, группа привязана к проекту.', $groupCheckAlert2[0]['text'] ?? null);
        $this->assertDatabaseHas('bot_courses', ['store_id' => $projectId, 'chat_id' => -100111222333, 'title' => 'Чат для учеников VIP']);

        $canRestrict = false;
        $push($this->telegramCallback(575, $groupCheckCb, 902));
        $failAlert = Http::recorded(fn ($r) => str_ends_with($r->url(), '/answerCallbackQuery'))->last();
        $this->assertTrue((bool) ($failAlert[0]['show_alert'] ?? false));
        $this->assertStringContainsString('Добавьте @jogos360bot администратором', $failAlert[0]['text'] ?? '');
        $canRestrict = true;

        // Connect channel too (with custom resource title before chat ID)
        $push($this->telegramCallback(575, "p{$projectId}|prod_res_community:1", 18));
        $push($this->message(575, 'Закрытый VIP канал', 923));
        $push($this->message(575, '-100444555666', 19));
        $channelCard = $lastFor(575);
        $this->assertStringContainsString('🗂 Проект:', $channelCard['text']);
        $this->assertStringContainsString('📁 Ресурс: Канал «Закрытый VIP канал»', $channelCard['text']);
        $this->assertMatchesRegularExpression('/— ID: cha_[A-Za-z0-9]{16}/', $channelCard['text']);
        $this->assertStringContainsString('— Telegram ID: -100444555666', $channelCard['text']);
        $this->assertStringContainsString('— Ссылка: https://t.me/', $channelCard['text']);
        $this->assertSame(['🔁 Проверить', '📝 Название', '⛔ Удалить', '← Назад'], $labels($channelCard));

        $channelCheckCb = array_merge(...$channelCard['reply_markup']['inline_keyboard'])[0]['callback_data'];
        $push($this->telegramCallback(575, $channelCheckCb, 903));
        $channelAlert = Http::recorded(fn ($r) => str_ends_with($r->url(), '/answerCallbackQuery'))->last();
        $this->assertTrue((bool) ($channelAlert[0]['show_alert'] ?? false));
        $this->assertSame('Проверка прошла успешно, канал привязан к проекту.', $channelAlert[0]['text'] ?? null);

        // Product resources list shows 👥 for Group and 📢 for Channel WITHOUT (0) counter
        $push($this->telegramCallback(575, "p{$projectId}|prod_resources:1.0", 20));
        $resLabels = $labels($lastFor(575));
        $this->assertContains('📁 Модуль 1 (0)', $resLabels);
        $this->assertContains('👥 Чат для учеников VIP', $resLabels);
        $this->assertContains('📢 Закрытый VIP канал', $resLabels);
        $this->assertNotContains('👥 Чат для учеников VIP (0)', $resLabels);
        $this->assertNotContains('📢 Закрытый VIP канал (0)', $resLabels);

        // Configure free tariff so buyer can enroll -> tariff picker & buyer screen show 👥 / 📢 icons and invite URL
        $push($this->telegramCallback(575, "p{$projectId}|prod_tariff_new:1.0", 21));
        $push($this->telegramCallback(575, "p{$projectId}|prod_tariff_kind:1.0.regular", 22));
        $push($this->message(575, 'Бесплатный доступ', 23));
        $push($this->telegramCallback(575, "p{$projectId}|prod_tariff_cur:FREE", 24));
        $push($this->telegramCallback(575, "p{$projectId}|prod_tariff_days:0", 25));

        $push($this->telegramCallback(575, "p{$projectId}|tariff_res:1.0", 26));
        $tariffResLabels = $labels($lastFor(575));
        $this->assertContains('Модуль 1', $tariffResLabels);
        $this->assertContains('👥 Чат для учеников VIP', $tariffResLabels);
        $this->assertContains('📢 Закрытый VIP канал', $tariffResLabels);

        $push($this->telegramCallback(575, "p{$projectId}|prod_toggle:1", 27));
        DB::table('bot_bot_settings')->insert(['store_id' => $projectId, 'name' => 'slot_disabled_order_email', 'value' => '1']);

        $pushProject($this->message(820, '/start', 10));
        $pushProject($this->telegramCallback(820, 'set_language:ru', 11));
        $pushProject($this->telegramCallback(820, 'tariff:1', 12));
        $offerText = $lastFor(820)['text'];
        $this->assertStringContainsString('• 👥 Чат для учеников VIP', $offerText);
        $this->assertStringContainsString('• 📢 Закрытый VIP канал', $offerText);

        $pushProject($this->telegramCallback(820, 'buy_tariff:1', 13));
        $groupCourseId = (int) DB::table('bot_courses')->where('store_id', $projectId)->where('chat_id', -100111222333)->value('id');
        $this->assertDatabaseHas('bot_managed_access', ['store_id' => $projectId, 'user_id' => 820, 'chat_id' => -100111222333, 'course_id' => $groupCourseId]);

        $pushProject($this->telegramCallback(820, 'mine:0', 14));
        $mineMsg = $lastFor(820);
        $mineLabels = $labels($mineMsg);
        $this->assertContains('👥 Чат для учеников VIP', $mineLabels);
        $this->assertContains('📢 Закрытый VIP канал', $mineLabels);
        $this->assertStringContainsString("Доступные ресурсы:\n", $mineMsg['text']);
        $this->assertSame(1, substr_count($mineMsg['text'], '♾ Доступ открыт бессрочно'));

        $pushProject($this->telegramCallback(820, "course:{$groupCourseId}", 15));
        $buyerCommunityMsg = $lastFor(820);
        $this->assertSame('🚪 Присоединиться', $buyerCommunityMsg['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);
        $this->assertStringContainsString('присоединиться', $buyerCommunityMsg['text'] ?? '');
        $this->assertSame('https://t.me/+inv_100111222333', $buyerCommunityMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);

        // Paid buyer join request delivered to @jogos360bot is auto-approved across stores; non-buyer is declined
        $push([
            'update_id' => 916,
            'chat_join_request' => [
                'chat' => ['id' => -100111222333],
                'from' => ['id' => 820],
                'invite_link' => ['invite_link' => 'https://t.me/+inv_100111222333'],
            ],
        ]);
        Http::assertSent(fn ($r) => str_contains($r->url(), $mainPrefix) && str_ends_with($r->url(), '/approveChatJoinRequest') && ($r->data()['user_id'] ?? null) === 820);

        $push([
            'update_id' => 917,
            'chat_join_request' => [
                'chat' => ['id' => -100111222333],
                'from' => ['id' => 821],
                'invite_link' => ['invite_link' => 'https://t.me/+inv_100111222333'],
            ],
        ]);
        Http::assertSent(fn ($r) => str_contains($r->url(), $mainPrefix) && str_ends_with($r->url(), '/declineChatJoinRequest') && ($r->data()['user_id'] ?? null) === 821);

        // Deleting group resource cleans up bot_courses, bot_managed_access, and bot_managed_chats
        $push($this->telegramCallback(575, "p{$projectId}|del_course:{$groupCourseId}", 28));
        $this->assertStringContainsString('Удалить «Чат для учеников VIP» из ресурсов?', $lastFor(575)['text']);
        $push($this->telegramCallback(575, "p{$projectId}|del_course_yes:{$groupCourseId}", 29));
        $this->assertDatabaseMissing('bot_courses', ['store_id' => $projectId, 'id' => $groupCourseId]);
        $this->assertDatabaseMissing('bot_managed_chats', ['store_id' => $projectId, 'chat_id' => -100111222333]);
    }

    public function test_promo_codes_select_tariff_plans_without_course_id_and_scope_discounts(): void
    {
        Http::swap(new Factory());
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_ends_with($url, '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['id' => 610, 'username' => 'promo_tariffs_bot', 'is_bot' => true]]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $lastPhotoFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendPhoto') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $entitySub = static function (string $text, array $entity): string {
            $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');

            return mb_convert_encoding(substr($utf16, $entity['offset'] * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16BE');
        };
        $labels = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    $out[] = $btn['text'];
                }
            }

            return $out;
        };
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };

        // Seller creates project, USD manual payment system, two products, and three tariffs
        $push($this->message(595, '/start', 1));
        $push($this->telegramCallback(595, 'set_language:ru', 2));
        $push($this->message(595, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(595, 'connect_project', 4));
        $push($this->message(595, 'Promo School', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Promo School')->value('id');
        $push($this->telegramCallback(595, "p{$projectId}|connect_bot", 6));
        $push($this->message(595, '610:promo_tariffs_secret_9', 7));

        $push($this->telegramCallback(595, "p{$projectId}|ps_add", 8));
        $push($this->telegramCallback(595, "p{$projectId}|ps_create:manual", 9));
        $push($this->message(595, 'Card USD', 10));
        $push($this->message(595, 'Pay USD details', 11));
        $push($this->telegramCallback(595, "p{$projectId}|ps_cur_new:USD", 12));

        // Product 1 with Tariffs 1 ("Базовый" 10 USD) & 2 ("VIP" 20 USD)
        $push($this->telegramCallback(595, "p{$projectId}|new_product", 13));
        $push($this->message(595, 'Курс Альфа', 14));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_new:1.0", 15));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_kind:1.0.regular", 16));
        $push($this->message(595, 'Базовый', 17));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_cur:USD", 18));
        $push($this->message(595, '10', 19));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_days:30", 20));

        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_new:1.0", 21));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_kind:1.0.regular", 22));
        $push($this->message(595, 'VIP', 23));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_cur:USD", 24));
        $push($this->message(595, '20', 25));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_days:30", 26));
        $push($this->telegramCallback(595, "p{$projectId}|prod_toggle:1", 27));

        // Product 2 with Tariff 3 ("Мини" 15 USD)
        $push($this->telegramCallback(595, "p{$projectId}|new_product", 28));
        $push($this->message(595, 'Курс Бета', 29));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_new:2.0", 30));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_kind:2.0.regular", 31));
        $push($this->message(595, 'Мини', 32));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_cur:USD", 33));
        $push($this->message(595, '15', 34));
        $push($this->telegramCallback(595, "p{$projectId}|prod_tariff_days:30", 35));
        $push($this->telegramCallback(595, "p{$projectId}|prod_toggle:2", 36));

        $t1 = (int) DB::table('bot_tariffs')->where('store_id', $projectId)->where('title', 'Базовый')->value('id');
        $t2 = (int) DB::table('bot_tariffs')->where('store_id', $projectId)->where('title', 'VIP')->value('id');
        $t3 = (int) DB::table('bot_tariffs')->where('store_id', $projectId)->where('title', 'Мини')->value('id');

        // Promo section shows tariff checklist on step 3 without course ID input
        $push($this->telegramCallback(595, "p{$projectId}|cb_promo:0", 37));
        $this->assertStringContainsString('тарифные планы', $lastFor(595)['text']);

        $push($this->telegramCallback(595, "p{$projectId}|cb_promo_new", 38));
        $push($this->message(595, 'START50', 39));
        $push($this->message(595, '50', 40));
        $picker = $lastFor(595);
        $this->assertStringContainsString('Выберите тарифные планы', $picker['text']);
        $this->assertStringNotContainsString('ID курса', $picker['text']);
        $pickerLabels = $labels($picker);
        $this->assertContains('⬜ Курс Альфа · Базовый', $pickerLabels);
        $this->assertContains('⬜ Курс Альфа · VIP', $pickerLabels);
        $this->assertContains('⬜ Курс Бета · Мини', $pickerLabels);
        $this->assertContains('🌐 На все тарифы', $pickerLabels);

        // Sending numeric ID by text does NOT advance past tariff picker; confirming empty selection asks to pick a tariff
        $push($this->message(595, '1', 41));
        $this->assertStringContainsString('Выберите тарифные планы кнопками ниже.', $lastFor(595)['text']);

        $push($this->telegramCallback(595, "p{$projectId}|cb_promo_target:done", 42));
        $this->assertStringContainsString('Выберите хотя бы один тарифный план', $lastFor(595)['text']);

        // Select ONLY Tariff 1 ("Базовый"), confirm, set unlimited uses & no expiry
        $push($this->telegramCallback(595, "p{$projectId}|cb_promo_target:t{$t1}.0", 43));
        $toggledPicker = $lastFor(595);
        $this->assertContains('✅ Курс Альфа · Базовый', $labels($toggledPicker));
        $this->assertContains('✅ Продолжить (1)', $labels($toggledPicker));

        $push($this->telegramCallback(595, "p{$projectId}|cb_promo_target:done", 44));
        $push($this->message(595, '0', 45));
        $push($this->message(595, '0', 46));
        $card = $lastFor(595);
        $this->assertStringContainsString('Область: Базовый', $card['text']);
        $this->assertContains('🗓 Тарифные планы', $labels($card));
        $this->assertContains("p{$projectId}|cb_promo_tariffs:1.0", $callbacks($card));
        $this->assertDatabaseHas('bot_promo_codes', ['store_id' => $projectId, 'id' => 1, 'code' => 'START50', 'course_id' => 0, 'product_id' => 0]);
        $this->assertDatabaseHas('bot_promo_tariffs', ['store_id' => $projectId, 'promo_id' => 1, 'tariff_id' => $t1]);
        $this->assertDatabaseMissing('bot_promo_tariffs', ['store_id' => $projectId, 'promo_id' => 1, 'tariff_id' => $t2]);

        // Buyer sees promo button on Product 1, NOT on Product 2; START50 discounts ONLY Tariff 1 (5 USD), NOT Tariff 2 (20 USD)
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $buyerBot($this->message(860, '/start', 1));
        $buyerBot($this->telegramCallback(860, 'set_language:ru', 2));
        $buyerBot($this->telegramCallback(860, 'product:1', 3));
        $this->assertContains('promo_prod:1', $callbacks($lastFor(860)));
        $buyerBot($this->telegramCallback(860, 'product:2', 4));
        $this->assertNotContains('promo_prod:2', $callbacks($lastFor(860)));

        $buyerBot($this->telegramCallback(860, 'promo_prod:1', 5));
        $buyerBot($this->message(860, 'START50', 6));
        $prodWithPromo = $lastFor(860);
        $this->assertSame(["tariff:{$t2}", "tariff:{$t1}.START50", 'promo_prod:1', 'catalog:0'], $callbacks($prodWithPromo));
        $promoButtonLabels = $labels($prodWithPromo);
        $this->assertSame('VIP · 30 дн. · 20 USD', $promoButtonLabels[0]);
        $this->assertSame("Базовый · 30 дн. · 5 USD (1\u{0336}0\u{0336} \u{0336}U\u{0336}S\u{0336}D\u{0336})", $promoButtonLabels[1]);
        $this->assertStringContainsString("Промокод START50 (-50%) применён для:\n- Базовый — 5 USD (10 USD)", $prodWithPromo['text']);
        $this->assertStringNotContainsString('- VIP', $prodWithPromo['text']);
        $offerStrike = array_values(array_filter(
            $prodWithPromo['entities'] ?? [],
            static fn (array $e): bool => ($e['type'] ?? '') === 'strikethrough',
        ));
        $this->assertCount(1, $offerStrike);
        $this->assertSame('10 USD', $entitySub($prodWithPromo['text'], $offerStrike[0]));

        // Eligible Tariff 1 shows discounted price with crossed-out old price inside tariff view
        $buyerBot($this->telegramCallback(860, "tariff:{$t1}.START50", 7));
        $tariffWithPromo = $lastFor(860);
        $this->assertStringContainsString('Стоимость — 5 USD (10 USD)', $tariffWithPromo['text']);
        $this->assertSame('bold', $tariffWithPromo['entities'][0]['type'] ?? null);
        $tariffStrike = array_values(array_filter(
            $tariffWithPromo['entities'] ?? [],
            static fn (array $e): bool => ($e['type'] ?? '') === 'strikethrough',
        ));
        $this->assertCount(1, $tariffStrike);
        $this->assertSame('10 USD', $entitySub($tariffWithPromo['text'], $tariffStrike[0]));

        // Replaying tariff:2.START50 does NOT apply discount to ineligible Tariff 2
        $buyerBot($this->telegramCallback(860, "tariff:{$t2}.START50", 8));
        $this->assertStringContainsString('20 USD', $lastFor(860)['text']);
        $this->assertStringNotContainsString('START50', $lastFor(860)['text']);

        // Web checkout validates START50 strictly per tariff_id
        $projectCheckout = new CheckoutService(StoreDatabase::store($projectId), ...BotConfig::checkout((string) $projectId, true));
        $projectCheckout->saveProvider('stripe', 'sk_live_fixture', 'whsec_fixture');
        $this->get("/api/bot/checkout?checkout=product&store={$projectId}&product=1&tariff={$t1}&promo=START50")
            ->assertOk()
            ->assertSee('5.00 USD')
            ->assertSee('START50');
        $this->get("/api/bot/checkout?checkout=product&store={$projectId}&product=1&tariff={$t2}&promo=START50")
            ->assertOk()
            ->assertSee('20.00 USD')
            ->assertSee('Промокод не подошёл');

        // Seller adds Tariff 2 via card's "🗓 Тарифные планы", then switches to "🌐 На все тарифы"
        $push($this->telegramCallback(595, "p{$projectId}|cb_promo_tariffs:1.0", 47));
        $push($this->telegramCallback(595, "p{$projectId}|cb_promo_tariff_toggle:1.{$t2}.0", 48));
        $this->assertDatabaseHas('bot_promo_tariffs', ['store_id' => $projectId, 'promo_id' => 1, 'tariff_id' => $t2]);
        $this->get("/api/bot/checkout?checkout=product&store={$projectId}&product=1&tariff={$t2}&promo=START50")
            ->assertOk()
            ->assertSee('10.00 USD')
            ->assertSee('START50');

        $push($this->telegramCallback(595, "p{$projectId}|cb_promo_tariffs_all:1", 49));
        $this->assertDatabaseMissing('bot_promo_tariffs', ['store_id' => $projectId, 'promo_id' => 1]);
        $push($this->telegramCallback(595, "p{$projectId}|cb_gift", 50));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/answerCallbackQuery')
            && ($request['callback_query_id'] ?? null) === 'query-50'
            && ($request['show_alert'] ?? false) === true
            && str_contains((string) ($request['text'] ?? ''), 'Подарить подписку'));
        $buyerBot($this->telegramCallback(860, 'product:2', 9));
        $this->assertContains('promo_prod:2', $callbacks($lastFor(860)));

        // Cover-photo product offer lists all discounted tariffs and propagates strikethrough caption_entities
        DB::table('bot_products')->where('store_id', $projectId)->where('id', 1)->update([
            'media_kind' => 'photo',
            'file_id' => 'AgAC_cover_promo',
        ]);
        $buyerBot($this->telegramCallback(860, 'product:1', 10));
        $buyerBot($this->telegramCallback(860, 'promo_prod:1', 11));
        $buyerBot($this->message(860, 'START50', 12));
        $photoWithPromo = $lastPhotoFor(860);
        $photoButtonLabels = $labels($photoWithPromo);
        $this->assertSame("VIP · 30 дн. · 10 USD (2\u{0336}0\u{0336} \u{0336}U\u{0336}S\u{0336}D\u{0336})", $photoButtonLabels[0]);
        $this->assertSame("Базовый · 30 дн. · 5 USD (1\u{0336}0\u{0336} \u{0336}U\u{0336}S\u{0336}D\u{0336})", $photoButtonLabels[1]);
        $this->assertStringContainsString(
            "Промокод START50 (-50%) применён для:\n- VIP — 10 USD (20 USD)\n- Базовый — 5 USD (10 USD)",
            $photoWithPromo['caption'],
        );
        $captionStrikes = array_values(array_filter(
            $photoWithPromo['caption_entities'] ?? [],
            static fn (array $e): bool => ($e['type'] ?? '') === 'strikethrough',
        ));
        $this->assertCount(2, $captionStrikes);
        $this->assertSame('20 USD', $entitySub($photoWithPromo['caption'], $captionStrikes[0]));
        $this->assertSame('10 USD', $entitySub($photoWithPromo['caption'], $captionStrikes[1]));
    }

    public function test_mandatory_subscription_supports_resource_picker_and_community_bot_guide(): void
    {
        $buyerSubscribed = false;
        $mainPrefix = '/bot'.config('bot.bot_token').'/';
        Http::swap(new Factory());
        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$buyerSubscribed, $mainPrefix) {
            $url = $request->url();
            $data = $request->data();
            $isProjectBot = str_contains($url, '/bot988:');
            $isMainBot = str_contains($url, $mainPrefix);
            if (str_ends_with($url, '/getMe')) {
                return Http::response([
                    'ok' => true,
                    'result' => $isProjectBot
                        ? ['id' => 988, 'username' => 'sub_proj_bot', 'is_bot' => true]
                        : ['id' => 1000, 'username' => 'jogos360bot', 'is_bot' => true],
                ]);
            }
            if (str_ends_with($url, '/getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']]);
            }
            if ($isProjectBot && (str_ends_with($url, '/getChat') || str_ends_with($url, '/getChatMember') || str_ends_with($url, '/createChatInviteLink'))) {
                return Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot is not a member of the chat'], 403);
            }
            if (str_ends_with($url, '/getChat')) {
                return match ((int) ($data['chat_id'] ?? 0)) {
                    -100111222333 => Http::response(['ok' => true, 'result' => ['id' => -100111222333, 'type' => 'supergroup', 'title' => 'Чат клуба']]),
                    -100444555666 => Http::response(['ok' => true, 'result' => ['id' => -100444555666, 'type' => 'channel', 'title' => 'Закрытый канал']]),
                    default => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400),
                };
            }
            if (str_ends_with($url, '/getChatMember')) {
                $uid = (int) ($data['user_id'] ?? 0);
                if ($isMainBot && $uid === 1000) {
                    return Http::response([
                        'ok' => true,
                        'result' => ['status' => 'administrator', 'can_invite_users' => true, 'can_restrict_members' => true],
                    ]);
                }
                if ($uid === 870) {
                    return Http::response(['ok' => true, 'result' => ['status' => $buyerSubscribed ? 'member' : 'left']]);
                }

                return Http::response(['ok' => true, 'result' => ['status' => 'left']]);
            }
            if (str_ends_with($url, '/createChatInviteLink')) {
                $chatId = (int) ($data['chat_id'] ?? 0);
                $prefix = ! empty($data['creates_join_request']) ? 'https://t.me/+req_' : 'https://t.me/+direct_';

                return Http::response(['ok' => true, 'result' => ['invite_link' => $prefix.abs($chatId)]]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $callbacks = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $out[] = $btn['callback_data'];
                    }
                }
            }

            return $out;
        };
        $labels = static function (array $msg): array {
            $out = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    $out[] = $btn['text'];
                }
            }

            return $out;
        };

        // Seller creates project with bot, product, and group/channel resources attached via @jogos360bot
        $push($this->message(596, '/start', 1));
        $push($this->telegramCallback(596, 'set_language:ru', 2));
        $push($this->message(596, '🗂️ Мои проекты', 3));
        $push($this->telegramCallback(596, 'connect_project', 4));
        $push($this->message(596, 'Sub Club', 5));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Sub Club')->value('id');
        $push($this->telegramCallback(596, "p{$projectId}|connect_bot", 6));
        $push($this->message(596, '988:sub_proj_bot_secret_12', 7));

        $push($this->telegramCallback(596, "p{$projectId}|new_product", 8));
        $push($this->message(596, 'Флагман', 9));
        $push($this->telegramCallback(596, "p{$projectId}|prod_res_community:1", 10));
        $push($this->message(596, 'Чат клуба', 11));
        $push($this->message(596, '-100111222333', 12));
        $push($this->telegramCallback(596, "p{$projectId}|prod_res_community:1", 13));
        $push($this->message(596, 'Канал клуба', 14));
        $push($this->message(596, '-100444555666', 15));
        $push($this->telegramCallback(596, "p{$projectId}|prod_toggle:1", 16));

        $groupCourseId = (int) DB::table('bot_courses')->where('store_id', $projectId)->where('chat_id', -100111222333)->value('id');
        $channelCourseId = (int) DB::table('bot_courses')->where('store_id', $projectId)->where('chat_id', -100444555666)->value('id');

        // Required subscription menu shows "📁 Выбрать из ресурсов"
        $push($this->telegramCallback(596, "p{$projectId}|cb_sub", 17));
        $subMenu = $lastFor(596);
        $this->assertContains('📁 Выбрать из ресурсов', $labels($subMenu));
        $this->assertContains("p{$projectId}|cb_sub_res:0", $callbacks($subMenu));

        // Resource picker lists attached group & channel, toggles via 1 click using direct (non-join-request) invite URL
        $push($this->telegramCallback(596, "p{$projectId}|cb_sub_res:0", 18));
        $picker = $lastFor(596);
        $this->assertStringContainsString('📁 Выбрать из ресурсов', $picker['text']);
        $this->assertContains('📢 Канал клуба', $labels($picker));
        $this->assertContains('👥 Чат клуба', $labels($picker));
        $this->assertContains("p{$projectId}|cb_sub_pick:{$channelCourseId}.0", $callbacks($picker));
        $this->assertContains("p{$projectId}|cb_sub_pick:{$groupCourseId}.0", $callbacks($picker));

        $push($this->telegramCallback(596, "p{$projectId}|cb_sub_pick:{$groupCourseId}.0", 19));
        $toggled = $lastFor(596);
        $this->assertContains('✅ 👥 Чат клуба', $labels($toggled));
        $this->assertDatabaseHas('bot_required_chats', [
            'store_id' => $projectId,
            'chat_id' => -100111222333,
            'title' => 'Чат клуба',
            'invite_url' => 'https://t.me/+direct_100111222333',
        ]);

        // Manual "➕ Добавить канал или группу" shows @jogos360bot + /get_id guide and adds channel by numeric ID alone
        $push($this->telegramCallback(596, "p{$projectId}|cb_sub_add", 20));
        $guide = $lastFor(596);
        $this->assertStringContainsString('@jogos360bot', $guide['text']);
        $this->assertStringContainsString('/get_id', $guide['text']);
        $this->assertSame('bold', $guide['entities'][0]['type'] ?? null);
        $this->assertSame('text_link', end($guide['entities'])['type'] ?? null);

        $push($this->message(596, '-100444555666', 21));
        $updatedMenu = $lastFor(596);
        $this->assertStringContainsString('Каналов/групп в списке: 2', $updatedMenu['text']);
        $this->assertDatabaseHas('bot_required_chats', [
            'store_id' => $projectId,
            'chat_id' => -100444555666,
            'title' => 'Закрытый канал',
            'invite_url' => 'https://t.me/+direct_100444555666',
        ]);

        $push($this->telegramCallback(596, "p{$projectId}|cb_sub_toggle:on", 22));

        // Buyer starting project bot gets checked via @jogos360bot even when project bot is not in those chats
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $buyerBot($this->message(870, '/start', 1));
        $buyerBot($this->telegramCallback(870, 'set_language:ru', 2));
        $gateMsg = $lastFor(870);
        $this->assertStringContainsString('подпишитесь на каналы', $gateMsg['text']);
        $this->assertSame('Закрытый канал', $gateMsg['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);
        $this->assertSame('https://t.me/+direct_100444555666', $gateMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);
        $this->assertSame('Чат клуба', $gateMsg['reply_markup']['inline_keyboard'][1][0]['text'] ?? null);
        $this->assertSame('https://t.me/+direct_100111222333', $gateMsg['reply_markup']['inline_keyboard'][1][0]['url'] ?? null);

        $buyerSubscribed = true;
        $buyerBot($this->telegramCallback(870, 'check_sub', 3));
        $unlockedMsg = $lastFor(870);
        $this->assertStringNotContainsString('подпишитесь на каналы', $unlockedMsg['text']);
        $this->assertStringContainsString('Флагман', $unlockedMsg['text']);
    }

    public function test_broadcast_by_tag_shows_active_project_tags_and_targets_tagged_subscribers(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 989, 'username' => 'tag_bc_bot', 'is_bot' => true]]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $buttonsMap = static function (array $msg): array {
            $map = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $map[$btn['text']] = $btn['callback_data'];
                    }
                }
            }

            return $map;
        };

        $push($this->message(597, '/start', 1));
        $push($this->telegramCallback(597, 'set_language:ru', 2));
        $push($this->telegramCallback(597, 'connect_project', 3));
        $push($this->message(597, 'Tag Broadcast Studio', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Tag Broadcast Studio')->value('id');
        $push($this->telegramCallback(597, "p{$projectId}|connect_bot", 5));
        $push($this->message(597, '989:tag_bc_bot_secret_token_12', 6));

        // Before any tags exist in the project, "По тегу" asks for text input
        $push($this->telegramCallback(597, "p{$projectId}|broadcast_scope:tag", 7));
        $this->assertSame('Введите тег получателей.', $lastFor(597)['text']);

        // Create subscribers (two started + unmuted 'vip', one muted 'vip', one unstarted 'vip', one started without tag),
        // an automation tag ('rule_only'), and a tariff visibility tag ('tariff_only')
        $now = time();
        DB::table('bot_subscribers')->insert([
            ['store_id' => $projectId, 'user_id' => 881, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 882, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 883, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 884, 'lang' => 'ru', 'started_at' => null],
            ['store_id' => $projectId, 'user_id' => 885, 'lang' => 'ru', 'started_at' => $now],
        ]);
        DB::table('bot_muted_users')->insert(['store_id' => $projectId, 'user_id' => 883]);
        DB::table('bot_subscriber_tags')->insert([
            ['store_id' => $projectId, 'user_id' => 881, 'tag' => 'vip'],
            ['store_id' => $projectId, 'user_id' => 882, 'tag' => 'vip'],
            ['store_id' => $projectId, 'user_id' => 883, 'tag' => 'vip'],
            ['store_id' => $projectId, 'user_id' => 884, 'tag' => 'vip'],
            ['store_id' => $projectId, 'user_id' => 883, 'tag' => 'muted_only'],
        ]);
        DB::table('bot_automation_rules')->insert([
            'store_id' => $projectId, 'id' => 1, 'event' => 'purchase', 'course_id' => 0, 'delay_minutes' => 0, 'kind' => 'tag', 'value' => 'rule_only', 'locale' => '*', 'enabled' => 1,
        ]);
        DB::table('bot_products')->insert([
            'store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_bc_tag_1', 'title' => 'Курс', 'description' => '', 'published' => 1, 'created_at' => $now,
        ]);
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 1, 'product_id' => 1, 'kind' => 'regular', 'title' => 'Закрытый', 'currency' => 'USD', 'amount' => 1000, 'days' => 30, 'visibility' => 'tag', 'visibility_tag' => 'tariff_only', 'created_at' => $now,
        ]);

        // Opening "По тегу" lists all active project tags with live recipient counts
        $push($this->telegramCallback(597, "p{$projectId}|broadcast_scope:tag", 8));
        $picker = $lastFor(597);
        $this->assertStringContainsString('Выберите тег из действующих тегов проекта', $picker['text']);
        $map = $buttonsMap($picker);
        $this->assertArrayHasKey('muted_only (0)', $map);
        $this->assertArrayHasKey('rule_only (0)', $map);
        $this->assertArrayHasKey('tariff_only (0)', $map);
        $this->assertArrayHasKey('vip (2)', $map);
        $this->assertSame("p{$projectId}|broadcast:0", $map['❌ Отмена'] ?? null);

        // Selecting "vip (2)" opens the Message vs Form choice step
        $push($this->telegramCallback(597, $map['vip (2)'], 9));
        $tagChoice = $lastFor(597);
        $this->assertStringContainsString('🏷 Тег: vip · получателей: 2', $tagChoice['text']);
        $this->assertSame("p{$projectId}|broadcast_form:text", $buttonsMap($tagChoice)['✉️ Сообщение'] ?? null);
        $this->assertSame("p{$projectId}|broadcast_form:list", $buttonsMap($tagChoice)['📋 Форма'] ?? null);

        // Clicking "📋 Форма" when no ready forms exist shows an alert and keeps choice step active
        $push($this->telegramCallback(597, "p{$projectId}|broadcast_form:list", 10));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/answerCallbackQuery')
            && ($r->data()['callback_query_id'] ?? null) === 'query-10'
            && ($r->data()['show_alert'] ?? false) === true
            && str_contains((string) ($r->data()['text'] ?? ''), 'активных форм'));

        $push($this->telegramCallback(597, "p{$projectId}|broadcast_form:text", 28));
        $this->assertStringContainsString('✉️ Настройка сообщения', $lastFor(597)['text']);
        $push($this->message(597, 'Спецпредложение для VIP!', 11));
        $preview = $lastFor(597);
        $this->assertStringContainsString('Получателей сейчас — 2.', $preview['text']);
        $nonce = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 597)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(597, "p{$projectId}|broadcast_send:{$nonce}", 12));

        $this->artisan('bot:tick')->assertSuccessful();
        $deliveredChats = Http::recorded(fn ($r) => str_contains($r->url(), '/bot989:') && str_ends_with($r->url(), '/sendMessage') && ($r->data()['text'] ?? '') === 'Спецпредложение для VIP!')
            ->map(fn ($pair) => $pair[0]->data()['chat_id'])
            ->values()
            ->all();
        sort($deliveredChats);
        $this->assertSame([881, 882], $deliveredChats);

        // Typing tag manually while on the picker screen still works too
        $push($this->telegramCallback(597, "p{$projectId}|broadcast_scope:tag", 13));
        $push($this->message(597, 'custom_tag', 14));
        $this->assertStringContainsString('🏷 Тег: custom_tag · получателей: 0', $lastFor(597)['text']);

        // Create enabled form (with questions), empty form, and disabled form — broadcast picker only lists ready forms
        $push($this->telegramCallback(597, "p{$projectId}|cb_form_new", 15));
        $push($this->message(597, 'Опрос VIP', 16));
        $readyFormId = (int) DB::table('bot_forms')->where('store_id', $projectId)->where('title', 'Опрос VIP')->value('id');
        $push($this->telegramCallback(597, "p{$projectId}|cb_form_q_choice:{$readyFormId}", 17));
        $push($this->message(597, 'Как курс?', 18));
        $push($this->message(597, "Супер\nХорошо", 19));

        DB::table('bot_forms')->insert([
            ['store_id' => $projectId, 'id' => 2, 'title' => 'Пустая форма', 'enabled' => 1, 'created_at' => $now],
            ['store_id' => $projectId, 'id' => 3, 'title' => 'Выключенная', 'enabled' => 0, 'created_at' => $now],
        ]);
        DB::table('bot_form_questions')->insert([
            'store_id' => $projectId, 'id' => 2, 'form_id' => 3, 'position' => 1, 'kind' => 'text', 'prompt' => 'Вопрос', 'options' => null,
        ]);

        // Broadcast form to 'vip' tag, switch to write message and back to form picker, confirm, and deliver via bot:tick
        $push($this->telegramCallback(597, "p{$projectId}|broadcast_scope:tag", 20));
        $vipPick = $buttonsMap($lastFor(597))['vip (2)'];
        $push($this->telegramCallback(597, $vipPick, 21));
        $push($this->telegramCallback(597, "p{$projectId}|broadcast_form:list", 22));
        $formPicker = $lastFor(597);
        $formPickerMap = $buttonsMap($formPicker);
        $this->assertArrayHasKey('📋 Опрос VIP (1)', $formPickerMap);
        $this->assertArrayNotHasKey('📋 Пустая форма (0)', $formPickerMap);
        $this->assertArrayNotHasKey('📋 Выключенная (1)', $formPickerMap);
        $this->assertSame("p{$projectId}|broadcast_form:text", $formPickerMap['✉️ Написать сообщение'] ?? null);

        $push($this->telegramCallback(597, "p{$projectId}|broadcast_form:text", 23));
        $this->assertStringContainsString('✉️ Настройка сообщения', $lastFor(597)['text']);

        $push($this->telegramCallback(597, "p{$projectId}|broadcast_form:choice", 29));
        $push($this->telegramCallback(597, "p{$projectId}|broadcast_form:list", 24));
        $push($this->telegramCallback(597, $formPickerMap['📋 Опрос VIP (1)'], 25));
        $formPreview = $lastFor(597);
        $this->assertStringContainsString("Получателей сейчас — 2.\n\n📋 Форма: Опрос VIP\nВопросов: 1", $formPreview['text']);
        $formNonce = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 597)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(597, "p{$projectId}|broadcast_send:{$formNonce}", 26));
        $this->assertDatabaseHas('bot_automation_rules', ['store_id' => $projectId, 'event' => 'broadcast', 'kind' => 'form', 'value' => (string) $readyFormId]);
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => $projectId, 'user_id' => 881, 'kind' => 'form', 'value' => (string) $readyFormId]);

        $push($this->telegramCallback(597, "p{$projectId}|broadcast:0", 27));
        $this->assertArrayHasKey('#3 · 📋 Опрос VIP', $buttonsMap($lastFor(597)));

        $this->artisan('bot:tick')->assertSuccessful();
        $deliveredFormChats = Http::recorded(fn ($r) => str_contains($r->url(), '/bot989:') && str_ends_with($r->url(), '/sendMessage') && str_contains((string) ($r->data()['text'] ?? ''), "Опрос VIP\n\nКак курс?"))
            ->map(fn ($pair) => $pair[0]->data()['chat_id'])
            ->values()
            ->all();
        sort($deliveredFormChats);
        $this->assertSame([881, 882], $deliveredFormChats);

        // Recipient 881 can immediately submit the broadcast form
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $this->postJson('/api/bot/telegram?project='.$project->route, $this->telegramCallback(881, 'form_ans:0', 1), [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $this->assertDatabaseHas('bot_form_submissions', ['store_id' => $projectId, 'form_id' => $readyFormId, 'user_id' => 881]);
    }

    public function test_forms_support_media_upload_preview_and_buyer_delivery(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.telegram.org/bot990:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 990, 'username' => 'form_media_bot', 'is_bot' => true]]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/bot123:example_key/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/form_cover.jpg', 'file_size' => 16],
            ]),
            'api.telegram.org/file/bot123:example_key/photos/form_cover.jpg' => Http::response('form-cover-bytes', 200),
            'api.telegram.org/bot990:*/sendPhoto' => Http::response([
                'ok' => true, 'result' => ['message_id' => 81, 'photo' => [['file_id' => 'project_form_photo_id']]],
            ]),
            'api.telegram.org/bot990:*/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/proj_form_cover.jpg', 'file_size' => 16],
            ]),
            'api.telegram.org/file/bot990:*/photos/proj_form_cover.jpg' => Http::response('proj-cover-bytes', 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $buttonsMap = static function (array $msg): array {
            $map = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $map[$btn['text']] = $btn['callback_data'];
                    }
                }
            }

            return $map;
        };

        $push($this->message(598, '/start', 1));
        $push($this->telegramCallback(598, 'set_language:ru', 2));
        $push($this->telegramCallback(598, 'connect_project', 3));
        $push($this->message(598, 'Forms Media Studio', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Forms Media Studio')->value('id');
        $push($this->telegramCallback(598, "p{$projectId}|connect_bot", 5));
        $push($this->message(598, '990:form_media_bot_secret_token', 6));

        $push($this->telegramCallback(598, "p{$projectId}|cb_forms:0", 20));
        $formsScreen = $lastFor(598);
        $this->assertStringContainsString('Формы нужны для сбора заявок, анкет, обратной связи и опросов', $formsScreen['text']);
        $this->assertStringContainsString('Как использовать:', $formsScreen['text']);

        $push($this->telegramCallback(598, "p{$projectId}|cb_form_new", 7));
        $push($this->message(598, 'Анкета медиа', 8));
        $formId = (int) DB::table('bot_forms')->where('store_id', $projectId)->where('title', 'Анкета медиа')->value('id');
        $card = $lastFor(598);
        $this->assertStringContainsString('Медиа: Нет', $card['text']);
        $this->assertStringContainsString('Как добавить вопросы:', $card['text']);
        $this->assertSame('📝 Вопрос со свободным ответом', $card['reply_markup']['inline_keyboard'][0][0]['text'] ?? null);
        $this->assertCount(1, $card['reply_markup']['inline_keyboard'][0] ?? []);
        $this->assertSame('📊 Вопрос с кнопками выбора', $card['reply_markup']['inline_keyboard'][1][0]['text'] ?? null);
        $this->assertCount(1, $card['reply_markup']['inline_keyboard'][1] ?? []);
        $cardBtns = $buttonsMap($card);
        $this->assertSame("p{$projectId}|cb_form_media:{$formId}", $cardBtns['💿 Добавить медиа'] ?? null);
        $this->assertSame("p{$projectId}|cb_form_preview:{$formId}", $cardBtns['🖥️ Предпросмотр'] ?? null);

        // Preview before adding questions shows header + empty notice + Back button
        $push($this->telegramCallback(598, "p{$projectId}|cb_form_preview:{$formId}", 9));
        $emptyPreview = $lastFor(598);
        $this->assertStringContainsString("Анкета медиа\n\nВопросы ещё не добавлены.", $emptyPreview['text']);
        $this->assertSame("p{$projectId}|cb_form_info:{$formId}", $buttonsMap($emptyPreview)['← Назад'] ?? null);

        // Add media prompt rejects plain text, accepts photo and transfers file_id to project bot
        $push($this->telegramCallback(598, "p{$projectId}|cb_form_media:{$formId}", 10));
        $this->assertStringContainsString('Отправьте фото, видео, анимацию, аудио или документ для формы.', $lastFor(598)['text']);
        $push($this->message(598, 'не медиа', 11));
        $this->assertStringContainsString('Отправьте фото, видео, анимацию, аудио или документ.', $lastFor(598)['text']);

        $push(['update_id' => 12, 'message' => [
            'message_id' => 12, 'chat' => ['id' => 598, 'type' => 'private'], 'date' => time(),
            'photo' => [['file_id' => 'ctrl_form_photo_id', 'width' => 800, 'height' => 600]],
        ]]);
        $this->assertDatabaseHas('bot_forms', [
            'store_id' => $projectId, 'id' => $formId, 'media_kind' => 'photo', 'file_id' => 'project_form_photo_id',
        ]);
        $updatedCard = $lastFor(598);
        $this->assertStringContainsString('Медиа: Фото', $updatedCard['text']);
        $this->assertSame("p{$projectId}|cb_form_del_media:{$formId}", $buttonsMap($updatedCard)['💿 Удалить медиа'] ?? null);

        // Add choice + text questions and verify preview renders transferred media with Q1 buttons
        $push($this->telegramCallback(598, "p{$projectId}|cb_form_q_choice:{$formId}", 13));
        $this->assertStringContainsString('📊 Вопрос с кнопками выбора (шаг 1 из 2)', $lastFor(598)['text']);
        $push($this->message(598, 'Любимый формат?', 14));
        $this->assertStringContainsString('📊 Варианты ответов для кнопок (шаг 2 из 2)', $lastFor(598)['text']);
        $push($this->message(598, "Видео\nТекст", 15));
        $push($this->telegramCallback(598, "p{$projectId}|cb_form_q_text:{$formId}", 16));
        $this->assertStringContainsString('📝 Вопрос со свободным ответом', $lastFor(598)['text']);
        $push($this->message(598, 'Ваш комментарий?', 17));

        $push($this->telegramCallback(598, "p{$projectId}|cb_form_preview:{$formId}", 18));
        Http::assertSent(function ($request) use ($projectId, $formId): bool {
            if (! str_ends_with($request->url(), '/bot'.config('bot.bot_token').'/sendPhoto')) {
                return false;
            }
            $body = $request->body();

            return str_contains($body, "Анкета медиа\n\nЛюбимый формат?")
                && str_contains($body, 'Видео')
                && str_contains($body, "p{$projectId}|cb_form_info:{$formId}");
        });

        // Buyer starting the form receives Q1 with photo, then Q2 as text without repeating media
        $project = DB::table('bot_projects')->where('id', $projectId)->first();
        $buyerBot = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();

        $buyerBot($this->message(890, "/start form_{$formId}", 1));
        $buyerBot($this->telegramCallback(890, 'set_language:ru', 2));
        $buyerQ1 = Http::recorded(fn ($r) => str_contains($r->url(), '/bot990:') && str_ends_with($r->url(), '/sendPhoto') && ($r->data()['chat_id'] ?? null) === 890)->last()[0]->data();
        $this->assertSame('project_form_photo_id', $buyerQ1['photo'] ?? null);
        $this->assertSame("Анкета медиа\n\nЛюбимый формат?", $buyerQ1['caption'] ?? null);
        $this->assertSame('form_ans:0', $buyerQ1['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);

        $buyerBot($this->telegramCallback(890, 'form_ans:0', 3));
        $buyerQ2 = $lastFor(890);
        $this->assertSame("Анкета медиа\n\nВаш комментарий?", $buyerQ2['text']);

        // Delete media resets form card back to "Медиа: нет"
        $push($this->telegramCallback(598, "p{$projectId}|cb_form_del_media:{$formId}", 19));
        $this->assertDatabaseHas('bot_forms', ['store_id' => $projectId, 'id' => $formId, 'media_kind' => null, 'file_id' => null]);
        $this->assertStringContainsString('Медиа: Нет', $lastFor(598)['text']);
    }

    public function test_managed_form_analytics_renders_quotes_and_exports_txt_for_100_responses(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();

        $push($this->message(598, '/start', 1));
        $push($this->telegramCallback(598, 'set_language:ru', 2));
        $push($this->telegramCallback(598, 'connect_project', 3));
        $push($this->message(598, 'Мой опрос', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Мой опрос')->value('id');
        $push($this->telegramCallback(598, "p{$projectId}|connect_bot", 21));
        $push($this->message(598, '991:forms_demo_secret_token', 22));

        $push($this->telegramCallback(598, "p{$projectId}|cb_form_new", 5));
        $push($this->message(598, 'Большая анкета 🚀', 6));
        $formId = (int) DB::table('bot_forms')->where('store_id', $projectId)->value('id');
        $push($this->telegramCallback(598, "p{$projectId}|cb_form_q_choice:{$formId}", 7));
        $push($this->message(598, 'Ваш тариф?', 8));
        $push($this->message(598, "Базовый\nПремиум", 9));
        $push($this->telegramCallback(598, "p{$projectId}|cb_form_q_text:{$formId}", 10));
        $push($this->message(598, 'Подробный комментарий', 11));

        $qIds = DB::table('bot_form_questions')
            ->where('store_id', $projectId)->where('form_id', $formId)->orderBy('position')->pluck('id')->all();

        $now = time();
        for ($i = 1; $i <= 100; $i++) {
            $uid = 5000 + $i;
            DB::table('bot_subscribers')->insert([
                'store_id' => $projectId,
                'user_id' => $uid,
                'lang' => 'ru',
                'username' => "user{$i}",
                'first_name' => "Клиент {$i}",
            ]);
            DB::table('bot_form_submissions')->insert([
                'store_id' => $projectId,
                'id' => $i,
                'form_id' => $formId,
                'user_id' => $uid,
                'answers' => json_encode([
                    ['question_id' => $qIds[0], 'prompt' => 'Ваш тариф?', 'answer' => $i % 2 === 0 ? 'Премиум' : 'Базовый'],
                    ['question_id' => $qIds[1], 'prompt' => 'Подробный комментарий', 'answer' => "Развёрнутый фидбек участника номер {$i} 🎯 с деталями"],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'submitted_at' => $now - (100 - $i) * 60,
            ]);
        }

        $push($this->telegramCallback(598, "p{$projectId}|cb_form_stats:{$formId}.0", 12));
        $page0 = $lastFor(598);
        $this->assertLessThanOrEqual(4096, strlen(mb_convert_encoding($page0['text'], 'UTF-16BE', 'UTF-8')) / 2);
        $this->assertStringContainsString('Всего прохождений: 100', $page0['text']);
        $this->assertStringContainsString('Базовый: 50 (50%)', $page0['text']);
        $this->assertStringContainsString('Премиум: 50 (50%)', $page0['text']);
        $this->assertStringContainsString('.txt', $page0['text']);
        $this->assertStringContainsString('#100 · ID 5100 · Клиент 100 (@user100)', $page0['text']);

        // Every quote entity strictly slices valid respondent Q&A content in UTF-16 coordinates
        $quotes = array_values(array_filter($page0['entities'] ?? [], static fn (array $e): bool => $e['type'] === 'blockquote'));
        $this->assertNotEmpty($quotes);
        $utf16 = mb_convert_encoding($page0['text'], 'UTF-16BE', 'UTF-8');
        $firstQuote = mb_convert_encoding(substr($utf16, $quotes[0]['offset'] * 2, $quotes[0]['length'] * 2), 'UTF-8', 'UTF-16BE');
        $this->assertStringContainsString('1. Ваш тариф?', $firstQuote);
        $this->assertStringContainsString('Развёрнутый фидбек участника номер 100 🎯 с деталями', $firstQuote);

        $flatCallbacks = array_map(
            static fn (array $btn): string => $btn['callback_data'],
            array_merge(...$page0['reply_markup']['inline_keyboard']),
        );
        $this->assertContains("p{$projectId}|cb_form_stats:{$formId}.1", $flatCallbacks);
        $this->assertContains("p{$projectId}|cb_form_export:{$formId}", $flatCallbacks);

        // Overflow auto-sends complete .txt report via controller bot containing all 100 answers
        $docs = Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot'.config('bot.bot_token').'/sendDocument') && $r->isMultipart());
        $this->assertCount(1, $docs);
        $docBody = $docs->first()[0]->body();
        $this->assertStringContainsString("form_{$formId}_responses.txt", $docBody);
        $this->assertStringContainsString('#100 · ID 5100 · Клиент 100 (@user100)', $docBody);
        $this->assertStringContainsString('#1 · ID 5001 · Клиент 1 (@user1)', $docBody);
        $this->assertStringContainsString('Развёрнутый фидбек участника номер 1 🎯 с деталями', $docBody);

        // Opening page 1 paginates cleanly without re-sending duplicate .txt file
        $push($this->telegramCallback(598, "p{$projectId}|cb_form_stats:{$formId}.1", 13));
        $page1 = $lastFor(598);
        $this->assertLessThanOrEqual(4096, strlen(mb_convert_encoding($page1['text'], 'UTF-16BE', 'UTF-8')) / 2);
        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendDocument')));

        // Manual export button triggers a fresh .txt download anytime
        $push($this->telegramCallback(598, "p{$projectId}|cb_form_export:{$formId}", 14));
        $this->assertCount(2, Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendDocument')));
    }

    public function test_broadcast_by_course_lists_available_courses_and_delivers_to_active_students(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $buttonsMap = static function (array $msg): array {
            $map = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $map[$btn['text']] = $btn['callback_data'];
                    }
                }
            }

            return $map;
        };

        $push($this->message(599, '/start', 1));
        $push($this->telegramCallback(599, 'set_language:ru', 2));
        $push($this->telegramCallback(599, 'connect_project', 3));
        $push($this->message(599, 'Course Broadcast Studio', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Course Broadcast Studio')->value('id');
        $push($this->telegramCallback(599, "p{$projectId}|connect_bot", 5));
        $push($this->message(599, '992:course_bc_bot_secret_token', 6));

        // Broadcast menu labels renamed "📦 Продукты" and adds "🗓 Тарифные планы"
        $push($this->telegramCallback(599, "p{$projectId}|broadcast:0", 20));
        $menuMap = $buttonsMap($lastFor(599));
        $this->assertSame("p{$projectId}|broadcast_scope:course", $menuMap['📦 Продукты'] ?? null);
        $this->assertSame("p{$projectId}|broadcast_scope:tariffs", $menuMap['🗓 Тарифные планы'] ?? null);

        // When no products or courses exist, show empty prompt with cancel button
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_scope:course", 7));
        $this->assertStringContainsString('Доступных продуктов пока нет', $lastFor(599)['text']);

        // Seed products (with resources + subscriptions) and standalone course, plus mixed student statuses
        $now = time();
        for ($i = 1; $i <= 8; $i++) {
            DB::table('bot_products')->insert([
                'store_id' => $projectId,
                'id' => $i,
                'public_id' => "prt_bc_course_{$i}",
                'title' => $i === 8 ? 'Йога интенсив' : "Архивный поток {$i}",
                'description' => '',
                'published' => 1,
                'created_at' => $now + $i,
            ]);
        }
        DB::table('bot_courses')->insert([
            ['store_id' => $projectId, 'id' => 1, 'product_id' => 8, 'title' => 'Модуль Йоги (внутри продукта)', 'description' => '', 'stars' => 0, 'days' => 30, 'published' => 0],
            ['store_id' => $projectId, 'id' => 2, 'product_id' => null, 'title' => 'Отдельный мини-курс', 'description' => '', 'stars' => 100, 'days' => 30, 'published' => 1],
        ]);
        DB::table('bot_product_resources')->insert(['store_id' => $projectId, 'product_id' => 8, 'course_id' => 1]);

        DB::table('bot_subscribers')->insert([
            ['store_id' => $projectId, 'user_id' => 901, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 902, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 903, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 904, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 905, 'lang' => 'ru', 'started_at' => $now],
        ]);
        DB::table('bot_muted_users')->insert(['store_id' => $projectId, 'user_id' => 903]);
        DB::table('bot_product_subscriptions')->insert([
            ['store_id' => $projectId, 'id' => 1, 'user_id' => 901, 'product_id' => 8, 'tariff_id' => null, 'source' => 'ext:1', 'started_at' => $now - 60, 'expires_at' => $now + 86400, 'revoked' => 0],
            ['store_id' => $projectId, 'id' => 2, 'user_id' => 903, 'product_id' => 8, 'tariff_id' => null, 'source' => 'ext:2', 'started_at' => $now - 60, 'expires_at' => null, 'revoked' => 0],
            ['store_id' => $projectId, 'id' => 3, 'user_id' => 904, 'product_id' => 8, 'tariff_id' => null, 'source' => 'ext:3', 'started_at' => $now - 7200, 'expires_at' => $now - 60, 'revoked' => 0],
        ]);
        DB::table('bot_enrollments')->insert([
            ['store_id' => $projectId, 'user_id' => 902, 'course_id' => 1, 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 901, 'course_id' => 1, 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 905, 'course_id' => 2, 'started_at' => $now],
        ]);
        DB::table('bot_access_grants')->insert([
            ['store_id' => $projectId, 'user_id' => 902, 'course_id' => 1, 'source' => 'ext:4', 'expires_at' => null],
            ['store_id' => $projectId, 'user_id' => 901, 'course_id' => 1, 'source' => 'ext:1', 'expires_at' => $now + 86400],
            ['store_id' => $projectId, 'user_id' => 905, 'course_id' => 2, 'source' => 'stars:1', 'expires_at' => null],
        ]);

        // Picker lists available products & paginates cleanly without showing internal resource rows
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_scope:course", 8));
        $pickerPage0 = $lastFor(599);
        $this->assertStringContainsString('Выберите продукт или курс ниже', $pickerPage0['text']);
        $map0 = $buttonsMap($pickerPage0);
        $this->assertSame("p{$projectId}|broadcast_course:p8", $map0['📦 Йога интенсив (2)'] ?? null);
        $this->assertArrayNotHasKey('🎓 Модуль Йоги (внутри продукта) (2)', $map0);
        $this->assertSame("p{$projectId}|broadcast_course:page_1", $map0['▶️'] ?? null);

        // Next page shows standalone course with live student count
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_course:page_1", 9));
        $map1 = $buttonsMap($lastFor(599));
        $this->assertSame("p{$projectId}|broadcast_course:c2", $map1['🎓 Отдельный мини-курс (1)'] ?? null);

        // Select "Йога интенсив" -> choose Message -> send message -> enqueue -> bot:tick delivers only to 901 and 902
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_course:p8", 10));
        $prompt = $lastFor(599);
        $this->assertStringContainsString('📦 Продукт: Йога интенсив · получателей: 2', $prompt['text']);
        $this->assertSame("p{$projectId}|broadcast_form:text", $buttonsMap($prompt)['✉️ Сообщение'] ?? null);
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_form:text", 21));
        $push($this->message(599, 'Напоминание для потока Йоги!', 11));
        $this->assertStringContainsString('Получателей сейчас — 2.', $lastFor(599)['text']);
        $nonce = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 599)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_send:{$nonce}", 12));

        $this->artisan('bot:tick')->assertSuccessful();
        $deliveredChats = Http::recorded(fn ($r) => str_contains($r->url(), '/bot992:') && str_ends_with($r->url(), '/sendMessage') && ($r->data()['text'] ?? '') === 'Напоминание для потока Йоги!')
            ->map(fn ($pair) => $pair[0]->data()['chat_id'])
            ->values()
            ->all();
        sort($deliveredChats);
        $this->assertSame([901, 902], $deliveredChats);

        // Selecting standalone course delivers strictly to standalone course student (905)
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_scope:course", 13));
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_course:c2", 14));
        $this->assertStringContainsString('📦 Продукт: Отдельный мини-курс · получателей: 1', $lastFor(599)['text']);
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_form:text", 22));
        $push($this->message(599, 'Новость мини-курса!', 15));
        $nonce2 = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 599)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(599, "p{$projectId}|broadcast_send:{$nonce2}", 16));

        $this->artisan('bot:tick')->assertSuccessful();
        $miniChats = Http::recorded(fn ($r) => str_contains($r->url(), '/bot992:') && str_ends_with($r->url(), '/sendMessage') && ($r->data()['text'] ?? '') === 'Новость мини-курса!')
            ->map(fn ($pair) => $pair[0]->data()['chat_id'])
            ->values()
            ->all();
        $this->assertSame([905], $miniChats);
    }

    public function test_broadcast_by_language_shows_only_active_user_languages_and_delivers(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $buttonsMap = static function (array $msg): array {
            $map = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $map[$btn['text']] = $btn['callback_data'];
                    }
                }
            }

            return $map;
        };

        $push($this->message(600, '/start', 1));
        $push($this->telegramCallback(600, 'set_language:ru', 2));
        $push($this->telegramCallback(600, 'connect_project', 3));
        $push($this->message(600, 'Lang Broadcast Studio', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Lang Broadcast Studio')->value('id');
        $push($this->telegramCallback(600, "p{$projectId}|connect_bot", 5));
        $push($this->message(600, '993:lang_bc_bot_secret_token', 6));

        // Before any subscribers exist, "По языку" falls back to manual code prompt
        $push($this->telegramCallback(600, "p{$projectId}|broadcast_scope:lang", 7));
        $this->assertStringContainsString('Введите код языка:', $lastFor(600)['text']);

        $now = time();
        DB::table('bot_subscribers')->insert([
            ['store_id' => $projectId, 'user_id' => 911, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 912, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 913, 'lang' => 'en', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 914, 'lang' => 'uk', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 915, 'lang' => 'es', 'started_at' => null],
        ]);
        DB::table('bot_muted_users')->insert(['store_id' => $projectId, 'user_id' => 914]);

        // Opening "По языку" shows buttons only for languages that actually have active unmuted subscribers
        $push($this->telegramCallback(600, "p{$projectId}|broadcast_scope:lang", 8));
        $picker = $lastFor(600);
        $this->assertStringContainsString('Выберите язык получателей ниже', $picker['text']);
        $map = $buttonsMap($picker);
        $this->assertSame("p{$projectId}|broadcast_lang:ru", $map['🇷🇺 Русский (2)'] ?? null);
        $this->assertSame("p{$projectId}|broadcast_lang:en", $map['🇬🇧 English (1)'] ?? null);
        $this->assertArrayNotHasKey('🇺🇦 Українська (1)', $map);
        $this->assertArrayNotHasKey('🇪🇸 Español (1)', $map);
        $this->assertCount(2, $picker['reply_markup']['inline_keyboard'][0] ?? []);

        // Selecting Russian opens Message vs Form choice with exact count -> select Message -> delivers via bot:tick strictly to 911 and 912
        $push($this->telegramCallback(600, "p{$projectId}|broadcast_lang:ru", 9));
        $this->assertStringContainsString('🌐 Язык: 🇷🇺 Русский · получателей: 2', $lastFor(600)['text']);
        $push($this->telegramCallback(600, "p{$projectId}|broadcast_form:text", 12));
        $push($this->message(600, 'Русскоязычный анонс!', 10));
        $nonce = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 600)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(600, "p{$projectId}|broadcast_send:{$nonce}", 11));

        $this->artisan('bot:tick')->assertSuccessful();
        $deliveredChats = Http::recorded(fn ($r) => str_contains($r->url(), '/bot993:') && str_ends_with($r->url(), '/sendMessage') && ($r->data()['text'] ?? '') === 'Русскоязычный анонс!')
            ->map(fn ($pair) => $pair[0]->data()['chat_id'])
            ->values()
            ->all();
        sort($deliveredChats);
        $this->assertSame([911, 912], $deliveredChats);
    }

    public function test_broadcast_by_tariff_plans_supports_multi_select_and_deduplicates_recipients(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $buttonsMap = static function (array $msg): array {
            $map = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $map[$btn['text']] = $btn['callback_data'];
                    }
                }
            }

            return $map;
        };

        $push($this->message(601, '/start', 1));
        $push($this->telegramCallback(601, 'set_language:ru', 2));
        $push($this->telegramCallback(601, 'connect_project', 3));
        $push($this->message(601, 'Tariffs Broadcast Studio', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Tariffs Broadcast Studio')->value('id');
        $push($this->telegramCallback(601, "p{$projectId}|connect_bot", 5));
        $push($this->message(601, '994:tariffs_bc_bot_secret_token', 6));

        // Empty state before tariffs exist
        $push($this->telegramCallback(601, "p{$projectId}|broadcast_scope:tariffs", 7));
        $this->assertStringContainsString('В проекте пока нет тарифных планов', $lastFor(601)['text']);

        // Seed 2 products and 9 tariff plans (> PAGE=8) to test multi-product labels, counts & cross-page multi-select
        $now = time();
        DB::table('bot_products')->insert([
            ['store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_tb_1', 'title' => 'Курс А', 'description' => '', 'published' => 1, 'created_at' => $now],
            ['store_id' => $projectId, 'id' => 2, 'public_id' => 'prt_tb_2', 'title' => 'Клуб Б', 'description' => '', 'published' => 1, 'created_at' => $now + 1],
        ]);
        for ($i = 1; $i <= 8; $i++) {
            DB::table('bot_tariffs')->insert([
                'store_id' => $projectId, 'id' => $i, 'product_id' => 1, 'kind' => 'regular',
                'title' => "Тариф {$i}", 'currency' => 'USD', 'amount' => 1000, 'days' => 30, 'sort_order' => $i, 'created_at' => $now,
            ]);
        }
        DB::table('bot_tariffs')->insert([
            'store_id' => $projectId, 'id' => 9, 'product_id' => 2, 'kind' => 'regular',
            'title' => 'VIP Месяц', 'currency' => 'USD', 'amount' => 2000, 'days' => 30, 'sort_order' => 1, 'created_at' => $now,
        ]);

        // Subscribers: u1 on t9, u2 on t8, u3 on both t9 and t8 (deduplicated!), u4 revoked on t9, u5 expired on t9, u6 muted on t9, u7 on t2
        DB::table('bot_subscribers')->insert([
            ['store_id' => $projectId, 'user_id' => 921, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 922, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 923, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 924, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 925, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 926, 'lang' => 'ru', 'started_at' => $now],
            ['store_id' => $projectId, 'user_id' => 927, 'lang' => 'ru', 'started_at' => $now],
        ]);
        DB::table('bot_muted_users')->insert(['store_id' => $projectId, 'user_id' => 926]);
        DB::table('bot_product_subscriptions')->insert([
            ['store_id' => $projectId, 'id' => 1, 'user_id' => 921, 'product_id' => 2, 'tariff_id' => 9, 'source' => 's:1', 'started_at' => $now - 60, 'expires_at' => null, 'revoked' => 0],
            ['store_id' => $projectId, 'id' => 2, 'user_id' => 922, 'product_id' => 1, 'tariff_id' => 8, 'source' => 's:2', 'started_at' => $now - 60, 'expires_at' => $now + 86400, 'revoked' => 0],
            ['store_id' => $projectId, 'id' => 3, 'user_id' => 923, 'product_id' => 2, 'tariff_id' => 9, 'source' => 's:3', 'started_at' => $now - 60, 'expires_at' => null, 'revoked' => 0],
            ['store_id' => $projectId, 'id' => 4, 'user_id' => 923, 'product_id' => 1, 'tariff_id' => 8, 'source' => 's:4', 'started_at' => $now - 60, 'expires_at' => null, 'revoked' => 0],
            ['store_id' => $projectId, 'id' => 5, 'user_id' => 924, 'product_id' => 2, 'tariff_id' => 9, 'source' => 's:5', 'started_at' => $now - 60, 'expires_at' => null, 'revoked' => 1],
            ['store_id' => $projectId, 'id' => 6, 'user_id' => 925, 'product_id' => 2, 'tariff_id' => 9, 'source' => 's:6', 'started_at' => $now - 7200, 'expires_at' => $now - 60, 'revoked' => 0],
            ['store_id' => $projectId, 'id' => 7, 'user_id' => 926, 'product_id' => 2, 'tariff_id' => 9, 'source' => 's:7', 'started_at' => $now - 60, 'expires_at' => null, 'revoked' => 0],
            ['store_id' => $projectId, 'id' => 8, 'user_id' => 927, 'product_id' => 1, 'tariff_id' => 2, 'source' => 's:8', 'started_at' => $now - 60, 'expires_at' => null, 'revoked' => 0],
        ]);

        // Open tariff picker (page 0): t9 shows count 2, no "Continue" yet
        $push($this->telegramCallback(601, "p{$projectId}|broadcast_scope:tariffs", 8));
        $page0Map = $buttonsMap($lastFor(601));
        $this->assertSame("p{$projectId}|broadcast_tariff:t9.0", $page0Map['⬜ Клуб Б · VIP Месяц (2)'] ?? null);
        $this->assertArrayNotHasKey('✅ Продолжить (0)', $page0Map);

        // Select t9 on page 0 -> flips to checked and shows "✅ Продолжить (1)"
        $push($this->telegramCallback(601, "p{$projectId}|broadcast_tariff:t9.0", 9));
        $afterPick1 = $buttonsMap($lastFor(601));
        $this->assertSame("p{$projectId}|broadcast_tariff:t9.0", $afterPick1['✅ Клуб Б · VIP Месяц (2)'] ?? null);
        $this->assertSame("p{$projectId}|broadcast_tariff:done", $afterPick1['✅ Продолжить (1)'] ?? null);

        // Paginate to page 1 and also select t8 -> keeps both selections ("✅ Продолжить (2)")
        $push($this->telegramCallback(601, "p{$projectId}|broadcast_tariff:p1", 10));
        $page1Map = $buttonsMap($lastFor(601));
        $this->assertSame("p{$projectId}|broadcast_tariff:t8.1", $page1Map['⬜ Курс А · Тариф 8 (2)'] ?? null);
        $push($this->telegramCallback(601, "p{$projectId}|broadcast_tariff:t8.1", 11));
        $afterPick2 = $buttonsMap($lastFor(601));
        $this->assertSame("p{$projectId}|broadcast_tariff:done", $afterPick2['✅ Продолжить (2)'] ?? null);

        // Confirm tariff selection -> shows combined deduplicated count (3) and delivers once per user via bot:tick
        $push($this->telegramCallback(601, "p{$projectId}|broadcast_tariff:done", 12));
        $textPrompt = $lastFor(601)['text'];
        $this->assertStringContainsString('Клуб Б · VIP Месяц', $textPrompt);
        $this->assertStringContainsString('Курс А · Тариф 8', $textPrompt);
        $this->assertStringContainsString('получателей: 3', $textPrompt);

        $push($this->telegramCallback(601, "p{$projectId}|broadcast_form:text", 15));
        $push($this->message(601, 'Спецпредложение для выбранных тарифов!', 13));
        $this->assertStringContainsString('Получателей сейчас — 3.', $lastFor(601)['text']);
        $nonce = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 601)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(601, "p{$projectId}|broadcast_send:{$nonce}", 14));

        $this->artisan('bot:tick')->assertSuccessful();
        $deliveredChats = Http::recorded(fn ($r) => str_contains($r->url(), '/bot994:') && str_ends_with($r->url(), '/sendMessage') && ($r->data()['text'] ?? '') === 'Спецпредложение для выбранных тарифов!')
            ->map(fn ($pair) => $pair[0]->data()['chat_id'])
            ->values()
            ->all();
        sort($deliveredChats);
        $this->assertSame([921, 922, 923], $deliveredChats);
    }

    public function test_broadcast_supports_media_upload_preview_and_personalized_delivery(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.telegram.org/bot995:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 995, 'username' => 'media_bc_bot', 'is_bot' => true]]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/bot123:example_key/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/ctrl_bc.jpg', 'file_size' => 16],
            ]),
            'api.telegram.org/file/bot123:example_key/photos/ctrl_bc.jpg' => Http::response('ctrl-bc-bytes', 200),
            'api.telegram.org/bot995:*/sendPhoto' => Http::response([
                'ok' => true, 'result' => ['message_id' => 91, 'photo' => [['file_id' => 'proj_bc_photo_id']]],
            ]),
            'api.telegram.org/bot995:*/sendDocument' => Http::response([
                'ok' => true, 'result' => ['message_id' => 92, 'document' => ['file_id' => 'proj_bc_doc_id']],
            ]),
            'api.telegram.org/bot995:*/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/proj_bc.jpg', 'file_size' => 16],
            ]),
            'api.telegram.org/file/bot995:*/photos/proj_bc.jpg' => Http::response('proj-bc-bytes', 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $buttonsMap = static function (array $msg): array {
            $map = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $map[$btn['text']] = $btn['callback_data'];
                    }
                }
            }

            return $map;
        };

        $push($this->message(602, '/start', 1));
        $push($this->telegramCallback(602, 'set_language:ru', 2));
        $push($this->telegramCallback(602, 'connect_project', 3));
        $push($this->message(602, 'Media Broadcast Studio', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Media Broadcast Studio')->value('id');
        $push($this->telegramCallback(602, "p{$projectId}|connect_bot", 5));
        $push($this->message(602, '995:media_bc_bot_secret_token', 6));

        DB::table('bot_subscribers')->insert([
            'store_id' => $projectId, 'user_id' => 931, 'lang' => 'ru', 'first_name' => 'Аня', 'username' => 'anya', 'started_at' => time(),
        ]);

        // 1) Attach media via "📎 Прикрепить медиа" -> send photo without caption -> add text -> preview -> send -> deliver via bot:tick
        $push($this->telegramCallback(602, "p{$projectId}|broadcast_scope:all", 7));
        $push($this->telegramCallback(602, "p{$projectId}|broadcast_form:text", 27));
        $prompt = $lastFor(602);
        $this->assertSame("p{$projectId}|broadcast_media:add", $buttonsMap($prompt)['📎 Прикрепить медиа'] ?? null);

        $push($this->telegramCallback(602, "p{$projectId}|broadcast_media:add", 8));
        $this->assertStringContainsString('Отправьте фото, видео, кружок, GIF', $lastFor(602)['text']);

        // Rejects plain text while waiting for media
        $push($this->message(602, 'обычный текст', 9));
        $this->assertStringContainsString('Отправьте фото, видео, анимацию, аудио или документ.', $lastFor(602)['text']);

        // Accepts photo without caption -> attaches and offers adding text or skipping
        $push(['update_id' => 10, 'message' => [
            'message_id' => 10, 'chat' => ['id' => 602, 'type' => 'private'], 'date' => time(),
            'photo' => [['file_id' => 'ctrl_bc_photo_id', 'width' => 800, 'height' => 600]],
        ]]);
        $attachedScreen = $lastFor(602);
        $this->assertStringContainsString('📎 Медиа: Фото', $attachedScreen['text']);
        $this->assertSame("p{$projectId}|broadcast_media:skip_text", $buttonsMap($attachedScreen)['➡️ Отправить без текста'] ?? null);

        $push($this->message(602, 'Привет, {first_name}!', 11));
        $confirm = $lastFor(602);
        $this->assertStringContainsString("Получателей сейчас — 1.\nМедиа: Фото\n\nПривет, {first_name}!", $confirm['text']);
        $this->assertArrayHasKey('📤 Запустить рассылку', $buttonsMap($confirm));
        $this->assertSame("p{$projectId}|broadcast_media:preview", $buttonsMap($confirm)['🖥️ Предпросмотр'] ?? null);

        $push($this->telegramCallback(602, "p{$projectId}|broadcast_media:preview", 12));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot'.config('bot.bot_token').'/sendPhoto')
            && str_contains($r->body(), 'Привет, {first_name}!'));

        $nonce = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 602)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(602, "p{$projectId}|broadcast_send:{$nonce}", 13));
        $this->assertDatabaseHas('bot_automation_rules', ['store_id' => $projectId, 'event' => 'broadcast', 'kind' => 'media']);

        $push($this->telegramCallback(602, "p{$projectId}|broadcast:0", 14));
        $this->assertArrayHasKey('#1 · 📎 Привет, {first_name}!', $buttonsMap($lastFor(602)));

        $this->artisan('bot:tick')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/bot995:')
            && str_ends_with($r->url(), '/sendPhoto')
            && ($r->data()['chat_id'] ?? null) === 931
            && ($r->data()['photo'] ?? null) === 'proj_bc_photo_id'
            && ($r->data()['caption'] ?? null) === 'Привет, Аня!');

        // 2) Directly sending document WITH caption on step 'text' jumps straight to confirm preview & delivers
        $push($this->telegramCallback(602, "p{$projectId}|broadcast_scope:all", 15));
        $push($this->telegramCallback(602, "p{$projectId}|broadcast_form:text", 28));
        $push(['update_id' => 16, 'message' => [
            'message_id' => 16, 'chat' => ['id' => 602, 'type' => 'private'], 'date' => time(),
            'document' => ['file_id' => 'ctrl_bc_doc_id', 'file_name' => 'guide.pdf'],
            'caption' => 'Лови PDF-гайд!',
        ]]);
        $docConfirm = $lastFor(602);
        $this->assertStringContainsString("Получателей сейчас — 1.\nМедиа: Документ\n\nЛови PDF-гайд!", $docConfirm['text']);
        $nonce2 = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 602)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(602, "p{$projectId}|broadcast_send:{$nonce2}", 17));

        $this->artisan('bot:tick')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/bot995:')
            && str_ends_with($r->url(), '/sendDocument')
            && ($r->data()['chat_id'] ?? null) === 931
            && ($r->data()['document'] ?? null) === 'proj_bc_doc_id'
            && ($r->data()['caption'] ?? null) === 'Лови PDF-гайд!');

        // 3) Attaching media after typing text ('add_from_confirm'), editing text on both media & text cards, and deleting media
        $push($this->telegramCallback(602, "p{$projectId}|broadcast_scope:all", 18));
        $push($this->telegramCallback(602, "p{$projectId}|broadcast_form:text", 29));
        $push($this->message(602, 'Только текст пока', 19));
        $textConfirm = $lastFor(602);
        $this->assertSame("p{$projectId}|broadcast_media:edit_text", $buttonsMap($textConfirm)['✏️ Изменить текст'] ?? null);

        $push($this->telegramCallback(602, "p{$projectId}|broadcast_media:edit_text", 20));
        $push($this->message(602, 'Исправленный текст', 21));
        $this->assertStringContainsString("Получателей сейчас — 1.\n\nИсправленный текст", $lastFor(602)['text']);

        $push($this->telegramCallback(602, "p{$projectId}|broadcast_media:add_from_confirm", 22));
        $push(['update_id' => 23, 'message' => [
            'message_id' => 23, 'chat' => ['id' => 602, 'type' => 'private'], 'date' => time(),
            'photo' => [['file_id' => 'ctrl_bc_photo_2', 'width' => 800, 'height' => 600]],
        ]]);
        $mediaConfirm = $lastFor(602);
        $this->assertStringContainsString("Получателей сейчас — 1.\nМедиа: Фото\n\nИсправленный текст", $mediaConfirm['text']);
        $this->assertSame("p{$projectId}|broadcast_media:edit_text", $buttonsMap($mediaConfirm)['✏️ Изменить текст'] ?? null);

        // Editing text on media confirm keeps attached photo intact
        $push($this->telegramCallback(602, "p{$projectId}|broadcast_media:edit_text", 24));
        $this->assertStringContainsString('📎 Медиа: Фото', $lastFor(602)['text']);
        $push($this->message(602, 'Новый текст к фото', 25));
        $this->assertStringContainsString("Получателей сейчас — 1.\nМедиа: Фото\n\nНовый текст к фото", $lastFor(602)['text']);

        $push($this->telegramCallback(602, "p{$projectId}|broadcast_media:del", 26));
        $this->assertStringContainsString("Получателей сейчас — 1.\n\nНовый текст к фото", $lastFor(602)['text']);
    }

    public function test_broadcast_supports_up_to_three_colored_url_buttons_on_text_and_media_posts(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.telegram.org/bot996:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 996, 'username' => 'btn_bc_bot', 'is_bot' => true]]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/bot123:example_key/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/btn_bc.jpg', 'file_size' => 16],
            ]),
            'api.telegram.org/file/bot123:example_key/photos/btn_bc.jpg' => Http::response('btn-bc-bytes', 200),
            'api.telegram.org/bot996:*/sendPhoto' => Http::response([
                'ok' => true, 'result' => ['message_id' => 93, 'photo' => [['file_id' => 'proj_btn_photo_id']]],
            ]),
            'api.telegram.org/bot996:*/getFile' => Http::response([
                'ok' => true, 'result' => ['file_path' => 'photos/proj_btn.jpg', 'file_size' => 16],
            ]),
            'api.telegram.org/file/bot996:*/photos/proj_btn.jpg' => Http::response('proj-btn-bytes', 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId): array => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $buttonsMap = static function (array $msg): array {
            $map = [];
            foreach (($msg['reply_markup']['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $btn) {
                    if (isset($btn['callback_data'])) {
                        $map[$btn['text']] = $btn['callback_data'];
                    }
                }
            }

            return $map;
        };

        $push($this->message(603, '/start', 1));
        $push($this->telegramCallback(603, 'set_language:ru', 2));
        $push($this->telegramCallback(603, 'connect_project', 3));
        $push($this->message(603, 'Buttons Broadcast Studio', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Buttons Broadcast Studio')->value('id');
        $push($this->telegramCallback(603, "p{$projectId}|connect_bot", 5));
        $push($this->message(603, '996:btn_bc_bot_secret_token', 6));

        DB::table('bot_subscribers')->insert([
            'store_id' => $projectId, 'user_id' => 941, 'lang' => 'ru', 'started_at' => time(),
        ]);

        // 1) Text broadcast + add 3 colored URL buttons -> limit alert -> delete/cycle -> preview -> queue -> deliver
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_scope:all", 7));
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_form:text", 40));
        $push($this->message(603, 'Старт нового потока!', 8));
        $this->assertSame("p{$projectId}|broadcast_btn:menu", $buttonsMap($lastFor(603))['🔗 Кнопки (0/3)'] ?? null);

        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:menu", 9));
        $this->assertStringContainsString('Кнопки ещё не добавлены.', $lastFor(603)['text']);

        // Add button 1 (blue/primary) with URL validation check
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:add", 10));
        $push($this->message(603, 'Купить курс', 11));
        $push($this->message(603, 'http://not-https.example', 12));
        $this->assertStringContainsString('https://', $lastFor(603)['text']);
        $push($this->message(603, 'https://example.com/buy', 13));

        $colorKeyboard = $lastFor(603)['reply_markup']['inline_keyboard'];
        $this->assertSame('primary', $colorKeyboard[0][0]['style'] ?? null);
        $this->assertSame('success', $colorKeyboard[0][1]['style'] ?? null);
        $this->assertSame('danger', $colorKeyboard[1][0]['style'] ?? null);
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:color_primary", 14));

        // Add button 2 (green/success) and button 3 (red/danger)
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:add", 15));
        $push($this->message(603, 'Отзывы', 16));
        $push($this->message(603, 'https://example.com/reviews', 17));
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:color_success", 18));

        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:add", 19));
        $push($this->message(603, 'Скидка', 20));
        $push($this->message(603, 'https://example.com/promo', 21));
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:color_danger", 22));

        $menu3 = $lastFor(603);
        $this->assertStringContainsString('🔗 Кнопки-ссылки (3/3)', $menu3['text']);
        $this->assertArrayNotHasKey('➕ Добавить кнопку', $buttonsMap($menu3));

        // Exceeding 3 buttons shows limit alert
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:add", 23));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/answerCallbackQuery')
            && ($r->data()['callback_query_id'] ?? null) === 'query-23'
            && str_contains((string) ($r->data()['text'] ?? ''), 'не более 3 кнопок'));

        // Cycle button #3 danger -> default, then back to confirm & preview
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:cycle_2", 24));
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:back", 25));
        $confirm = $lastFor(603);
        $this->assertSame("p{$projectId}|broadcast_btn:menu", $buttonsMap($confirm)['🔗 Кнопки (3/3)'] ?? null);
        $this->assertStringContainsString('1. 🔵 Купить курс → https://example.com/buy', $confirm['text']);
        $this->assertStringContainsString('2. 🟢 Отзывы → https://example.com/reviews', $confirm['text']);
        $this->assertStringContainsString('3. ⚪ Скидка → https://example.com/promo', $confirm['text']);

        $push($this->telegramCallback(603, "p{$projectId}|broadcast_media:preview", 26));
        $previewMsg = $lastFor(603);
        $this->assertSame('Старт нового потока!', $previewMsg['text']);
        $this->assertSame('https://example.com/buy', $previewMsg['reply_markup']['inline_keyboard'][0][0]['url'] ?? null);
        $this->assertSame('primary', $previewMsg['reply_markup']['inline_keyboard'][0][0]['style'] ?? null);

        $push($this->telegramCallback(603, "p{$projectId}|broadcast_media:back_confirm", 27));
        $nonce = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 603)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_send:{$nonce}", 28));
        $this->assertDatabaseHas('bot_automation_rules', ['store_id' => $projectId, 'event' => 'broadcast', 'kind' => 'post']);

        $this->artisan('bot:tick')->assertSuccessful();
        $deliveredText = Http::recorded(fn ($r) => str_contains($r->url(), '/bot996:') && str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === 941 && ($r->data()['text'] ?? '') === 'Старт нового потока!')->last()[0]->data();
        $this->assertSame([
            [['text' => 'Купить курс', 'url' => 'https://example.com/buy', 'style' => 'primary']],
            [['text' => 'Отзывы', 'url' => 'https://example.com/reviews', 'style' => 'success']],
            [['text' => 'Скидка', 'url' => 'https://example.com/promo']],
        ], $deliveredText['reply_markup']['inline_keyboard'] ?? null);

        // 2) Media post preserves colored buttons when editing text or attaching photo and delivers in sendPhoto
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_scope:all", 29));
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_form:text", 41));
        $push(['update_id' => 30, 'message' => [
            'message_id' => 30, 'chat' => ['id' => 603, 'type' => 'private'], 'date' => time(),
            'photo' => [['file_id' => 'ctrl_btn_photo_id', 'width' => 800, 'height' => 600]],
            'caption' => 'Первая подпись',
        ]]);
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:menu", 31));
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:add", 32));
        $push($this->message(603, 'Перейти на сайт', 33));
        $push($this->message(603, 'https://example.com/site', 34));
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:color_danger", 35));
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_btn:back", 36));
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_media:edit_text", 37));
        $push($this->message(603, 'Финальная подпись', 38));
        $this->assertSame("p{$projectId}|broadcast_btn:menu", $buttonsMap($lastFor(603))['🔗 Кнопки (1/3)'] ?? null);

        $nonce2 = json_decode((string) DB::table('bot_admin_sessions')->where('store_id', $projectId)->where('user_id', 603)->value('data'), true, flags: JSON_THROW_ON_ERROR)['nonce'];
        $push($this->telegramCallback(603, "p{$projectId}|broadcast_send:{$nonce2}", 39));
        $this->artisan('bot:tick')->assertSuccessful();
        $deliveredPhoto = Http::recorded(fn ($r) => str_contains($r->url(), '/bot996:') && str_ends_with($r->url(), '/sendPhoto') && ($r->data()['chat_id'] ?? null) === 941)->last()[0]->data();
        $this->assertSame('Финальная подпись', $deliveredPhoto['caption'] ?? null);
        $this->assertSame([
            [['text' => 'Перейти на сайт', 'url' => 'https://example.com/site', 'style' => 'danger']],
        ], $deliveredPhoto['reply_markup']['inline_keyboard'] ?? null);
    }

    public function test_project_statistics_dashboard_periods_custom_range_and_excel_export(): void
    {
        Http::swap(new Factory);
        Http::fake([
            'api.telegram.org/bot994:*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 994, 'username' => 'stats_demo_bot']]),
            'api.telegram.org/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();
        $buttonsMap = static function (array $msg): array {
            $map = [];
            foreach ($msg['reply_markup']['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $btn) {
                    $map[$btn['text']] = $btn['callback_data'] ?? ($btn['url'] ?? '');
                }
            }

            return $map;
        };

        $push($this->message(604, '/start', 1));
        $push($this->telegramCallback(604, 'set_language:ru', 2));
        $push($this->telegramCallback(604, 'connect_project', 3));
        $push($this->message(604, 'Flex Power', 4));
        $projectId = (int) DB::table('bot_projects')->where('name', 'Flex Power')->value('id');
        $push($this->telegramCallback(604, "p{$projectId}|connect_bot", 5));
        $push($this->message(604, '994:stats_demo_secret_token', 6));

        // 1) Main project cabinet includes Statistics button and opens empty stats on Month period
        $push($this->telegramCallback(604, "p{$projectId}|admin:0", 7));
        $cabinet = $lastFor(604);
        $this->assertSame("p{$projectId}|stats:month", $buttonsMap($cabinet)['📊 Статистика'] ?? null);

        $push($this->telegramCallback(604, "p{$projectId}|stats:month", 8));
        $emptyStats = $lastFor(604);
        $this->assertStringContainsString('📁 Проект: Flex Power', $emptyStats['text']);
        $this->assertStringContainsString('📊 Статистика', $emptyStats['text']);
        $this->assertStringContainsString('Период: Месяц', $emptyStats['text']);
        $this->assertStringContainsString("Аудитория:\n— Переходы в Telegram: 0\n— Нажатия /start: 0\n— Новые подписчики: 0", $emptyStats['text']);
        $this->assertStringContainsString("Возвраты:\nВ выбранный период возвратов не найдено.", $emptyStats['text']);
        $this->assertStringContainsString("Доход:\nВ выбранный период оплат не найдено.", $emptyStats['text']);
        $statsBtns = $buttonsMap($emptyStats);
        $this->assertSame("p{$projectId}|stats:day", $statsBtns['День'] ?? null);
        $this->assertSame("p{$projectId}|stats:week", $statsBtns['Неделя'] ?? null);
        $this->assertSame("p{$projectId}|stats:month", $statsBtns['Месяц'] ?? null);
        $this->assertSame("p{$projectId}|stats:quarter", $statsBtns['Квартал'] ?? null);
        $this->assertSame("p{$projectId}|stats:year", $statsBtns['Год'] ?? null);
        $this->assertSame("p{$projectId}|stats:all", $statsBtns['Все время'] ?? null);
        $this->assertSame("p{$projectId}|stats_custom", $statsBtns['Другой период'] ?? null);
        $this->assertSame("p{$projectId}|stats_export:month", $statsBtns['📄 Выгрузка в Excel'] ?? null);
        $this->assertSame("p{$projectId}|admin:0", $statsBtns['← Назад'] ?? null);
        $entityTypes = array_column($emptyStats['entities'] ?? [], 'type');
        $this->assertContains('bold', $entityTypes);
        $this->assertContains('italic', $entityTypes);

        // 2) Populate realistic historical + today transactions across Stars, Stripe, Web, Trial, Promo, Donations, Refund & Revoke
        $now = time();
        $oldTs = strtotime('-45 days', $now);
        $link = last(explode("\n", $emptyStats['text']));
        $this->assertStringStartsWith('https://bot.test/api/bot/checkout?checkout=telegram', $link);
        $this->head($link)->assertRedirect('https://t.me/stats_demo_bot');
        $this->get($link, ['User-Agent' => 'TelegramBot (like TwitterBot)'])->assertRedirect();
        $this->get($link, ['Purpose' => 'prefetch'])->assertRedirect();
        $this->get($link.'&start=invalid')->assertNotFound();
        $this->post($link)->assertStatus(405);
        $this->assertDatabaseCount('bot_telegram_events', 0);
        $this->get($link)->assertRedirect('https://t.me/stats_demo_bot');
        $this->assertDatabaseCount('bot_telegram_events', 1);

        $project = DB::table('bot_projects')->find($projectId);
        $sendBuyer = fn (array $update) => $this->postJson('/api/bot/telegram?project='.$project->route, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => $project->secret,
        ])->assertNoContent();
        $sendBuyer($this->message(705, '/start', 1));
        $sendBuyer($this->message(705, '/start', 1));
        $this->assertDatabaseHas('bot_telegram_events', ['store_id' => $projectId, 'user_id' => 705, 'event_type' => 'start']);
        $sendBuyer($this->message(705, '/start@stats_demo_bot utm_ad', 2));
        $this->assertDatabaseCount('bot_telegram_events', 3);
        DB::table('bot_telegram_events')->insert([
            ['store_id' => $projectId, 'id' => -1, 'event_type' => 'click', 'created_at' => $oldTs],
            ['store_id' => 0, 'id' => 1, 'event_type' => 'start', 'created_at' => $now],
        ]);
        DB::table('bot_products')->insert([
            'store_id' => $projectId, 'id' => 1, 'public_id' => 'prt_flex01', 'title' => 'Фитнес клуб', 'published' => 1, 'created_at' => $oldTs,
        ]);
        DB::table('bot_tariffs')->insert([
            ['store_id' => $projectId, 'id' => 1, 'product_id' => 1, 'kind' => 'regular', 'title' => 'Базовый', 'currency' => 'EUR', 'amount' => 1500, 'days' => 30, 'trial_days' => 0, 'trial_amount' => 0, 'enabled' => 1, 'created_at' => $oldTs],
            ['store_id' => $projectId, 'id' => 2, 'product_id' => 1, 'kind' => 'trial', 'title' => 'Тест-драйв', 'currency' => 'FREE', 'amount' => 0, 'days' => 30, 'trial_days' => 7, 'trial_amount' => 0, 'enabled' => 1, 'created_at' => $oldTs],
        ]);
        DB::table('bot_promo_codes')->insert([
            'store_id' => $projectId, 'id' => 1, 'code' => 'FLEX20', 'percent' => 20, 'course_id' => 0, 'product_id' => 1, 'max_uses' => 10, 'uses' => 1, 'enabled' => 1, 'created_at' => $oldTs,
        ]);
        DB::table('bot_subscribers')->insert([
            ['store_id' => $projectId, 'user_id' => 701, 'lang' => 'ru', 'started_at' => $oldTs],
            ['store_id' => $projectId, 'user_id' => 702, 'lang' => 'ru', 'started_at' => $now - 3600],
            ['store_id' => $projectId, 'user_id' => 703, 'lang' => 'ru', 'started_at' => $now - 1800],
            ['store_id' => $projectId, 'user_id' => 704, 'lang' => 'ru', 'started_at' => $now - 900],
        ]);
        // User 701: Repeat buyer (1 Stars payment 45d ago + 1 Stripe payment today with promo) + active subscription
        DB::table('bot_orders')->insert([
            'store_id' => $projectId, 'payload' => 'p_old_701', 'user_id' => 701, 'course_id' => 0, 'product_id' => 1, 'tariff_id' => 1,
            'stars' => 100, 'days' => 30, 'issued_at' => $oldTs,
        ]);
        DB::table('bot_payments')->insert([
            'store_id' => $projectId, 'id' => 1, 'payload' => 'p_old_701', 'charge' => 'ch_old_701', 'paid_at' => $oldTs, 'refunded_at' => null,
        ]);
        DB::table('bot_stripe_orders')->insert([
            'store_id' => $projectId, 'id' => 1, 'reference' => 'ref_st_701', 'user_id' => 701, 'product_id' => 1, 'tariff_id' => 1,
            'payment_title' => 'Stripe', 'currency' => 'EUR', 'amount' => 1200, 'days' => 30, 'promo_id' => 1, 'promo_code' => 'FLEX20',
            'state' => 'paid', 'created_at' => $now - 300, 'paid_at' => $now - 300,
        ]);
        DB::table('bot_product_subscriptions')->insert([
            ['store_id' => $projectId, 'id' => 1, 'user_id' => 701, 'product_id' => 1, 'tariff_id' => 1, 'source' => 'stripe_order:1', 'started_at' => $now - 300, 'expires_at' => $now + 30 * 86400, 'revoked' => 0],
            // User 702: Activated trial today, expired earlier today & not renewed
            ['store_id' => $projectId, 'id' => 2, 'user_id' => 702, 'product_id' => 1, 'tariff_id' => 2, 'source' => 'tariff:2:1', 'started_at' => $now - 7200, 'expires_at' => $now - 600, 'revoked' => 0],
        ]);
        // User 703: Never bought, donated 50 XTR today
        DB::table('bot_donations')->insert([
            'store_id' => $projectId, 'id' => 1, 'reference' => 'don_703', 'user_id' => 703, 'channel' => 'stars', 'provider' => 'stars',
            'amount' => 50, 'currency' => 'XTR', 'state' => 'paid', 'created_at' => $now - 500, 'paid_at' => $now - 500,
        ]);
        // User 704: Stars purchase today + Refunded (50 XTR) + Web Checkout revoked without refund (15 EUR)
        DB::table('bot_orders')->insert([
            'store_id' => $projectId, 'payload' => 'p_ref_704', 'user_id' => 704, 'course_id' => 0, 'product_id' => 1, 'tariff_id' => 1,
            'stars' => 50, 'days' => 30, 'issued_at' => $now - 400,
        ]);
        DB::table('bot_payments')->insert([
            'store_id' => $projectId, 'id' => 2, 'payload' => 'p_ref_704', 'charge' => 'ch_ref_704', 'paid_at' => $now - 400, 'refunded_at' => $now - 200,
        ]);
        DB::table('bot_external_orders')->insert([
            'store_id' => $projectId, 'id' => 1, 'reference' => 'ext_rev_704', 'claim_hash' => hash('sha256', 'c1'),
            'course_id' => 0, 'product_id' => 1, 'tariff_id' => 1, 'course_title' => 'Фитнес клуб', 'tariff_title' => 'Базовый',
            'days' => 30, 'cents' => 1500, 'provider' => 'wayforpay', 'state' => 'revoked',
            'created_at' => $now - 100, 'paid_at' => $now - 100, 'claimed_by' => 704, 'claimed_at' => $now - 100,
        ]);
        DB::table('bot_external_order_context')->insert([
            'store_id' => $projectId, 'order_id' => 1, 'currency' => 'EUR',
        ]);

        // 3) Check "Day" period: ignores 45d-old Stars payment for income/visits, classifies 701 as repeat & 704 as first-time
        $push($this->telegramCallback(604, "p{$projectId}|stats:day", 9));
        $dayText = $lastFor(604)['text'];
        $this->assertStringContainsString('Период: День', $dayText);
        $this->assertStringContainsString('— Переходы в Telegram: 1', $dayText);
        $this->assertStringContainsString('— Нажатия /start: 2', $dayText);
        $this->assertStringContainsString('— Новые подписчики: 3', $dayText);
        $this->assertStringContainsString('— Активные клиенты: 1', $dayText);
        $this->assertStringContainsString('— Купившие впервые: 1', $dayText);
        $this->assertStringContainsString('— Купившие повторно: 1', $dayText);
        $this->assertStringContainsString('— Не продлившие: 1', $dayText);
        $this->assertStringContainsString('— Не приобретавшие: 2', $dayText);
        $this->assertStringContainsString('— Активировали: 1', $dayText);
        $this->assertStringContainsString('— Применили: 1', $dayText);
        $this->assertStringContainsString('— Клиенты: 2', $dayText);
        $this->assertStringContainsString('— Оплаты: 2', $dayText);
        $this->assertStringContainsString('— Разовый: 2', $dayText);
        $this->assertStringContainsString('— Рекуррентный: 0', $dayText);
        $this->assertStringContainsString('— Поддержали: 1', $dayText);
        $this->assertStringContainsString('— Возврат средств: 1', $dayText);
        $this->assertStringContainsString('— Без возврата средств: 1', $dayText);
        $this->assertStringContainsString("Возвраты:\n— 50 ⭐", $dayText);
        $this->assertStringContainsString("Доход:\n— 27 EUR\n— 50 ⭐", $dayText);

        // 4) Check "All time" includes 45d-old subscriber & 100 XTR payment (total 150 ⭐)
        $push($this->telegramCallback(604, "p{$projectId}|stats:all", 10));
        $allText = $lastFor(604)['text'];
        $this->assertStringContainsString('Период: Все время', $allText);
        $this->assertStringContainsString('— Переходы в Telegram: 2', $allText);
        $this->assertStringContainsString('— Нажатия /start: 2', $allText);
        $this->assertStringContainsString('— Новые подписчики: 4', $allText);
        $this->assertStringContainsString('— Оплаты: 3', $allText);
        $this->assertStringContainsString("Доход:\n— 27 EUR\n— 150 ⭐", $allText);

        // 5) Check "Custom period" rejects invalid dates and filters historical 45d-ago window cleanly
        $push($this->telegramCallback(604, "p{$projectId}|stats_custom", 11));
        $this->assertStringContainsString('📅 Другой период', $lastFor(604)['text']);
        $push($this->message(604, '31.02.2026 - 01.03.2026', 12));
        $this->assertStringContainsString('Не удалось распознать период', $lastFor(604)['text']);

        $oldDate = (new \DateTimeImmutable("@{$oldTs}"))->setTimezone(new \DateTimeZone('UTC'))->format('d.m.Y');
        $push($this->message(604, "{$oldDate} - {$oldDate}", 13));
        $customMsg = $lastFor(604);
        $this->assertStringContainsString("Период: {$oldDate}", $customMsg['text']);
        $this->assertStringContainsString('— Переходы в Telegram: 1', $customMsg['text']);
        $this->assertStringContainsString('— Нажатия /start: 0', $customMsg['text']);
        $this->assertStringContainsString('— Новые подписчики: 1', $customMsg['text']);
        $this->assertStringContainsString('— Оплаты: 1', $customMsg['text']);
        $this->assertStringContainsString("Доход:\n— 100 ⭐", $customMsg['text']);
        $customYmd = (new \DateTimeImmutable("@{$oldTs}"))->setTimezone(new \DateTimeZone('UTC'))->format('Ymd');
        $this->assertSame("p{$projectId}|stats_export:custom:{$customYmd}-{$customYmd}", $buttonsMap($customMsg)['📄 Выгрузка в Excel'] ?? null);

        // 6) Check Excel (.xlsx) export produces valid OOXML ZipArchive with Summary and Transactions sheets
        $push($this->telegramCallback(604, "p{$projectId}|stats_export:all", 14));
        $docReq = Http::recorded(fn ($r) => str_ends_with($r->url(), '/bot'.config('bot.bot_token').'/sendDocument') && $r->isMultipart())->last()[0];
        $docPart = collect($docReq->data())->firstWhere('name', 'document');
        $this->assertIsArray($docPart);
        $this->assertSame('stats_all.xlsx', $docPart['filename'] ?? null);
        $xlsxTmp = tempnam(sys_get_temp_dir(), 'test_xlsx_');
        file_put_contents($xlsxTmp, $docPart['contents']);
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($xlsxTmp) === true);
            $sheet1 = $zip->getFromName('xl/worksheets/sheet1.xml');
            $sheet2 = $zip->getFromName('xl/worksheets/sheet2.xml');
            $workbook = $zip->getFromName('xl/workbook.xml');
            $zip->close();
            $this->assertIsString($workbook);
            $this->assertStringContainsString('Сводка', $workbook);
            $this->assertStringContainsString('Оплаты и возвраты', $workbook);
            $this->assertIsString($sheet1);
            $this->assertStringContainsString('Flex Power', $sheet1);
            $this->assertStringContainsString('Переходы в Telegram</t></is></c><c r="C5"><v>2</v>', $sheet1);
            $this->assertStringContainsString('Нажатия /start</t></is></c><c r="C6"><v>2</v>', $sheet1);
            $this->assertIsString($sheet2);
            $this->assertStringContainsString('Telegram Stars', $sheet2);
            $this->assertStringContainsString('Stripe', $sheet2);
            $this->assertStringContainsString('FLEX20', $sheet2);
        } finally {
            @unlink($xlsxTmp);
        }
    }

    public function test_seller_ai_support_answers_with_project_guide_and_escalates_to_operator(): void
    {
        config([
            'bot.ai_support_url' => 'https://ai.example.test/gemini_bot.php?api=1',
            'bot.ai_support_api_key' => 'test_ai_secret_key',
            'bot.ai_support_debounce_seconds' => 0,
        ]);
        Http::fake([
            'https://ai.example.test/*' => Http::response([
                'ok' => true,
                'provider' => 'gemini',
                'model' => 'gemini-3.5-flash-lite',
                'fallback_used' => false,
                'text' => 'Создайте бота в @BotFather и отправьте токен в @jogos360bot.',
            ]),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1, 'id' => 900, 'username' => 'jogos360bot']]),
        ]);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        $push = fn (array $update) => $this->postJson('/api/bot/telegram', $update, $headers)->assertNoContent();
        $lastFor = fn (int $chatId) => Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && ($r->data()['chat_id'] ?? null) === $chatId)->last()[0]->data();

        $push($this->message(610, '/start', 1));
        $push($this->telegramCallback(610, 'acc_start_lang:ru', 2));
        $push($this->message(610, '🤝 Поддержка', 3));
        $intro = $lastFor(610);
        $this->assertStringContainsString('👋 Чем можем вам помочь?', $intro['text']);

        $push($this->message(610, 'Как подключить моего бота?', 4));
        $answer = $lastFor(610);
        $this->assertStringContainsString('@BotFather', $answer['text']);
        Http::assertSent(fn ($r) => $r->url() === 'https://ai.example.test/gemini_bot.php?api=1'
            && $r->header('X-API-Key')[0] === 'test_ai_secret_key'
            && str_contains((string) ($r->data()['system'] ?? ''), 'Jogos')
            && str_contains((string) ($r->data()['prompt'] ?? ''), 'Как подключить моего бота?'));

        $ticketId = (int) DB::table('bot_ai_support_tickets')->where('user_id', 610)->value('id');
        $push($this->telegramCallback(610, "sup_mgr:{$ticketId}", 5));
        $this->assertStringContainsString('Ваше обращение передано специалисту.', $lastFor(610)['text']);
        $this->assertSame('waiting_for_manager', DB::table('bot_ai_support_tickets')->where('id', $ticketId)->value('status'));
        $this->assertStringContainsString("#SUP-".str_pad((string) $ticketId, 4, '0', STR_PAD_LEFT), $lastFor(17)['text']);
    }

    private function enableServiceNotifications(): void
    {
        config(['bot.service_bot_token' => '777:service_token', 'bot.service_chat_id' => '-1001234567890']);
    }

    private function course(int $store, int $course, string $title = 'Course'): void
    {
        DB::table('bot_courses')->insert([
            'store_id' => $store, 'id' => $course, 'title' => $title, 'description' => 'Details', 'stars' => 100, 'days' => 7, 'published' => 1,
        ]);
    }

    private function message(int $user, string $text, int $update): array
    {
        return ['update_id' => $update, 'message' => ['message_id' => $update, 'text' => $text,
            'chat' => ['id' => $user, 'type' => 'private'], 'date' => time()]];
    }

    private function telegramCallback(int $user, string $action, int $update, ?int $messageId = null): array
    {
        $message = ['chat' => ['id' => $user, 'type' => 'private']];
        if ($messageId !== null) {
            $message['message_id'] = $messageId;
        }

        return ['update_id' => $update, 'callback_query' => ['id' => 'query-'.$update, 'data' => $action, 'from' => ['id' => $user],
            'message' => $message]];
    }
}
