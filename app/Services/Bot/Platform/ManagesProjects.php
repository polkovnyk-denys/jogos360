<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use App\Services\Bot\Handlers\CourseBot;
use App\Services\Bot\BotConfig;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Persistence\StoreDatabase;
use App\Services\Bot\Telegram\TelegramApi;
use App\Services\Bot\Telegram\TelegramError;
use Illuminate\Support\Facades\DB;
use RuntimeException;

trait ManagesProjects
{
    private function enabled(): bool
    {
        return BotConfig::https($this->url) && strpbrk($this->url, '?#') === false
            && function_exists('sodium_crypto_secretbox') && preg_match('/^[a-f0-9]{64}$/iD', $this->key);
    }

    private function projectApi(array $project): TelegramApi
    {
        $packed = base64_decode($project['token'], true);
        if ($packed === false || strlen($packed) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('Повреждена запись токена подключённого бота.');
        }
        $nonce = substr($packed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $token = sodium_crypto_secretbox_open(
            substr($packed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, hex2bin($this->key),
        );
        if ($token === false) {
            throw new RuntimeException('Ключ PROJECT_KEY не подходит для подключённого бота.');
        }

        return new TelegramApi($token);
    }

    private function hasConnectedBot(array $project): bool
    {
        return ($project['token'] ?? '') !== '' && $project['bot_id'] !== null;
    }

    private function projectDisplayName(array $project): string
    {
        if (($project['name'] ?? '') !== '') {
            return (string) $project['name'];
        }

        return ($project['username'] ?? '') !== '' ? '@'.$project['username'] : '#'.$project['id'];
    }

    private function projectButtonLabel(array $project): string
    {
        if (($project['name'] ?? '') !== '') {
            return "🗂 {$project['name']}";
        }

        return ($project['username'] ?? '') !== '' ? "🤖 @{$project['username']}" : "🗂 #{$project['id']}";
    }

    public function bot(array $project, bool $managed = false): CourseBot
    {
        $hasBot = $this->hasConnectedBot($project);
        $api = $hasBot ? $this->projectApi($project) : null;
        $owner = $this->query('SELECT user_id FROM bot_project_owners WHERE project_id = ?', [$project['id']])->fetchColumn();
        $admins = $owner === false ? $this->admins : [...$this->admins, (int) $owner];

        if ($managed && isset($project['manager_id'])) {
            $admins[] = $project['manager_id'];
        }

        return new CourseBot(
            StoreDatabase::store((int) $project['id']),
            $api !== null
                ? $api(...)
                : static fn (string $method, array $data = []): mixed => throw new TelegramError('Бот проекта не подключён.', 400),
            $admins,
            '',
            '',
            $this->timezone,
            $managed ? ($this->controller)(...) : null,
            $managed ? (int) $project['id'] : null,
            $managed && $api !== null ? fn (int $user, string $kind, string $file, ?string $fileName = null) => $this->controller->transfer($api, $user, $kind, $file, $fileName) : null,
            supportOwners: $owner === false ? $this->admins : [(int) $owner],
            checkoutConfig: BotConfig::checkout((string) $project['id'], (bool) $project['enabled'] && $hasBot),
            previewTransfer: $managed && $api !== null ? fn (int $user, string $kind, string $file, string $body, array $buttons) => $api->deliverCopy($this->controller, $user, $kind, $file, $body, $buttons) : null,
            adminNotifier: $api !== null ? function (
                int $recipient,
                string $kind,
                ?string $file,
                string $body,
                array $buttons,
                ?array $entities = null,
                ?string $fileName = null,
            ) use ($api): void {
                if ($kind !== 'text' && $file !== null && $file !== '') {
                    try {
                        if ($kind !== 'video_note' && mb_strlen($body) <= 1024) {
                            $api->deliverCopy($this->controller, $recipient, $kind, $file, $body, $buttons, $fileName, $entities);

                            return;
                        }
                        $api->deliverCopy($this->controller, $recipient, $kind, $file, '', [], $fileName);
                    } catch (TelegramError $exception) {
                        if ($exception->getCode() === 403 || str_contains($exception->getMessage(), 'chat not found') || str_contains($exception->getMessage(), 'blocked')) {
                            throw $exception;
                        }
                    }
                }
                ($this->controller)('sendMessage', array_filter([
                    'chat_id' => $recipient,
                    'text' => $body,
                    'entities' => $entities !== null && $entities !== [] ? $entities : null,
                    'link_preview_options' => ['is_disabled' => true],
                    'reply_markup' => $buttons !== [] ? ['inline_keyboard' => $buttons] : null,
                ], static fn (mixed $value): bool => $value !== null));
            } : null,
            projectMeta: [
                'owner_id' => (int) $owner,
                'manager_id' => $project['manager_id'] ?? null,
                'id' => (int) $project['id'],
                'name' => $project['name'] ?? null,
                'bot_id' => $project['bot_id'] !== null ? (int) $project['bot_id'] : null,
                'username' => $project['username'] ?? null,
                'has_bot' => $hasBot,
            ],
            webhookSync: $managed && $api !== null && ($project['route'] ?? '') !== '' && ($project['secret'] ?? '') !== '' ? function () use ($api, $project): void {
                $expectedUrl = $this->url.'?project='.$project['route'];
                $info = $api('getWebhookInfo');
                $currentUrl = (string) ($info['url'] ?? '');
                $allowed = is_array($info['allowed_updates'] ?? null) ? $info['allowed_updates'] : [];
                if ($currentUrl === $expectedUrl && ! in_array('channel_post', $allowed, true)) {
                    $api('setWebhook', ['url' => $expectedUrl, 'secret_token' => $project['secret'], 'allowed_updates' => BotConfig::UPDATES, 'max_connections' => 1]);
                }
            } : null,
            communityApi: ($this->controller)(...),
            communityWebhookSync: $managed && BotConfig::https($this->url) && strpbrk($this->url, '?#') === false ? function (): void {
                $info = ($this->controller)('getWebhookInfo');
                $currentUrl = (string) ($info['url'] ?? '');
                $allowed = is_array($info['allowed_updates'] ?? null) ? $info['allowed_updates'] : [];
                if ($currentUrl === $this->url && ! in_array('channel_post', $allowed, true)) {
                    ($this->controller)('setWebhook', [
                        'url' => $this->url,
                        'secret_token' => BotConfig::webhookSecret(),
                        'allowed_updates' => BotConfig::UPDATES,
                        'max_connections' => 1,
                    ]);
                }
            } : null,
        );
    }

    public function configureWebhook(int $id, bool $delete): void
    {
        $project = $this->query(
            'SELECT * FROM bot_projects WHERE enabled = 1 AND (id = ? OR bot_id = ?) ORDER BY id LIMIT 1',
            [$id, $id],
        )->fetch();
        if (! $project || ! $this->hasConnectedBot($project)) {
            throw new RuntimeException('Активный проект с подключённым ботом не найден.');
        }
        $api = $this->projectApi($project);
        if ($delete) {
            $api('deleteWebhook');

            return;
        }
        $api('setWebhook', [
            'url' => $this->url.'?project='.$project['route'],
            'secret_token' => $project['secret'],
            'allowed_updates' => BotConfig::UPDATES,
            'max_connections' => 1,
        ]);
    }

    public function checkoutProject(string $id): ?array
    {
        if (! $this->enabled() || ! preg_match('/^[1-9][0-9]{0,17}$/D', $id)) {
            return null;
        }

        return $this->query('SELECT * FROM bot_projects WHERE id = ?', [(int) $id])->fetch() ?: null;
    }

    public function webhookProject(string $route, string $secret): ?array
    {
        if (! $this->enabled() || ! preg_match('/^[a-f0-9]{32}$/D', $route)) {
            return null;
        }
        $project = $this->query(
            'SELECT * FROM bot_projects WHERE route = ? AND enabled = 1 AND bot_id IS NOT NULL AND token IS NOT NULL',
            [$route],
        )->fetch();

        return $project && is_string($project['secret']) && hash_equals($project['secret'], $secret) ? $project : null;
    }

    private function select(int $user, ?int $project): void
    {
        if ($project === null) {
            $this->query('DELETE FROM bot_selections WHERE user_id = ?', [$user]);

            return;
        }
        $this->query(
            'INSERT INTO bot_selections VALUES (?, ?) ON CONFLICT(user_id) DO UPDATE SET project_id = excluded.project_id',
            [$user, $project],
        );
    }

    private function send(int $user, string $text, array $rows, bool $boldHeading = true): void
    {
        $payload = [
            'chat_id' => $user,
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => ['inline_keyboard' => $rows],
        ];
        $entities = $boldHeading ? TelegramApi::boldHeadingEntities($text) : [];
        if ($entities !== []) {
            $payload['entities'] = $entities;
        }
        ($this->controller)('sendMessage', $payload);
    }

    private function list(int $user, int $page = 0): void
    {
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
        $buttons = [];
        if (! $this->enabled()) {
            $this->send($user, $this->authorUi($user, 'projects_need_config'), [
                [['text' => $this->authorUi($user, 'btn_home'), 'callback_data' => 'menu']],
            ]);

            return;
        }

        $this->select($user, null);
        $buttons = [];
        $limit = BotConfig::PAGE + 1;
        $projects = $this->query(
            'SELECT p.id, p.name, p.username FROM bot_projects p LEFT JOIN bot_project_owners o ON o.project_id = p.id
             WHERE p.enabled = 1 AND (? = 1 OR o.user_id = ? OR EXISTS (
                 SELECT 1 FROM bot_project_managers m WHERE m.store_id = p.id AND m.user_id = ?
             )) ORDER BY p.id LIMIT ? OFFSET ?',
            [(int) $this->platformAdmin($user), $user, $user, $limit, $page * BotConfig::PAGE],
        )->fetchAll();
        foreach (array_slice($projects, 0, BotConfig::PAGE) as $project) {
            $buttons[] = [['text' => $this->projectButtonLabel($project), 'callback_data' => "p{$project['id']}|admin:0"]];
        }
        $buttons[] = [['text' => $this->authorUi($user, 'btn_add'), 'callback_data' => 'connect_project']];

        $navigation = [];
        if ($page > 0) {
            $navigation[] = ['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'projects:'.($page - 1)];
        }
        if (count($projects) === $limit) {
            $navigation[] = ['text' => $this->authorUi($user, 'btn_next'), 'callback_data' => 'projects:'.($page + 1)];
        }
        if ($navigation) {
            $buttons[] = $navigation;
        }
        $this->send($user, $this->authorUi($user, 'projects_screen'), $buttons);
    }

    private function createStoreId(): int
    {
        $store = DB::table('bot_stores')->where('id', 0);
        if (DB::connection()->getDriverName() === 'sqlite') {
            $store->update(['id' => 0]);
        } else {
            $store->lockForUpdate()->first();
        }
        $id = 1 + (int) DB::table('bot_stores')->max('id');
        DB::table('bot_stores')->insert(['id' => $id]);

        return $id;
    }

    private function validProjectName(string $raw): ?string
    {
        $name = trim($raw);
        if ($name === '' || mb_strlen($name) > 40 || preg_match('/\R/u', $name) === 1) {
            return null;
        }

        return $name;
    }

    private function beginProjectCreation(int $user): void
    {
        if (! $this->enabled()) {
            $this->list($user);

            return;
        }
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
        $this->select($user, null);
        $this->setAuthorInputState($user, 'project_name');
        $this->send($user, $this->authorUi($user, 'project_name_prompt'), [
            [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'projects']],
        ]);
    }

    private function createNamedProject(int $user, string $rawName): void
    {
        $name = $this->validProjectName($rawName);
        if ($name === null) {
            $this->setAuthorInputState($user, 'project_name');
            $this->send($user, $this->authorUi($user, 'project_name_invalid'), [
                [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'projects']],
            ]);

            return;
        }

        $id = $this->database->transaction(function () use ($user, $name): int {
            $id = $this->createStoreId();
            DB::table('bot_projects')->insert([
                'id' => $id,
                'name' => $name,
                'bot_id' => null,
                'username' => null,
                'token' => null,
                'route' => null,
                'secret' => null,
                'enabled' => 1,
            ]);
            $this->query('INSERT OR IGNORE INTO bot_project_owners VALUES (?, ?)', [$id, $user]);
            $this->recordAuthor($user, time(), null, $id);

            return $id;
        });

        $this->select($user, null);
        $this->send($user, $this->authorUi($user, 'project_created', ['name' => $name]), [
            [
                ['text' => $this->authorUi($user, 'btn_connect_bot'), 'callback_data' => "p{$id}|connect_bot"],
                ['text' => $this->authorUi($user, 'btn_admin_cabinet'), 'callback_data' => "p{$id}|admin:0"],
            ],
            [['text' => $this->authorUi($user, 'btn_to_projects'), 'callback_data' => 'projects']],
        ]);
    }

    private function beginProjectRename(int $user, array $project): void
    {
        $id = (int) $project['id'];
        $this->select($user, null);
        $this->query('DELETE FROM bot_admin_sessions WHERE store_id = ? AND user_id = ?', [$id, $user]);
        $this->setAuthorInputState($user, 'rename:'.$id);
        $this->send($user, $this->authorUi($user, 'project_rename_prompt'), [
            [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => "p{$id}|project_settings"]],
        ]);
    }

