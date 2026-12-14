<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Bot\CurrencyConverter;
use App\Services\Bot\QueueMonitor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WebAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_renders_login_form_for_guests_and_dashboard_after_sign_in(): void
    {
        $user = User::factory()->create([
            'name' => 'Denis',
            'email' => 'denis@example.com',
            'password' => 'secret12345',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Вход · Jogos')
            ->assertSee('Jogos')
            ->assertSee('Вход в кабинет')
            ->assertSee('autocomplete="username"', false)
            ->assertSee('autocomplete="current-password"', false);

        $this->get('/login')->assertRedirect('/');

        $this->post('/login', [
            'email' => 'denis@example.com',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/login', [
            'email' => 'denis@example.com',
            'password' => 'secret12345',
            'remember' => '1',
        ])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);

        $this->get('/')
            ->assertOk()
            ->assertSee('Кабинет · Jogos')
            ->assertSee('Вы вошли в систему')
            ->assertSee('denis@example.com')
            ->assertSee('Выйти');

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_login_rate_limiter_blocks_excessive_failed_attempts(): void
    {
        User::factory()->create([
            'email' => 'limited@example.com',
            'password' => 'correct-pass-9',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'limited@example.com', 'password' => 'bad'])->assertSessionHasErrors('email');
        }

        $this->post('/login', ['email' => 'limited@example.com', 'password' => 'correct-pass-9'])
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString('Слишком много попыток входа', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_missing_web_page_uses_custom_404_template(): void
    {
        $this->get('/non-existent-route-check')
            ->assertNotFound()
            ->assertSee('404 — Страница не найдена · Jogos')
            ->assertSee('Страница не найдена')
            ->assertSee('На главную');
    }

    public function test_bot_user_command_creates_and_updates_registered_user(): void
    {
        $this->artisan('bot:user', [
            'email' => 'Author@Example.com',
            '--name' => 'Автор Курсов',
            '--password' => 'password123',
        ])->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'email' => 'author@example.com',
            'name' => 'Автор Курсов',
        ]);

        $this->post('/login', [
            'email' => 'author@example.com',
            'password' => 'password123',
        ])->assertRedirect('/');
        $this->assertAuthenticated();
    }

    public function test_admin_queue_monitor_shows_last_10_minutes_logs_filters_and_runs_tick(): void
    {
        $user = User::factory()->create([
            'name' => 'Admin',
            'email' => 'queue-admin@example.com',
            'password' => 'secret12345',
        ]);

        // Guest cannot open queue routes or trigger tick
        $this->get('/queues')->assertRedirect('/login');
        $this->post('/queues/tick')->assertRedirect('/login');

        $now = time();
        DB::table('bot_stores')->insertOrIgnore(['id' => 0]);
        DB::table('bot_automation_rules')->insert([
            'store_id' => 0, 'id' => 1, 'event' => 'start', 'course_id' => 0, 'delay_minutes' => 2,
            'kind' => 'message', 'value' => 'Привет из очереди!', 'locale' => '*', 'enabled' => 1,
        ]);
        DB::table('bot_automation_jobs')->insert([
            [
                'store_id' => 0, 'id' => 1, 'rule_id' => 1, 'event_key' => 'start:701',
                'user_id' => 701, 'course_id' => 0, 'kind' => 'message', 'value' => 'Привет из очереди!',
                'locale' => '*', 'due_at' => $now - 60, 'attempts' => 0, 'state' => 'pending',
            ],
            [
                'store_id' => 0, 'id' => 2, 'rule_id' => 1, 'event_key' => 'start:702',
                'user_id' => 702, 'course_id' => 0, 'kind' => 'message', 'value' => 'Привет позже!',
                'locale' => '*', 'due_at' => $now + 300, 'attempts' => 0, 'state' => 'pending',
            ],
        ]);

        // Seed one log older than 10 minutes (must be excluded) and two within the last 10 minutes
        QueueMonitor::record('automation', 'sent', 'Старое событие 15 мин назад', 0, 100, 'old:1', $now - 900);
        QueueMonitor::record('automation', 'sent', 'Свежее сообщение автоматизации', 0, 700, 'job:9:r1', $now - 120);
        QueueMonitor::record('support', 'failed', 'Ошибка Telegram (403): blocked', 0, 705, 'support:3', $now - 30);

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertSee('Планировщик и очереди · последние 10 минут')
            ->assertSeeText('Планировщик bot:tick не запускался за последние 10 минут')
            ->assertSee('schedule:run')
            ->assertDontSee('/usr/local/bin/lsphp')
            ->assertSee('Свежее сообщение автоматизации')
            ->assertSee('Ошибка Telegram (403): blocked')
            ->assertDontSee('Старое событие 15 мин назад')
            ->assertSee('start:701')
            ->assertSee('Просрочено, ждёт bot:tick');

        // Filter by queue & status
        $this->actingAs($user)
            ->get('/queues?queue=support&status=failed')
            ->assertOk()
            ->assertSee('Ошибка Telegram (403): blocked')
            ->assertDontSee('Свежее сообщение автоматизации');

        // Configure main bot & run bot:tick from web admin UI
        config(['bot.bot_token' => '123:example_key', 'bot.project_key' => str_repeat('ab', 32), 'app.url' => 'https://bot.test']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => 123, 'username' => 'jogos_test_bot']])]);

        $this->actingAs($user)
            ->post('/queues/tick')
            ->assertRedirect('/');

        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => 0, 'id' => 1, 'state' => 'sent']);
        $this->assertDatabaseHas('bot_automation_jobs', ['store_id' => 0, 'id' => 2, 'state' => 'pending']);
        $this->assertDatabaseHas('bot_queue_logs', ['queue' => 'tick', 'status' => 'tick_ok']);
        $this->assertDatabaseHas('bot_queue_logs', ['queue' => 'automation', 'status' => 'sent', 'user_id' => 701]);

        $ticksBeforeSchedule = DB::table('bot_queue_logs')->where('queue', 'tick')->count();
        $this->artisan('schedule:run')->assertSuccessful();
        $this->assertSame($ticksBeforeSchedule + 1, DB::table('bot_queue_logs')->where('queue', 'tick')->count());

        $this->actingAs($user)
            ->get('/queues')
            ->assertOk()
            ->assertSee('Планировщик работает')
            ->assertSee('Правило #1 (start · message): доставлено')
            ->assertDontSeeText('Планировщик bot:tick не запускался за последние 10 минут');
    }

    public function test_currency_rates_sync_command_schedule_and_web_admin_log(): void
    {
        $user = User::factory()->create([
            'name' => 'FX Admin',
            'email' => 'fx-admin@example.com',
            'password' => 'secret12345',
        ]);

        // Guest cannot trigger manual FX sync
        $this->post('/currency-rates/sync')->assertRedirect('/login');

        // Verify 4x/day (everySixHours) schedule is registered
        $events = collect(app(Schedule::class)->events());
        $currencyEvent = $events->first(static fn ($event): bool => str_contains((string) $event->description, 'bot:sync-currencies'));
        $this->assertNotNull($currencyEvent);
        $this->assertSame('0 */6 * * *', $currencyEvent->expression);

        // Without API key configured, manual sync logs 'skipped' and shows warning in admin panel
        config(['bot.currency_api_key' => '']);
        $this->artisan('bot:sync-currencies')->assertSuccessful();
        $this->assertDatabaseHas('bot_queue_logs', ['queue' => 'currency_rates', 'status' => 'skipped']);

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertSee('Конвертер и курсы валют')
            ->assertSeeText('Не задан CURRENCY_API_KEY')
            ->assertSee('Пропущено обновление курсов');

        // Configure API key and run manual sync via web admin button
        config(['bot.currency_api_key' => 'cur_live_secret_123']);
        Http::fake([
            'https://api.currencyapi.com/v3/latest*' => Http::response([
                'meta' => ['last_updated_at' => '2026-12-14T12:00:00Z'],
                'data' => [
                    'EUR' => ['code' => 'EUR', 'value' => 0.90],
                    'UAH' => ['code' => 'UAH', 'value' => 40.50],
                    'GEL' => ['code' => 'GEL', 'value' => 2.75],
                    'RUB' => ['code' => 'RUB', 'value' => 98.40],
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->post('/currency-rates/sync')
            ->assertRedirect('/');

        Http::assertSent(fn ($r) => $r->url() === CurrencyConverter::ENDPOINT
            && ($r->header('apikey')[0] ?? '') === 'cur_live_secret_123');

        $this->assertDatabaseHas('bot_currency_rates', ['code' => 'USD', 'rate_per_usd' => 1.0]);
        $this->assertDatabaseHas('bot_currency_rates', ['code' => 'EUR']);
        $this->assertDatabaseHas('bot_currency_rates', ['code' => 'UAH']);
        $this->assertDatabaseHas('bot_queue_logs', ['queue' => 'currency_rates', 'status' => 'sent']);

        // Prune retains currency_rates logs past 24 hours (up to 7 days) so 4x/day sync logs remain visible
        QueueMonitor::record('automation', 'sent', 'Old automation log', 0, null, null, time() - 90000);
        QueueMonitor::record('currency_rates', 'sent', '2 days ago FX run', null, null, 'old:fx', time() - 2 * 86400);
        QueueMonitor::prune();
        $this->assertDatabaseMissing('bot_queue_logs', ['summary' => 'Old automation log']);
        $this->assertDatabaseHas('bot_queue_logs', ['summary' => '2 days ago FX run']);

        $this->actingAs($user)
            ->get('/queues')
            ->assertOk()
            ->assertSee('Синхронизация курсов работает')
            ->assertSee('Обновлено курсов валют: 5 (CurrencyAPI v3).')
            ->assertSee('40.5')
            ->assertSee('GEL')
            ->assertSee('2 days ago FX run');
    }

    public function test_admin_sidebar_users_directory_lists_and_filters_registered_users(): void
    {
        $admin = User::factory()->create([
            'name' => 'Main Admin',
            'email' => 'main-admin@example.com',
            'password' => 'secret12345',
        ]);
        User::factory()->create([
            'name' => 'Second Manager',
            'email' => 'second@example.com',
            'password' => 'secret12345',
        ]);

        // Guest cannot access /users
        $this->get('/users')->assertRedirect('/login');

        // Seed platform authors, projects, and bot subscribers with active accesses
        $now = time();
        config(['bot.admins' => '9001']);
        DB::table('bot_stores')->insertOrIgnore([['id' => 0], ['id' => 1]]);
        DB::table('bot_projects')->insert([
            'id' => 1,
            'name' => 'Stretch Academy',
            'username' => 'stretch_bot',
            'token' => 'sealed',
            'route' => 'stretch',
            'secret' => 'sec',
            'enabled' => 1,
            'bot_id' => 999,
        ]);
        DB::table('bot_project_owners')->insert([
            'project_id' => 1,
            'user_id' => 9002,
        ]);
        DB::table('bot_platform_authors')->insert([
            ['user_id' => 9001, 'seen_at' => $now - 60, 'lang' => 'ru', 'timezone' => 'Europe/Kyiv', 'email' => 'owner@jogos.test'],
            ['user_id' => 9002, 'seen_at' => null, 'lang' => 'en', 'timezone' => 'UTC', 'email' => null],
        ]);
        DB::table('bot_subscribers')->insert([
            [
                'store_id' => 0, 'user_id' => 9001, 'username' => 'platform_chief',
                'first_name' => 'Denis', 'lang' => 'ru', 'started_at' => $now - 120, 'email' => 'chief@jogos.test',
            ],
            [
                'store_id' => 1, 'user_id' => 7101, 'username' => 'AlexBuyer',
                'first_name' => 'Alexey', 'lang' => 'ru', 'started_at' => $now - 30, 'email' => 'alex@buyer.test',
            ],
        ]);
        DB::table('bot_products')->insert([
            'store_id' => 1, 'id' => 1, 'public_id' => 'prt_test1', 'title' => 'Course', 'published' => 1, 'created_at' => $now,
        ]);
        DB::table('bot_product_subscriptions')->insert([
            'store_id' => 1, 'id' => 1, 'user_id' => 7101, 'product_id' => 1, 'source' => 'stars', 'started_at' => $now, 'expires_at' => null, 'revoked' => 0,
        ]);
        DB::table('bot_courses')->insert([
            'store_id' => 1, 'id' => 1, 'title' => 'Lesson Pack', 'description' => 'Desc', 'stars' => 0, 'days' => 0, 'published' => 1,
        ]);
        DB::table('bot_enrollments')->insert([
            'store_id' => 1, 'user_id' => 7101, 'course_id' => 1, 'started_at' => $now,
        ]);
        DB::table('bot_access_grants')->insert([
            'store_id' => 1, 'user_id' => 7101, 'course_id' => 1, 'source' => 'stars', 'expires_at' => null,
        ]);

        // Settings page shows sidebar with active link on Настройки and link to Пользователи
        $settingsPage = $this->actingAs($admin)->get('/')->assertOk();
        $settingsPage
            ->assertSee('Меню панели администратора')
            ->assertSee('Настройки и система')
            ->assertSee('href="'.route('users.index').'"', false)
            ->assertSee('href="'.route('home').'"', false)
            ->assertSee('$13.00 / 1000 ⭐');

        // Users page shows all registered groups and marks Пользователи active in sidebar
        $usersPage = $this->actingAs($admin)->get('/users')->assertOk();
        $usersPage
            ->assertSee('Пользователи · Кабинет · Jogos')
            ->assertSee('Зарегистрированные пользователи')
            ->assertSee('9001')
            ->assertSee('@platform_chief')
            ->assertSee('Админ платформы')
            ->assertSee('Ожидает /start')
            ->assertSee('#1 · Stretch Academy (@stretch_bot)')
            ->assertSee('Alexey')
            ->assertSee('@AlexBuyer')
            ->assertSee('Подписок: 1 · Курсов: 1')
            ->assertSee('main-admin@example.com')
            ->assertSee('second@example.com');

        // Filter by category and case-insensitive search
        $this->actingAs($admin)
            ->get('/users?type=subscribers&store=1&q=alexbuyer')
            ->assertOk()
            ->assertSee('Alexey')
            ->assertDontSee('@platform_chief')
            ->assertDontSee('second@example.com');

        $this->actingAs($admin)
            ->get('/users?type=web&q=second')
            ->assertOk()
            ->assertSee('Зарегистрированные веб-пользователи (1)')
            ->assertSee('Second Manager')
            ->assertSee('second@example.com')
            ->assertDontSee('Подписчики и покупатели ботов')
            ->assertDontSee('Alexey');
    }
}
