<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use App\Services\Bot\BotLocale;
use App\Services\Bot\Persistence\StoreDatabase;
use App\Services\Bot\QueueMonitor;
use App\Services\Bot\Telegram\TelegramApi;
use App\Services\Bot\Telegram\TelegramError;
use Closure;
use DateTimeZone;
use PDOStatement;
use Throwable;

final class ProjectsManager
{
    use AnnouncesToAuthors;
    use AuthorAccount;
    use HybridSupport;
    use ManagesProjects;
    use PlatformAdminNotifications;
    use PlatformBilling;
    use PlatformPromoCodes;
    use PlatformTags;
    use PlatformWalletUi;

    public function __construct(
        private readonly StoreDatabase $database,
        private readonly TelegramApi $controller,
        private readonly string $controllerToken,
        private readonly array $admins,
        private readonly string $url,
        private readonly string $key,
        private readonly DateTimeZone $timezone,
        private readonly ?Closure $supportHandler = null,
    ) {}

    private function query(string $sql, array $args = []): PDOStatement
    {
        return $this->database->query($sql, $args);
    }

    public function tick(): void
    {
        $this->deliverAnnouncements();
        $this->supTick();
        RevenueLimitService::releaseExpiredReservations();
        WalletService::processDueRenewals();
        if (! $this->enabled()) {
            return;
        }
        foreach ($this->query('SELECT * FROM bot_projects WHERE enabled = 1 AND bot_id IS NOT NULL AND token IS NOT NULL ORDER BY id')->fetchAll() as $project) {
            try {
                $this->bot($project)->tick();
            } catch (Throwable $exception) {
                error_log("Проект @{$project['username']}: ".$exception->getMessage());
                QueueMonitor::record(
                    'tick',
                    'tick_error',
                    "Проект #{$project['id']}: {$exception->getMessage()}",
                    (int) $project['id'],
                    reference: "project:{$project['id']}",
                );
            }
        }
    }

    public function startSellerSession(int $user, ?string $locale = null): void
    {
        $this->ensureAuthorProfile($user);
        $lang = null;
        if ($locale !== null && BotLocale::supports($locale)) {
            $this->query(
                'UPDATE bot_platform_authors SET lang = ? WHERE user_id = ?',
                [$locale, $user],
            );
            $lang = BotLocale::NAMES[$locale];
        }
        $hint = $lang !== null
            ? $this->authorUi($user, 'lang_selected', ['name' => $lang])
            : $this->authorUi($user, 'menu_hint');
        $this->sendSellerKeyboard($user, $hint);
        $this->list($user, 0);
    }

    private function hasMainCatalog(): bool
    {
        return $this->query('SELECT 1 FROM bot_courses WHERE store_id = 0 AND published = 1 LIMIT 1')->fetchColumn() !== false;
    }

    private function hasChosenMainLanguage(int $user): bool
    {
        return $this->query(
            'SELECT 1 FROM bot_subscribers WHERE store_id = 0 AND user_id = ? AND started_at IS NOT NULL LIMIT 1',
            [$user],
        )->fetchColumn() !== false;
    }

