<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Bot\QueueMonitor;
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
}
