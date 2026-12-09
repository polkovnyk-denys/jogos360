<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

final class BotUser extends Command
{
    protected $signature = 'bot:user
        {email : User email for web login}
        {--name=Администратор : Display name}
        {--password= : Password (min 8 characters; prompted if omitted)}';

    protected $description = 'Create or update a registered web user';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Укажите корректный e-mail.');

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?? '');
        if ($password === '') {
            $password = (string) $this->secret('Введите пароль (минимум 8 символов)');
        }
        if (mb_strlen($password) < 8) {
            $this->error('Пароль должен содержать минимум 8 символов.');

            return self::FAILURE;
        }

        $name = trim((string) $this->option('name')) ?: 'Администратор';
        $user = User::updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => $password],
        );

        $this->info("Пользователь сохранён: {$user->email} ({$user->name})");

        return self::SUCCESS;
    }
}