    public function dispatch(array $update): bool
    {
        $message = $update['message'] ?? null;
        $callback = $update['callback_query'] ?? null;
        $chat = $message['chat'] ?? $callback['message']['chat'] ?? [];
        $user = $chat['id'] ?? null;
        if (($chat['type'] ?? null) !== 'private' || ! is_int($user)
            || ($callback && $callback['from']['id'] !== $user)) {
            return false;
        }
        $data = $callback['data'] ?? '';
        $text = trim($message['text'] ?? '');
        $replyAction = $callback === null && isset($message['text']) ? $this->sellerMenuAction($text) : null;
        preg_match('~^(/[a-z_]+)(?:@[a-z0-9_]+)?(?:\s+(.*))?$~isD', $text, $parsed);
        $command = strtolower($parsed[1] ?? '');
        $args = trim($parsed[2] ?? '');

        $platform = $this->platformAdmin($user);
        $authorRow = $this->query('SELECT lang FROM bot_platform_authors WHERE user_id = ?', [$user])->fetch();
        $author = $authorRow !== false;
        $authorLang = $authorRow['lang'] ?? null;
        $selfServiceSeller = ! $platform && ! $author && ! $this->hasMainCatalog() && (
            $replyAction !== null
            || in_array($command, ['/projects', '/connect'], true)
            || $data === 'connect_project'
            || preg_match('/^projects(?::([0-9]{1,6}))?$/D', $data) === 1
            || $this->isAccountCallbackData($data)
            || $this->isBillingCallback($data)
            || $this->isSellerPromoCallback($data)
            || $this->isWalletCallback($data)
            || str_starts_with($data, 'sup_ok:')
            || str_starts_with($data, 'sup_mgr:')
            || ($command === '/start' && $args === '' && $this->hasChosenMainLanguage($user))
        );
        if (! $platform && ! $author && ! $selfServiceSeller && ! $this->isSupportManager($user)) {
            return false;
        }
        if ($author) {
            $this->query('UPDATE bot_platform_authors SET seen_at = ? WHERE user_id = ? AND seen_at IS NULL', [time(), $user]);
        } elseif ($selfServiceSeller) {
            $this->ensureAuthorProfile($user);
        }

        $sender = $message['from'] ?? $callback['from'] ?? [];
        $this->supSender = ($sender['id'] ?? null) === $user ? $sender : [];
        if (($sender['id'] ?? null) === $user && isset($sender['first_name'])) {
            $this->query(
                'INSERT INTO bot_subscribers (store_id, username, user_id) VALUES (0, ?, ?)
                 ON CONFLICT(store_id, user_id) DO UPDATE SET username = excluded.username',
                [$sender['username'] ?? null, $user],
            );
        }

        $previousInputState = $this->authorInputState($user);
        if ($command !== '' || $callback !== null || $replyAction !== null) {
            $this->setAuthorInputState($user, null);
        }

        if ($this->supHandleManager($user, $update, $message, $callback, $data, $command, $replyAction)) {
            return true;
        }

        if ($platform) {
            if ($data === 'platform_admin') {
                $this->answer($callback);
                $this->showPlatformAdminMenu($user);

                return true;
            }
            if (in_array($data, ['admin_main_bot', 'admin_support_inbox', 'admin_payment_systems'], true)) {
                $this->forwardMainBotCallback(
                    $user,
                    match ($data) {
                        'admin_main_bot' => 'admin:0',
                        'admin_support_inbox' => 'support_inbox:0',
                        default => 'ext_cfg',
                    },
                    $callback,
                    $update,
                );

                return true;
            }
            if (in_array($data, ['admin_add_author', 'admin_assign_author'], true)) {
                $this->answer($callback);
                $this->beginPlatformAuthorInput($user, $data === 'admin_assign_author');

                return true;
            }
            if ($callback && $this->handleAdminBillingCallback($user, $data, $callback)) {
                return true;
            }
            if ($callback && $this->handleAdminPromoCallback($user, $data, $callback)) {
                return true;
            }
            if ($callback && $this->handleAdminNotifCallback($user, $data, $callback)) {
                return true;
            }
            if ($callback && $this->handleAdminTagCallback($user, $data, $callback)) {
                return true;
            }
            if ($callback && $this->handleAdminWalletCallback($user, $data, $callback)) {
                return true;
            }
            if ($callback === null && $message && $replyAction === null && $command === '' && isset($message['text']) && ($this->handleAdminBillingInput($user, (string) $previousInputState, $text) || $this->handleAdminPromoInput($user, (string) $previousInputState, $text) || $this->handleAdminTagInput($user, (string) $previousInputState, $text) || $this->handleAdminWalletInput($user, (string) $previousInputState, $text))) {
                return true;
            }
            if (in_array($command, ['/add_author', '/assign_author'], true)) {
                $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
                $this->select($user, null);
                $this->registerAuthor($user, $args, $command === '/assign_author');

                return true;
            }
            if ($command === '/announce' || in_array($data, ['announcements', 'announce_a:selling'], true)) {
                $this->answer($callback);
                $this->announcementMenu($user);

                return true;
            }
            if ($data === 'announce_a:all') {
                $this->answer($callback);
                $this->beginAnnouncement($user, 'all');

                return true;
            }
            if ($data === 'announce_a:any_sub') {
                $this->answer($callback);
                $this->beginAnnouncement($user, 'any_sub');

                return true;
            }
            if ($data === 'announce_pick_plan') {
                $this->answer($callback);
                $this->showAnnouncementPlanPicker($user);

                return true;
            }
            if (preg_match('/^announce_a:plan:([1-9][0-9]{0,17})$/D', $data, $planAnn)) {
                $this->answer($callback);
                $this->beginAnnouncement($user, 'plan:'.$planAnn[1]);

                return true;
            }
            if ($data === 'announce_pick_tag') {
                $this->answer($callback);
                $this->showAnnouncementTagPicker($user);

                return true;
            }
            if (preg_match('/^announce_a:tag_idx:([0-9]{1,5})$/D', $data, $tagAnn)) {
                $this->answer($callback);
                $tags = $this->platformTagsList();
                $pickedTag = $tags[(int) $tagAnn[1]] ?? null;
                if ($pickedTag !== null) {
                    $this->beginAnnouncement($user, 'tag:'.$pickedTag);
                } else {
                    $this->announcementMenu($user);
                }

                return true;
            }
            if (preg_match('/^announce_send:([a-f0-9]{24})$/D', $data, $nonce)) {
                $this->answer($callback);
                $this->confirmAnnouncement($user, $nonce[1]);

                return true;
            }
            if (preg_match('/^announce_info:([1-9][0-9]{0,17})$/D', $data, $announcement)) {
                $this->answer($callback);
                $this->announcementStatus($user, (int) $announcement[1]);

                return true;
            }
            if ($callback === null && $message && $replyAction === null && ($command === '' || $command === '/cancel')) {
                if (in_array($previousInputState, ['add_author', 'assign_author'], true)) {
                    if ($command === '/cancel') {
                        $this->showPlatformAdminMenu($user);
                    } else {
                        $this->setAuthorInputState($user, null);
                        $this->registerAuthor($user, $text, $previousInputState === 'assign_author');
                    }

                    return true;
                }
                if (isset($message['text'])) {
                    $draft = $this->query('SELECT * FROM bot_announcement_drafts WHERE author_id = ?', [$user])->fetch();
                    if ($draft) {
                        if ($command === '/cancel') {
                            $this->announcementMenu($user);
                        } else {
                            $this->previewAnnouncement($user, $draft, $text);
                        }

                        return true;
                    }
                }
            }
        }

        if ($replyAction !== null) {
            $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
            if ($replyAction === 'admin_panel') {
                if (! $platform) {
                    return false;
                }
                $this->showPlatformAdminMenu($user);

                return true;
            }
            if ($replyAction === 'projects') {
                $this->list($user, 0);
            } elseif ($replyAction === 'training') {
                $this->showTraining($user);
            } elseif ($replyAction === 'account') {
                $this->showAccount($user);
            } elseif ($replyAction === 'balance') {
                $this->showWalletHome($user);
            } else {
                $this->openSellerSupport($user, originalUpdate: $update);
            }

            return true;
        }
        if ($callback && $this->supHandleUserCallback($user, $update, $data, $callback)) {
            return true;
        }
        if ($callback && $this->handleBillingCallback($user, $data, $callback)) {
            return true;
        }
        if ($callback && $this->handleSellerPromoCallback($user, $data, $callback)) {
            return true;
        }
        if ($callback && $this->handleWalletCallback($user, $data, $callback)) {
            return true;
        }
        if ($callback && $this->handleAccountCallback($user, $data, $callback)) {
            return true;
        }
        if ($command === '/start' && $args === '' && $authorLang === null) {
            $this->sendWelcomeLanguagePicker($user);

            return true;
        }
        if ($command === '/language') {
            $this->accountLanguageMenu($user);

            return true;
        }
        if ($command === '/projects' || ($command === '/start' && $args === '')
            || preg_match('/^projects(?::([0-9]{1,6}))?$/D', $data, $list)) {
            $this->answer($callback);
            if ($command === '/start' || $command === '/projects') {
                $this->sendSellerKeyboard($user, $this->authorUi($user, 'menu_hint'));
            }
            $this->list($user, (int) ($list[1] ?? 0));

            return true;
        }
        if ($command === '/connect') {
            $this->answer($callback);
            $this->beginBotConnect($user, null);

            return true;
        }
        if ($data === 'connect_project') {
            $this->answer($callback);
            $this->beginProjectCreation($user);

            return true;
        }
        if ($command === '/cancel' && $previousInputState !== null) {
            if ($previousInputState === 'project_name' || $previousInputState === 'bot:0') {
                $this->list($user);

                return true;
            }
            if (preg_match('/^(bot|rename):([1-9][0-9]{0,17})$/D', $previousInputState, $cancelTarget)) {
                $targetId = (int) $cancelTarget[2];
                $project = $this->mayManage($user, $targetId)
                    ? $this->query('SELECT * FROM bot_projects WHERE id = ? AND enabled = 1', [$targetId])->fetch()
                    : false;
                if (! $project) {
                    $this->list($user);
                } elseif ($cancelTarget[1] === 'rename') {
                    $this->projectSettings($user, $project);
                } else {
                    $this->select($user, $targetId);
                    $this->bot($project, true)->updateManaged([
                        'update_id' => $update['update_id'],
                        'callback_query' => ['id' => '0', 'from' => ['id' => $user], 'data' => 'cb_bots', 'message' => ['chat' => ['id' => $user, 'type' => 'private']]],
                    ]);
                }

                return true;
            }
        }
        if ($platform && ($callback || $command === '/start')) {
            $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
        }
        if ($callback === null && $message && $command === '' && $replyAction === null) {
            if ($previousInputState === 'project_name') {
                $this->setAuthorInputState($user, null);
                $this->createNamedProject($user, $text);

                return true;
            }
            if (preg_match('/^rename:([1-9][0-9]{0,17})$/D', (string) $previousInputState, $renameMatch)) {
                $this->setAuthorInputState($user, null);
                $this->renameProject($user, (int) $renameMatch[1], $text);

                return true;
            }
            if ($previousInputState === 'bot:0' || preg_match('/^bot:([1-9][0-9]{0,17})$/D', (string) $previousInputState, $botMatch)) {
                $this->setAuthorInputState($user, null);
                $this->attach($user, $message, isset($botMatch[1]) ? (int) $botMatch[1] : null);

                return true;
            }
            if ($this->supRoutesUserMessage($user, $previousInputState)) {
                return $this->supHandleUserMessage($user, $update, $message);
            }
            if (isset($message['text']) && $this->handleSellerPromoInput($user, (string) $previousInputState, $text)) {
                return true;
            }
            if (isset($message['text']) && $this->handleWalletInput($user, (string) $previousInputState, $text)) {
                return true;
            }
            if (isset($message['text']) && $this->handleAuthorInputState($user, $text)) {
                return true;
            }
        }
        if (! $this->enabled()) {
            return false;
        }
        if (preg_match('/^p([1-9][0-9]{0,17})\|(.+)$/D', $data, $action)) {
            $projectId = (int) $action[1];
            $project = $this->accessibleProject($user, $projectId);
            if (! $project || (isset($project['manager_id']) && ! in_array(explode(':', $action[2], 2)[0],
                ['admin', 'pa', 'stats', 'stats_custom', 'stats_export'], true))) {
                $this->answer($callback);
                $this->list($user);

                return true;
            }
            if ($action[2] === 'project_settings') {
                $this->answer($callback);
                $this->projectSettings($user, $project);

                return true;
            }
            if ($action[2] === 'connect_bot') {
                $this->answer($callback);
                $this->beginBotConnect($user, $project);

                return true;
            }
            if ($action[2] === 'rename_project') {
                $this->answer($callback);
                $this->beginProjectRename($user, $project);

                return true;
            }
            if (in_array($action[2], ['disconnect_bot', 'disconnect_bot_confirm'], true)) {
                $this->answer($callback);
                $this->detachBot($user, $project, $action[2] === 'disconnect_bot_confirm');

                return true;
            }
            if (in_array($action[2], ['disconnect', 'disconnect_confirm'], true)) {
                $this->answer($callback);
                $this->detach($user, $project, $action[2] === 'disconnect_confirm');

                return true;
            }
            $this->select($user, (int) $project['id']);
            $update['callback_query']['data'] = $action[2];
            $this->bot($project, true)->updateManaged($update);

            return true;
        }
        if ($callback || $command === '/start') {
            $this->select($user, null);

            return false;
        }
        if (! $message || isset($message['successful_payment']) || isset($message['refunded_payment'])) {
            return false;
        }
        $id = $this->query('SELECT project_id FROM bot_selections WHERE user_id = ?', [$user])->fetchColumn();
        if ($id === false) {
            return false;
        }

        $project = $this->accessibleProject($user, (int) $id);
        if ($project) {
            $this->bot($project, true)->updateManaged($update);
        } else {
            $this->list($user);
        }

        return true;
    }

    private function answer(?array $callback): void
    {
        if ($callback) {
            try {
                ($this->controller)('answerCallbackQuery', ['callback_query_id' => $callback['id']]);
            } catch (TelegramError $exception) {
                if ($exception->getCode() !== 400) {
                    throw $exception;
                }
            }
        }
    }
}