    /** Render the project settings menu with rename and delete actions. */
    private function projectSettings(int $user, array $project): void
    {
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
        $id = (int) $project['id'];
        $this->select($user, $id);
        $name = $this->projectDisplayName($project);
        $this->send($user, $this->authorUi($user, 'project_settings_screen', ['name' => $name]), [
            [['text' => $this->authorUi($user, 'btn_rename_project'), 'callback_data' => "p{$id}|rename_project"]],
            [['text' => $this->authorUi($user, 'btn_disconnect'), 'callback_data' => "p{$id}|disconnect"]],
            [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => "p{$id}|admin:0"]],
        ]);
    }

    private function renameProject(int $user, int $projectId, string $rawName): void
    {
        $project = $this->mayManage($user, $projectId)
            ? $this->query('SELECT * FROM bot_projects WHERE id = ? AND enabled = 1', [$projectId])->fetch()
            : false;
        if (! $project) {
            $this->list($user);

            return;
        }
        $name = $this->validProjectName($rawName);
        if ($name === null) {
            $this->setAuthorInputState($user, 'rename:'.$projectId);
            $this->send($user, $this->authorUi($user, 'project_name_invalid'), [
                [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => "p{$projectId}|project_settings"]],
            ]);

            return;
        }
        $this->query('UPDATE bot_projects SET name = ? WHERE id = ?', [$name, $projectId]);
        $this->send($user, $this->authorUi($user, 'project_renamed', ['name' => $name]), [
            [['text' => $this->authorUi($user, 'btn_project_settings'), 'callback_data' => "p{$projectId}|project_settings"]],
            [['text' => $this->authorUi($user, 'btn_admin_cabinet'), 'callback_data' => "p{$projectId}|admin:0"]],
            [['text' => $this->authorUi($user, 'btn_to_projects'), 'callback_data' => 'projects']],
        ]);
    }

    private function beginBotConnect(int $user, ?array $project = null): void
    {
        if (! $this->enabled()) {
            $this->list($user);

            return;
        }
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
        $this->select($user, null);
        if ($project !== null) {
            $id = (int) $project['id'];
            $this->query('DELETE FROM bot_admin_sessions WHERE store_id = ? AND user_id = ?', [$id, $user]);
            $this->setAuthorInputState($user, 'bot:'.$id);
            $this->send($user, $this->authorUi($user, 'connect_prompt'), [
                [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => "p{$id}|cb_bots"]],
            ]);

            return;
        }
        $this->setAuthorInputState($user, 'bot:0');
        $this->send($user, $this->authorUi($user, 'connect_prompt'), [
            [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'projects']],
        ]);
    }

    private function attach(int $user, array $message, ?int $targetProjectId = null): void
    {
        $token = trim($message['text'] ?? '');
        $stateKey = 'bot:'.($targetProjectId ?? 0);
        $back = $targetProjectId !== null
            ? [
                [['text' => $this->authorUi($user, 'btn_admin_cabinet'), 'callback_data' => "p{$targetProjectId}|admin:0"]],
                [['text' => $this->authorUi($user, 'btn_to_projects'), 'callback_data' => 'projects']],
            ]
            : [[['text' => $this->authorUi($user, 'btn_to_projects'), 'callback_data' => 'projects']]];

        $target = null;
        if ($targetProjectId !== null) {
            $target = $this->mayManage($user, $targetProjectId)
                ? $this->query('SELECT * FROM bot_projects WHERE id = ? AND enabled = 1', [$targetProjectId])->fetch()
                : false;
            if (! $target) {
                $this->list($user);

                return;
            }
        }

        if (! preg_match('/^([0-9]{1,18}):[A-Za-z0-9_-]{20,}$/D', $token, $matches)) {
            $this->setAuthorInputState($user, $stateKey);
            $this->send($user, $this->authorUi($user, 'connect_invalid_token'), $back);

            return;
        }
        try {
            ($this->controller)('deleteMessage', ['chat_id' => $user, 'message_id' => $message['message_id']]);
        } catch (TelegramError $exception) {
            $this->send($user, $this->authorUi($user, 'connect_delete_failed'), $back);

            return;
        }
        if ($matches[1] === explode(':', $this->controllerToken, 2)[0]) {
            $this->send($user, $this->authorUi($user, 'connect_is_controller'), $back);

            return;
        }

        try {
            $api = new TelegramApi($token);
            $identity = $api('getMe');
            $botId = (int) $identity['id'];
            $username = $identity['username'];

            $conflict = $targetProjectId !== null
                ? $this->query('SELECT * FROM bot_projects WHERE bot_id = ? AND id <> ?', [$botId, $targetProjectId])->fetch()
                : $this->query('SELECT * FROM bot_projects WHERE bot_id = ?', [$botId])->fetch();
            if ($conflict) {
                if (! $this->mayManage($user, (int) $conflict['id'])) {
                    $this->send($user, $this->authorUi($user, 'connect_other_owner'), $back);

                    return;
                }
                if ($targetProjectId !== null) {
                    $this->send($user, $this->authorUi($user, 'connect_bot_busy', ['name' => $this->projectDisplayName($conflict)]), $back);

                    return;
                }
            }

            $existingProject = $target ?? ($conflict ?: $this->query('SELECT * FROM bot_projects WHERE id = ?', [$botId])->fetch());
            if ($existingProject && ! $this->mayManage($user, (int) $existingProject['id'])) {
                $this->send($user, $this->authorUi($user, 'connect_other_owner'), $back);

                return;
            }

            $route = ($existingProject['route'] ?? null) ?: bin2hex(random_bytes(16));
            $secret = ($existingProject['secret'] ?? null) ?: bin2hex(random_bytes(32));
            $url = $this->url.'?project='.$route;

            $existing = $api('getWebhookInfo')['url'] ?? '';
            if ($existing !== '' && $existing !== $url) {
                $this->setAuthorInputState($user, $stateKey);
                $this->send($user, $this->authorUi($user, 'connect_has_webhook'), $back);

                return;
            }

            if ($target !== null && $this->hasConnectedBot($target) && (int) $target['bot_id'] !== $botId) {
                try {
                    $this->detachBotWebhook($target);
                } catch (TelegramError) {
                }
            }

            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $encrypted = base64_encode($nonce.sodium_crypto_secretbox($token, $nonce, hex2bin($this->key)));
            $api('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => BotConfig::UPDATES, 'max_connections' => 1]);

            $projectId = $this->database->transaction(function () use ($targetProjectId, $existingProject, $botId, $username, $encrypted, $route, $secret, $user): int {
                $id = $targetProjectId ?? ($existingProject ? (int) $existingProject['id'] : null);
                if ($id === null) {
                    if (! DB::table('bot_stores')->where('id', $botId)->exists()) {
                        $id = $botId;
                        DB::table('bot_stores')->insert(['id' => $id]);
                    } else {
                        $id = $this->createStoreId();
                    }
                    DB::table('bot_projects')->insert([
                        'id' => $id,
                        'name' => null,
                        'bot_id' => $botId,
                        'username' => $username,
                        'token' => $encrypted,
                        'route' => $route,
                        'secret' => $secret,
                        'enabled' => 1,
                    ]);
                } else {
                    DB::table('bot_projects')->where('id', $id)->update([
                        'bot_id' => $botId,
                        'username' => $username,
                        'token' => $encrypted,
                        'route' => $route,
                        'secret' => $secret,
                        'enabled' => 1,
                    ]);
                }
                if ($this->query('INSERT OR IGNORE INTO bot_project_owners VALUES (?, ?)', [$id, $user])->rowCount()) {
                    $this->recordAuthor($user, time(), null, $id);
                }

                return $id;
            });

            $this->select($user, null);
            $this->send($user, $this->authorUi($user, 'connect_success', ['username' => $username]), [
                [['text' => $this->authorUi($user, 'btn_manage_bot'), 'callback_data' => "p{$projectId}|admin:0"]],
                [['text' => $this->authorUi($user, 'btn_to_projects'), 'callback_data' => 'projects']],
            ]);
        } catch (TelegramError $exception) {
            $this->setAuthorInputState($user, $stateKey);
            $this->send($user, $this->authorUi(
                $user,
                $exception->getCode() === 401 || $exception->getCode() === 404 ? 'connect_bad_token' : 'connect_failed',
            ), $back);
        }
    }

    private function detachBotWebhook(array $project): void
    {
        if (! $this->hasConnectedBot($project)) {
            return;
        }
        $api = $this->projectApi($project);
        $existing = $api('getWebhookInfo')['url'] ?? '';
        if ($existing === $this->url.'?project='.$project['route']) {
            $api('deleteWebhook');
        }
    }

    private function detachBot(int $user, array $project, bool $confirmed): void
    {
        $id = (int) $project['id'];
        if (! $this->hasConnectedBot($project)) {
            $this->bot($project, true)->updateManaged([
                'update_id' => -1,
                'callback_query' => ['id' => '0', 'from' => ['id' => $user], 'data' => 'cb_bots', 'message' => ['chat' => ['id' => $user, 'type' => 'private']]],
            ]);

            return;
        }
        if (! $confirmed) {
            $this->send($user, $this->authorUi($user, 'disconnect_bot_confirm_text', [
                'username' => $project['username'],
                'name' => $this->projectDisplayName($project),
            ]), [
                [['text' => $this->authorUi($user, 'btn_confirm_disconnect'), 'callback_data' => "p{$id}|disconnect_bot_confirm"]],
                [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => "p{$id}|cb_bots"]],
            ]);

            return;
        }

        $username = (string) $project['username'];
        $this->detachBotWebhook($project);
        $this->query(
            'UPDATE bot_projects SET bot_id = NULL, username = NULL, token = NULL, route = NULL, secret = NULL WHERE id = ?',
            [$id],
        );
        $this->send($user, $this->authorUi($user, 'disconnect_bot_done', [
            'username' => $username,
            'name' => $this->projectDisplayName($project),
        ]), [
            [['text' => $this->authorUi($user, 'btn_admin_cabinet'), 'callback_data' => "p{$id}|admin:0"]],
            [['text' => $this->authorUi($user, 'btn_to_projects'), 'callback_data' => 'projects']],
        ]);
    }

    private function detach(int $user, array $project, bool $confirmed): void
    {
        $id = (int) $project['id'];
        $hasBot = $this->hasConnectedBot($project);
        if (! $confirmed) {
            $text = $hasBot
                ? $this->authorUi($user, 'disconnect_confirm_text', ['username' => $project['username']])
                : $this->authorUi($user, 'disconnect_project_confirm_text', ['name' => $this->projectDisplayName($project)]);
            $this->send($user, $text, [
                [['text' => $this->authorUi($user, 'btn_confirm_disconnect'), 'callback_data' => "p{$id}|disconnect_confirm"]],
                [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => "p{$id}|project_settings"]],
            ]);

            return;
        }

        $username = $project['username'] ?? '';
        $this->detachBotWebhook($project);
        $this->query(
            'UPDATE bot_projects SET bot_id = NULL, username = NULL, token = NULL, route = NULL, secret = NULL, enabled = 0 WHERE id = ?',
            [$id],
        );
        $this->query('DELETE FROM bot_selections WHERE project_id = ?', [$id]);
        $done = $hasBot
            ? $this->authorUi($user, 'disconnect_done', ['username' => $username])
            : $this->authorUi($user, 'disconnect_project_done', ['name' => $this->projectDisplayName($project)]);
        $this->send($user, $done, [
            [['text' => $this->authorUi($user, 'btn_to_projects'), 'callback_data' => 'projects']],
        ]);
    }

    private function platformAdmin(int $user): bool
    {
        return in_array($user, $this->admins, true);
    }

    private function accessibleProject(int $user, int $id): ?array
    {
        $full = $this->mayManage($user, $id);
        if (! $full && ! $this->query('SELECT 1 FROM bot_project_managers WHERE store_id = ? AND user_id = ?', [$id, $user])->fetchColumn()) {
            return null;
        }
        $project = $this->query('SELECT * FROM bot_projects WHERE id = ? AND enabled = 1', [$id])->fetch();

        return $project ? $project + ['manager_id' => $full ? null : $user] : null;
    }

    private function mayManage(int $user, int $project): bool
    {
        return $this->platformAdmin($user) || $this->query(
            'SELECT 1 FROM bot_project_owners WHERE project_id = ? AND user_id = ?', [$project, $user],
        )->fetchColumn() !== false;
    }

    /** Render the dedicated platform-admin dashboard with stats and admin actions. */
    private function showPlatformAdminMenu(int $admin): void
    {
        $this->select($admin, null);
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$admin]);
        $authors = (int) $this->query('SELECT COUNT(*) FROM bot_platform_authors')->fetchColumn();
        $projects = (int) $this->query('SELECT COUNT(*) FROM bot_projects WHERE enabled = 1')->fetchColumn();
        $tickets = (int) $this->query('SELECT COUNT(*) FROM bot_support_tickets WHERE store_id = 0 AND closed_at IS NULL')->fetchColumn();

        $buttons = [
            [
                ['text' => $this->authorUi($admin, 'btn_announcements'), 'callback_data' => 'announcements'],
                ['text' => $this->authorUi($admin, 'btn_support_inbox'), 'callback_data' => 'admin_support_inbox'],
            ],
            [
                ['text' => $this->authorUi($admin, 'btn_add_author'), 'callback_data' => 'admin_add_author'],
                ['text' => $this->authorUi($admin, 'btn_assign_author'), 'callback_data' => 'admin_assign_author'],
            ],
            [
                ['text' => $this->authorUi($admin, 'btn_main_bot_studio'), 'callback_data' => 'admin_main_bot'],
                ['text' => $this->authorUi($admin, 'btn_payment_systems'), 'callback_data' => 'admin_payment_systems'],
            ],
            [
                ['text' => $this->authorUi($admin, 'btn_rev_admin_plans'), 'callback_data' => 'admin_plans'],
                ['text' => $this->authorUi($admin, 'btn_pp_admin'), 'callback_data' => 'admin_promos'],
            ],
            [
                ['text' => $this->authorUi($admin, 'btn_admin_notifs'), 'callback_data' => 'admin_notifs'],
                ['text' => $this->authorUi($admin, 'btn_ptag_admin'), 'callback_data' => 'admin_tags'],
            ],
        ];

        $this->send($admin, $this->authorUi($admin, 'platform_admin_screen', [
            'authors' => $authors,
            'projects' => $projects,
            'tickets' => $tickets,
        ]), $buttons);
    }

    /** Prompt the platform admin for an author ID or @bot + ID assignment. */
    private function beginPlatformAuthorInput(int $admin, bool $assign): void
    {
        $this->select($admin, null);
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$admin]);
        $this->setAuthorInputState($admin, $assign ? 'assign_author' : 'add_author');
        $this->send(
            $admin,
            $this->authorUi($admin, $assign ? 'assign_author_prompt' : 'add_author_prompt'),
            [[['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'platform_admin']]],
        );
    }

    private function registerAuthor(int $admin, string $args, bool $assign): void
    {
        $back = [[['text' => $this->authorUi($admin, 'btn_to_admin'), 'callback_data' => 'platform_admin']]];
        if ($assign && ! preg_match('/^@([A-Za-z0-9_]{4,32})\s+([1-9][0-9]{0,17})$/D', $args, $match)) {
            $this->send($admin, $this->authorUi($admin, 'assign_author_usage'), $back);

            return;
        }
        $id = $assign ? $match[2] : $args;
        if (! preg_match('/^[1-9][0-9]{0,17}$/D', $id)) {
            $this->send($admin, $this->authorUi($admin, 'add_author_usage'), $back);

            return;
        }

        $project = $assign ? $this->query('SELECT id FROM bot_projects WHERE LOWER(username) = LOWER(?)', [$match[1]])->fetchColumn() : false;
        if ($assign && $project === false) {
            $this->send($admin, $this->authorUi($admin, 'project_not_found'), $back);

            return;
        }
        $this->database->transaction(function () use ($admin, $id, $project): void {
            $this->recordAuthor((int) $id, null, $admin, $project === false ? null : (int) $project);
            if ($project !== false) {
                $this->query(
                    'INSERT INTO bot_project_owners VALUES (?, ?) ON CONFLICT(project_id) DO UPDATE SET user_id = excluded.user_id',
                    [(int) $project, (int) $id],
                );
                $this->query('DELETE FROM bot_project_managers WHERE store_id = ?', [(int) $project]);
                $this->query('DELETE FROM bot_admin_sessions WHERE store_id = ?', [(int) $project]);
                $this->query('DELETE FROM bot_selections WHERE project_id = ? AND user_id <> ?', [(int) $project, (int) $id]);
            }
        });
        $this->send($admin, $this->authorUi($admin, 'author_added', ['id' => $id]), [
            [['text' => $this->authorUi($admin, 'btn_announcements'), 'callback_data' => 'announcements']],
            ...$back,
        ]);
    }

    private function recordAuthor(int $user, ?int $seenAt, ?int $admin, ?int $project): void
    {
        $added = DB::table('bot_platform_authors')->insertOrIgnore(['user_id' => $user, 'seen_at' => $seenAt]);
        if ($added) {
            ServiceNotifications::sellerRegistered($user, $admin, $project);
        } elseif ($seenAt !== null) {
            DB::table('bot_platform_authors')->where('user_id', $user)->whereNull('seen_at')->update(['seen_at' => $seenAt]);
        }
    }
}
