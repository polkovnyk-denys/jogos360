<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_goodman_user_command_creates_and_updates_registered_user(): void
    {
        $this->artisan('goodman:user', [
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
}
