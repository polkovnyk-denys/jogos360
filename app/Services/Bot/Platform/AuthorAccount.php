<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use App\Services\Bot\BotLocale;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Payments\CheckoutService;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use PDO;

trait AuthorAccount
{
    private const ACCOUNT_TIMEZONES = [
        'UTC',
        'Europe/Kyiv',
        'Europe/Moscow',
        'Europe/Warsaw',
        'Europe/London',
        'Asia/Almaty',
        'Asia/Tashkent',
        'Asia/Dubai',
        'America/New_York',
    ];

    private function authorLocale(int $user): string
    {
        $row = $this->query('SELECT lang FROM bot_platform_authors WHERE user_id = ?', [$user])->fetch();

        return BotLocale::resolve($row['lang'] ?? null);
    }

    private function authorUi(int $user, string $key, array $replace = []): string
    {
        return BotLocale::adminText($this->authorLocale($user), $key, $replace);
    }

    private function sellerKeyboard(int $user): array
    {
        $rows = [
            [['text' => $this->authorUi($user, 'kb_projects')], ['text' => $this->authorUi($user, 'kb_training')]],
            [['text' => $this->authorUi($user, 'kb_account')], ['text' => $this->authorUi($user, 'kb_support')]],
        ];
        if ($this->platformAdmin($user)) {
            $rows[] = [['text' => $this->authorUi($user, 'kb_admin')]];
        }

        return [
            'keyboard' => $rows,
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    private function sendSellerKeyboard(int $user, string $text): void
    {
        ($this->controller)('sendMessage', [
            'chat_id' => $user,
            'text' => $text,
            'reply_markup' => $this->sellerKeyboard($user),
        ]);
    }

    private function sellerMenuAction(string $text): ?string
    {
        $normalized = str_replace("\u{FE0F}", '', trim($text));
        $map = [
            'kb_projects' => 'projects',
            'kb_training' => 'training',
            'kb_account' => 'account',
            'kb_support' => 'support',
            'kb_admin' => 'admin_panel',
        ];
        foreach (array_keys(BotLocale::NAMES) as $locale) {
            foreach ($map as $key => $action) {
                if ($normalized === str_replace("\u{FE0F}", '', BotLocale::adminText($locale, $key))) {
                    return $action;
                }
            }
        }

        return null;
    }

    private function ensureAuthorProfile(int $user): array
    {
        $profile = $this->query('SELECT * FROM bot_platform_authors WHERE user_id = ?', [$user])->fetch();
        if (! $profile) {
            $this->query('INSERT OR IGNORE INTO bot_platform_authors (user_id, seen_at) VALUES (?, ?)', [$user, time()]);
            $profile = $this->query('SELECT * FROM bot_platform_authors WHERE user_id = ?', [$user])->fetch();
        }

        return $profile ?: [
            'user_id' => $user, 'lang' => null, 'timezone' => null, 'email' => null,
            'api_token_hash' => null, 'api_token_preview' => null, 'input_state' => null,
        ];
    }

    private function authorInputState(int $user): ?string
    {
        $row = $this->query('SELECT input_state FROM bot_platform_authors WHERE user_id = ?', [$user])->fetch();

        return $row['input_state'] ?? null;
    }

    private function setAuthorInputState(int $user, ?string $state): void
    {
        $this->ensureAuthorProfile($user);
        $this->query('UPDATE bot_platform_authors SET input_state = ? WHERE user_id = ?', [$state, $user]);
    }

    private function showAccount(int $user): void
    {
        $this->select($user, null);
        $this->setAuthorInputState($user, null);
        $profile = $this->ensureAuthorProfile($user);
        $lang = BotLocale::resolve($profile['lang'] ?? BotLocale::DEFAULT);
        $langName = BotLocale::NAMES[$lang];
        $tz = ($profile['timezone'] ?? '') !== '' ? $profile['timezone'] : $this->timezone->getName();
        $email = ($profile['email'] ?? '') !== '' ? $profile['email'] : $this->authorUi($user, 'acc_email_missing');

        $projectIds = $this->platformAdmin($user)
            ? array_map('intval', $this->query('SELECT id FROM bot_projects WHERE enabled = 1')->fetchAll(PDO::FETCH_COLUMN))
            : array_map('intval', $this->query(
                'SELECT p.id FROM bot_projects p JOIN bot_project_owners o ON o.project_id = p.id WHERE p.enabled = 1 AND o.user_id = ?',
                [$user],
            )->fetchAll(PDO::FETCH_COLUMN));

        $usdTurnoverCents = 0;
        $starsTurnover = 0;
        if ($projectIds !== []) {
            $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
            $usdTurnoverCents = (int) $this->query(
                "SELECT COALESCE(SUM(o.cents), 0)
                 FROM bot_external_orders o
                 LEFT JOIN bot_external_order_context x ON x.store_id = o.store_id AND x.order_id = o.id
                 WHERE o.store_id IN ({$placeholders}) AND o.state = 'paid' AND o.provider NOT IN ('test', 'promo')
                   AND COALESCE(x.currency, 'USD') = 'USD'",
                $projectIds,
            )->fetchColumn();
            $starsTurnover = (int) $this->query(
                "SELECT COALESCE(SUM(o.stars), 0)
                 FROM bot_payments p
                 JOIN bot_orders o ON o.store_id = p.store_id AND o.payload = p.payload
                 WHERE p.store_id IN ({$placeholders}) AND p.refunded_at IS NULL",
                $projectIds,
            )->fetchColumn();
        }
        $turnoverText = CheckoutService::textAmount($usdTurnoverCents).' $'.($starsTurnover > 0 ? " + {$starsTurnover} ⭐" : '');
        $apiStatus = ($profile['api_token_preview'] ?? '') !== '' ? $profile['api_token_preview'] : $this->authorUi($user, 'acc_api_not_issued');

        $text = $this->authorUi($user, 'acc_title')."\n\n"
            ."— ID: {$user}\n"
            .'— '.$this->authorUi($user, 'acc_lang').": {$langName}\n"
            .'— '.$this->authorUi($user, 'acc_tz').": {$tz}\n"
            .'— '.$this->authorUi($user, 'acc_email').": {$email}\n"
            .'— '.$this->authorUi($user, 'acc_api_token').": {$apiStatus}\n"
            .'— '.$this->authorUi($user, 'acc_balance').": 0 $\n\n"
            .$this->authorUi($user, 'acc_projects_hdr')."\n"
            .'— '.$this->authorUi($user, 'acc_active_projects').': '.count($projectIds)."\n"
            .'— '.$this->authorUi($user, 'acc_turnover').": {$turnoverText}\n\n"
            .$this->authorUi($user, 'acc_partner_hdr')."\n"
            .'— '.$this->authorUi($user, 'acc_partners').": 0\n"
            .'— '.$this->authorUi($user, 'acc_partner_balance').': 0 $';

        $this->send($user, $text, [
            [['text' => $this->authorUi($user, 'acc_btn_lang'), 'callback_data' => 'acc_lang'], ['text' => $this->authorUi($user, 'acc_btn_tz'), 'callback_data' => 'acc_tz']],
            [['text' => $this->authorUi($user, 'acc_btn_email'), 'callback_data' => 'acc_email'], ['text' => $this->authorUi($user, 'acc_btn_api'), 'callback_data' => 'acc_api']],
            [['text' => $this->authorUi($user, 'kb_projects'), 'callback_data' => 'projects']],
        ]);
    }

    private function showTraining(int $user): void
    {
        $this->select($user, null);
        $this->setAuthorInputState($user, null);
        $text = $this->authorUi($user, 'training_title')."\n\n".$this->authorUi($user, 'training_body');

        $this->send($user, $text, [
            [['text' => $this->authorUi($user, 'btn_write_support'), 'callback_data' => 'acc_support']],
            [['text' => $this->authorUi($user, 'kb_projects'), 'callback_data' => 'projects']],
        ]);
    }

    private function sendWelcomeLanguagePicker(int $user): void
    {
        $this->setAuthorInputState($user, null);
        $buttons = array_map(
            static fn (string $code, string $name): array => [
                'text' => $name,
                'callback_data' => "acc_start_lang:{$code}",
            ],
            array_keys(BotLocale::NAMES),
            array_values(BotLocale::NAMES),
        );
        $this->send($user, $this->authorUi($user, 'choose_language'), array_chunk($buttons, 2));
    }

    private function accountLanguageMenu(int $user): void
    {
        $this->setAuthorInputState($user, null);
        $profile = $this->ensureAuthorProfile($user);
        $current = BotLocale::resolve($profile['lang'] ?? BotLocale::DEFAULT);
        $buttons = array_map(
            static fn (string $code, string $name): array => [
                'text' => ($code === $current ? '● ' : '').$name,
                'callback_data' => "acc_lang_set:{$code}",
            ],
            array_keys(BotLocale::NAMES),
            array_values(BotLocale::NAMES),
        );
        $rows = array_chunk($buttons, 2);
        $rows[] = [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'acc_home']];
        $this->send($user, $this->authorUi($user, 'acc_lang_title', ['name' => BotLocale::NAMES[$current], 'code' => $current]), $rows);
    }

    private function setAccountLanguage(int $user, string $locale): void
    {
        if (! BotLocale::supports($locale)) {
            return;
        }
        $this->ensureAuthorProfile($user);
        $this->query('UPDATE bot_platform_authors SET lang = ? WHERE user_id = ?', [$locale, $user]);
        $this->query(
            'INSERT INTO bot_subscribers (store_id, user_id, lang) VALUES (0, ?, ?)
             ON CONFLICT(store_id, user_id) DO UPDATE SET lang = excluded.lang',
            [$user, $locale],
        );
        $this->sendSellerKeyboard($user, $this->authorUi($user, 'lang_selected', ['name' => BotLocale::NAMES[$locale]]));
        $this->accountLanguageMenu($user);
    }

    private function accountTimezoneMenu(int $user): void
    {
        $this->setAuthorInputState($user, null);
        $profile = $this->ensureAuthorProfile($user);
        $current = ($profile['timezone'] ?? '') !== '' ? $profile['timezone'] : $this->timezone->getName();
        $rows = [];
        foreach (array_chunk(self::ACCOUNT_TIMEZONES, 2) as $pair) {
            $rows[] = array_map(
                static fn (string $tz): array => [
                    'text' => ($tz === $current ? '● ' : '').$tz,
                    'callback_data' => "acc_tz_set:{$tz}",
                ],
                $pair,
            );
        }
        $rows[] = [['text' => $this->authorUi($user, 'btn_tz_manual'), 'callback_data' => 'acc_tz_input']];
        $rows[] = [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'acc_home']];
        $this->send($user, $this->authorUi($user, 'acc_tz_title', ['tz' => $current]), $rows);
    }

    private function setAccountTimezone(int $user, string $tz): void
    {
        if (! in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            return;
        }
        $this->ensureAuthorProfile($user);
        $this->query('UPDATE bot_platform_authors SET timezone = ? WHERE user_id = ?', [$tz, $user]);
        $this->accountTimezoneMenu($user);
    }

    private function beginAccountTimezoneInput(int $user): void
    {
        $this->setAuthorInputState($user, 'timezone');
        $this->send($user, $this->authorUi($user, 'acc_tz_prompt'), [
            [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'acc_tz']],
        ]);
    }

    private function beginAccountEmailInput(int $user): void
    {
        $profile = $this->ensureAuthorProfile($user);
        $this->setAuthorInputState($user, 'email');
        $current = ($profile['email'] ?? '') !== '' ? $profile['email'] : $this->authorUi($user, 'acc_email_not_set');
        $this->send($user, $this->authorUi($user, 'acc_email_prompt', ['email' => $current]), [
            [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'acc_home']],
        ]);
    }

    private function accountApiMenu(int $user, ?string $newToken = null): void
    {
        $this->setAuthorInputState($user, null);
        $profile = $this->ensureAuthorProfile($user);
        $projectIds = $this->query(
            'SELECT p.id, p.name, p.username FROM bot_projects p JOIN bot_project_owners o ON o.project_id = p.id WHERE p.enabled = 1 AND o.user_id = ? ORDER BY p.id',
            [$user],
        )->fetchAll();
        $projectsList = $projectIds !== []
            ? implode("\n", array_map(static function (array $p): string {
                $hasName = ($p['name'] ?? '') !== '';
                $hasBot = ($p['username'] ?? '') !== '';
                $label = match (true) {
                    $hasName && $hasBot => "{$p['name']} (@{$p['username']}, store ID: {$p['id']})",
                    $hasName => "{$p['name']} (store ID: {$p['id']})",
                    $hasBot => "@{$p['username']} (store ID: {$p['id']})",
                    default => "#{$p['id']} (store ID: {$p['id']})",
                };

                return "— {$label}";
            }, $projectIds))
            : $this->authorUi($user, 'acc_api_no_projects');

        $status = ($profile['api_token_preview'] ?? '') !== '' ? $profile['api_token_preview'] : $this->authorUi($user, 'acc_api_not_issued');
        $text = $newToken !== null
            ? $this->authorUi($user, 'acc_api_created', ['token' => $newToken])
            : $this->authorUi($user, 'acc_api_title', ['status' => $status, 'projects' => $projectsList]);

        $buttons = [
            [['text' => $this->authorUi($user, ($profile['api_token_preview'] ?? '') !== '' ? 'btn_api_reissue' : 'btn_api_issue'), 'callback_data' => 'acc_api_gen']],
        ];
        if (($profile['api_token_preview'] ?? '') !== '') {
            $buttons[] = [['text' => $this->authorUi($user, 'btn_api_revoke'), 'callback_data' => 'acc_api_revoke']];
        }
        $buttons[] = [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'acc_home']];
        $this->send($user, $text, $buttons);
    }

    private function generateAccountApiToken(int $user): void
    {
        $this->ensureAuthorProfile($user);
        $token = 'gm_'.bin2hex(random_bytes(24));
        $hash = hash('sha256', $token);
        $preview = substr($token, 0, 8).'…'.substr($token, -4);
        $this->query(
            'UPDATE bot_platform_authors SET api_token_hash = ?, api_token_preview = ? WHERE user_id = ?',
            [$hash, $preview, $user],
        );
        $this->accountApiMenu($user, $token);
    }

    private function revokeAccountApiToken(int $user): void
    {
        $this->ensureAuthorProfile($user);
        $this->query('UPDATE bot_platform_authors SET api_token_hash = NULL, api_token_preview = NULL WHERE user_id = ?', [$user]);
        $this->accountApiMenu($user);
    }

    private function handleAuthorInputState(int $user, string $text): bool
    {
        $profile = $this->query('SELECT input_state FROM bot_platform_authors WHERE user_id = ?', [$user])->fetch();
        $state = $profile['input_state'] ?? null;
        if ($state === null) {
            return false;
        }
        if ($state === 'email') {
            if ($text === '-') {
                $this->query('UPDATE bot_platform_authors SET email = NULL, input_state = NULL WHERE user_id = ?', [$user]);
                $this->showAccount($user);

                return true;
            }
            $email = ServiceNotifications::email($text);
            if ($email === null) {
                $this->send($user, $this->authorUi($user, 'acc_email_invalid'), [
                    [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'acc_home']],
                ]);

                return true;
            }
            $this->query('UPDATE bot_platform_authors SET email = ?, input_state = NULL WHERE user_id = ?', [$email, $user]);
            $this->showAccount($user);

            return true;
        }
        if ($state === 'timezone') {
            if (! in_array($text, DateTimeZone::listIdentifiers(), true)) {
                $this->send($user, $this->authorUi($user, 'acc_tz_invalid'), [
                    [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'acc_tz']],
                ]);

                return true;
            }
            $this->query('UPDATE bot_platform_authors SET timezone = ?, input_state = NULL WHERE user_id = ?', [$text, $user]);
            $this->accountTimezoneMenu($user);

            return true;
        }
        if ($state === 'ai_support') {
            return $this->handleAiSupportMessage($user, $text);
        }

        return false;
    }

    private function isAccountCallbackData(string $data): bool
    {
        return in_array($data, ['acc_home', 'acc_lang', 'acc_tz', 'acc_tz_input', 'acc_email', 'acc_api', 'acc_api_gen', 'acc_api_revoke', 'acc_training', 'acc_support', 'acc_ai_reset', 'acc_support_human'], true)
            || str_starts_with($data, 'acc_lang_set:') || str_starts_with($data, 'acc_start_lang:') || str_starts_with($data, 'acc_tz_set:');
    }

    private function handleAccountCallback(int $user, string $data, ?array $callback): bool
    {
        if ($this->isAccountCallbackData($data)) {
            $this->answer($callback);
            if ($data === 'acc_home') {
                $this->showAccount($user);
            } elseif ($data === 'acc_lang') {
                $this->accountLanguageMenu($user);
            } elseif (str_starts_with($data, 'acc_start_lang:')) {
                $locale = substr($data, strlen('acc_start_lang:'));
                if (BotLocale::supports($locale)) {
                    $this->query(
                        'INSERT INTO bot_subscribers (store_id, user_id, lang, started_at) VALUES (0, ?, ?, ?)
                         ON CONFLICT(store_id, user_id) DO UPDATE SET lang = excluded.lang',
                        [$user, $locale, time()],
                    );
                    $this->startSellerSession($user, $locale);
                }
            } elseif (str_starts_with($data, 'acc_lang_set:')) {
                $this->setAccountLanguage($user, substr($data, strlen('acc_lang_set:')));
            } elseif ($data === 'acc_tz') {
                $this->accountTimezoneMenu($user);
            } elseif (str_starts_with($data, 'acc_tz_set:')) {
                $this->setAccountTimezone($user, substr($data, strlen('acc_tz_set:')));
            } elseif ($data === 'acc_tz_input') {
                $this->beginAccountTimezoneInput($user);
            } elseif ($data === 'acc_email') {
                $this->beginAccountEmailInput($user);
            } elseif ($data === 'acc_api') {
                $this->accountApiMenu($user);
            } elseif ($data === 'acc_api_gen') {
                $this->generateAccountApiToken($user);
            } elseif ($data === 'acc_api_revoke') {
                $this->revokeAccountApiToken($user);
            } elseif ($data === 'acc_training') {
                $this->showTraining($user);
            } elseif ($data === 'acc_support') {
                $this->openSellerSupport($user, $callback);
            } elseif ($data === 'acc_ai_reset') {
                $this->resetAiSupport($user);
            } elseif ($data === 'acc_support_human') {
                $this->openHumanSellerSupport($user, $callback);
            }

            return true;
        }

        return false;
    }

    private function openSellerSupport(int $user, ?array $callback = null, ?array $originalUpdate = null): void
    {
        if (! AiSupportService::isConfigured()) {
            $this->openHumanSellerSupport($user, $callback, $originalUpdate);

            return;
        }
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
        $this->select($user, null);
        $this->setAuthorInputState($user, 'ai_support');
        $this->send($user, $this->authorUi($user, 'ai_support_intro'), $this->aiSupportButtons($user));
    }

    private function resetAiSupport(int $user): void
    {
        Cache::forget("bot:ai_support:{$user}");
        $this->setAuthorInputState($user, 'ai_support');
        $this->send($user, $this->authorUi($user, 'ai_support_reset'), $this->aiSupportButtons($user));
    }

    private function handleAiSupportMessage(int $user, string $text): bool
    {
        $question = trim($text);
        if ($question === '') {
            return true;
        }
        $cacheKey = "bot:ai_support:{$user}";
        $history = Cache::get($cacheKey, []);
        if (! is_array($history)) {
            $history = [];
        }
        $result = AiSupportService::ask($question, $this->authorLocale($user), $history);
        $buttons = $this->aiSupportButtons($user);
        if (! ($result['ok'] ?? false)) {
            $this->send($user, $this->authorUi($user, 'ai_support_error'), $buttons);

            return true;
        }
        $answer = (string) $result['text'];
        $history[] = ['role' => 'user', 'content' => $question];
        $history[] = ['role' => 'assistant', 'content' => $answer];
        Cache::put($cacheKey, array_slice($history, -12), 3600);
        $this->send($user, $answer, $buttons);

        return true;
    }

    private function aiSupportButtons(int $user): array
    {
        return [
            [
                ['text' => $this->authorUi($user, 'btn_ai_reset'), 'callback_data' => 'acc_ai_reset'],
                ['text' => $this->authorUi($user, 'btn_ai_human'), 'callback_data' => 'acc_support_human'],
            ],
            [['text' => $this->authorUi($user, 'kb_projects'), 'callback_data' => 'projects:0']],
        ];
    }

    private function openHumanSellerSupport(int $user, ?array $callback = null, ?array $originalUpdate = null): void
    {
        $update = $originalUpdate ?? [
            'update_id' => $callback ? -abs((int) crc32((string) $callback['id'])) : random_int(1000000, 999999999),
            'message' => [
                'message_id' => 0,
                'text' => '/support',
                'chat' => ['id' => $user, 'type' => 'private'],
                'date' => time(),
            ],
        ];
        if (isset($update['message'])) {
            $update['message']['text'] = '/support';
        }
        if (! $this->forwardToMainBot($user, $update)) {
            $this->send($user, $this->authorUi($user, 'support_cmd_hint'), []);
        }
    }

    /** Forward a platform-admin action callback to the main bot controller. */
    private function forwardMainBotCallback(int $user, string $data, array $callback, array $originalUpdate): void
    {
        $forward = $originalUpdate;
        $forward['update_id'] = -random_int(1_000_000, 999_999_999);
        $forward['callback_query'] = array_merge($callback, ['data' => $data]);
        $this->forwardToMainBot($user, $forward, $callback);
    }

    /** Reset project-context state and delegate an update to the main bot handler. */
    private function forwardToMainBot(int $user, array $update, ?array $callback = null): bool
    {
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
        $this->select($user, null);
        $this->setAuthorInputState($user, null);
        if ($this->supportHandler === null) {
            $this->answer($callback);

            return false;
        }
        ($this->supportHandler)($update);

        return true;
    }
}
