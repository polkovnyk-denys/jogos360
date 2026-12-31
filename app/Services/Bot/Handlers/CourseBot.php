<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Persistence\StoreDatabase;
use App\Services\Bot\Platform\PlanFeatures;
use App\Services\Bot\Platform\RevenueLimitService;
use App\Services\Bot\Telegram\TelegramApi;
use App\Services\Bot\Telegram\TelegramError;
use Closure;
use DateTimeZone;
use PDOStatement;

final class CourseBot
{
    use BotForms;
    use BotMessages;
    use ChatBotAdministration;
    use CheckoutAdministration;
    use CourseAdministration;
    use CourseAutomation;
    use CustomerCourses;
    use GiftsAndDonations;
    use LearnerAccount;
    use OrderEmail;
    use ProductAdministration;
    use ProductNotifications;
    use ProductStorefront;
    use ProductTariffs;
    use ProjectAdministration;
    use ProjectCustomers;
    use ProjectStatistics;
    use PromoAdministration;
    use SupportDesk;
    use TelegramCommunities;
    use TelegramStars;
    use TelegramTraffic;
    use WebCheckout;

    private ?string $callbackQueryId = null;

    private ?array $callbackMessage = null;

    private bool $callbackAnswered = false;

    private bool $targetBuyerBot = false;

    private ?int $vanishingUser = null;

    private ?int $vanishingCallbackMsgId = null;

    private bool $vanishingAfterUserMessage = false;

    private bool $vanishingAnchor = false;

    private ?CheckoutService $checkout;

    private ?array $actorProfile = null;

    public function __construct(
        private readonly StoreDatabase $database,
        private readonly Closure $api,
        private readonly array $admins,
        private readonly string $support,
        private readonly string $terms,
        private readonly DateTimeZone $timezone,
        private readonly ?Closure $control = null,
        private readonly ?int $project = null,
        private readonly ?Closure $transfer = null,
        private readonly bool $allowProjects = false,
        private readonly ?array $supportOwners = null,
        ?array $checkoutConfig = null,
        private readonly ?Closure $sellerOnboarding = null,
        private readonly ?array $projectMeta = null,
        private readonly ?Closure $previewTransfer = null,
        private readonly ?Closure $adminNotifier = null,
        private readonly ?Closure $webhookSync = null,
        private readonly ?Closure $communityApi = null,
        private ?string $communityBot = null,
        private readonly ?Closure $joinRequestResolver = null,
        private readonly ?Closure $communityWebhookSync = null,
    ) {
        $this->checkout = $checkoutConfig ? new CheckoutService($this->database, ...$checkoutConfig) : null;
    }

    private function hasBot(): bool
    {
        return $this->project === null || (bool) ($this->projectMeta['has_bot'] ?? false);
    }

    private function communityApi(): Closure
    {
        return $this->communityApi ?? $this->control ?? $this->api;
    }

    private function hasCommunityBot(): bool
    {
        return $this->communityApi !== null || $this->control !== null || $this->hasBot();
    }

    private function communityBotUsername(): string
    {
        if ($this->communityBot !== null && $this->communityBot !== '') {
            return $this->communityBot;
        }
        try {
            $username = ltrim((string) (($this->communityApi())('getMe')['username'] ?? ''), '@');
            if ($username !== '') {
                $this->communityBot = $username;
            }

            return $username;
        } catch (TelegramError) {
            return '';
        }
    }

    private function isPlatformSellerOrAdmin(int $user): bool
    {
        return in_array($user, $this->admins, true)
            || $this->row('SELECT 1 FROM bot_platform_authors WHERE user_id = ? LIMIT 1', [$user]) !== null;
    }

    private function projectTitle(): string
    {
        if (($this->projectMeta['name'] ?? '') !== '') {
            return (string) $this->projectMeta['name'];
        }
        if (($this->projectMeta['username'] ?? '') !== '') {
            return '@'.$this->projectMeta['username'];
        }

        return '#'.($this->projectMeta['id'] ?? $this->project ?? 0);
    }

    private function botUsername(): string
    {
        if ($this->project !== null) {
            return (string) ($this->projectMeta['username'] ?? '');
        }
        try {
            return (string) (($this->api)('getMe')['username'] ?? '');
        } catch (TelegramError) {
            return '';
        }
    }

    private function canManageInChat(int $user): bool
    {
        return in_array($user, $this->admins, true) && ($this->control !== null || $this->projectMeta === null);
    }

    private function sendBotRequired(int $user, string $backAction): void
    {
        $this->saveSession($user, null);
        $this->send($user, $this->adminUi($user, 'bot_required_for_action'), [
            [$this->button($this->adminUi($user, 'btn_connect_bot'), 'connect_bot')],
            [$this->button($this->adminUi($user, 'btn_back'), $backAction)],
        ]);
    }

    private function sendPreviewMaterial(int $user, string $kind, string $file, string $body, array $buttons = []): void
    {
        if ($this->control !== null && $this->previewTransfer !== null) {
            try {
                ($this->previewTransfer)($user, $kind, $file, $body, $buttons);

                return;
            } catch (TelegramError $exception) {
                error_log('Предпросмотр медиа: '.$exception->getMessage());
            }
        }
        $this->sendMaterial($user, $kind, $file, $body, $buttons, protected: false);
    }

    private function asBuyerBot(Closure $work): void
    {
        $previous = $this->targetBuyerBot;
        $this->targetBuyerBot = true;
        try {
            $work();
        } finally {
            $this->targetBuyerBot = $previous;
        }
    }

    private function manualPaymentRecipients(): array
    {
        return array_values(array_unique($this->supportOwners ?? $this->admins));
    }

    private function notifySellerChat(
        int $recipient,
        string $kind,
        ?string $file,
        string $body,
        array $buttons,
        ?array $entities = null,
        ?string $fileName = null,
    ): void {
        if ($this->adminNotifier !== null) {
            ($this->adminNotifier)($recipient, $kind, $file, $body, $buttons, $entities, $fileName);

            return;
        }
        $target = $this->control ?? $this->api;
        if ($kind !== 'text' && $file !== null && $file !== '' && $kind !== 'video_note' && mb_strlen($body) <= 1024) {
            $params = ['chat_id' => $recipient, $kind => $file, 'caption' => $body];
            if ($entities !== null && $entities !== []) {
                $params['caption_entities'] = $entities;
            }
            if ($buttons !== []) {
                $params['reply_markup'] = ['inline_keyboard' => $buttons];
            }
            $target('send'.str_replace('_', '', ucwords($kind, '_')), $params);

            return;
        }
        if ($kind !== 'text' && $file !== null && $file !== '') {
            $target('send'.str_replace('_', '', ucwords($kind, '_')), ['chat_id' => $recipient, $kind => $file]);
        }
        $target('sendMessage', array_filter([
            'chat_id' => $recipient,
            'text' => $body,
            'entities' => $entities !== null && $entities !== [] ? $entities : null,
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => $buttons !== [] ? ['inline_keyboard' => $buttons] : null,
        ], static fn (mixed $value): bool => $value !== null));
    }

    private function query(string $sql, array $params = []): PDOStatement
    {
        return $this->database->query($sql, $params);
    }

    private function transaction(Closure $work): mixed
    {
        return $this->database->transaction($work);
    }

    private function row(string $sql, array $params = []): ?array
    {
        return $this->query($sql, $params)->fetch() ?: null;
    }

    private function adminLocale(int $user): string
    {
        $row = $this->row('SELECT lang FROM bot_platform_authors WHERE user_id = ?', [$user]);

        return BotLocale::resolve($row['lang'] ?? null);
    }

    private function adminUi(int $user, string $key, array $replace = []): string
    {
        return BotLocale::adminText($this->adminLocale($user), $key, $replace);
    }

    public function update(array $update): void
    {
        $id = $update['update_id'] ?? null;
        if (! is_int($id) || $this->row('SELECT id FROM {{read:processed_updates}} WHERE id = ?', [$id])) {
            return;
        }

        $from = $update['message']['from'] ?? $update['callback_query']['from'] ?? $update['message']['chat'] ?? null;
        $this->actorProfile = is_array($from) ? [
            'username' => is_string($from['username'] ?? null) ? mb_substr($from['username'], 0, 64) : null,
            'first_name' => is_string($from['first_name'] ?? null) ? mb_substr($from['first_name'], 0, 128) : null,
        ] : null;

        $isCallback = isset($update['callback_query']);
        $isPrivateMessage = ! $isCallback && ($update['message']['chat']['type'] ?? null) === 'private';
        $actorChatId = $isCallback
            ? ($update['callback_query']['message']['chat']['id'] ?? null)
            : ($isPrivateMessage ? ($update['message']['chat']['id'] ?? null) : null);
        $this->vanishingUser = ($this->control === null && is_int($actorChatId) && $this->vanishingModeEnabled() && ! $this->canManageInChat($actorChatId))
            ? $actorChatId
            : null;
        $this->vanishingCallbackMsgId = ($this->vanishingUser !== null && $isCallback && is_int($update['callback_query']['message']['message_id'] ?? null))
            ? $update['callback_query']['message']['message_id']
            : null;
        $this->vanishingAfterUserMessage = $this->vanishingUser !== null && $isPrivateMessage;
        $this->vanishingAnchor = false;

        try {
            if (isset($update['pre_checkout_query'])) {
                $this->checkout($update['pre_checkout_query']);
            } elseif (isset($update['chat_join_request'])) {
                $this->joinRequest($update['chat_join_request']);
            } elseif (isset($update['callback_query'])) {
                $this->callback($update['callback_query']);
            } elseif (($update['message']['chat']['type'] ?? null) === 'private') {
                $this->message($update['message'], $id);
            } elseif (in_array($update['message']['chat']['type'] ?? null, ['group', 'supergroup', 'channel'], true)) {
                $this->deleteCommunityNotice($update['message']);
                $this->handleCommunityGetIdCommand($update['message']);
            } elseif (is_array($update['channel_post'] ?? null)) {
                $this->handleCommunityGetIdCommand($update['channel_post']);
            }
        } catch (TelegramError $exception) {
            if (! in_array($exception->getCode(), [400, 403], true)) {
                throw $exception;
            }
            error_log($exception->getMessage());
        } finally {
            $this->actorProfile = null;
            $this->vanishingUser = null;
            $this->vanishingCallbackMsgId = null;
            $this->vanishingAfterUserMessage = false;
            $this->vanishingAnchor = false;
        }

        $this->query('INSERT OR IGNORE INTO bot_processed_updates (store_id, id, received_at) VALUES ({{store}}, ?, ?)', [$id, time()]);
    }

    public function updateManaged(array $update): void
    {
        $update['update_id'] = -$update['update_id'] - 1;
        if (isset($update['callback_query'])) {
            $action = explode(':', $update['callback_query']['data'], 2)[0];
            if (! in_array($action, [
                'admin', 'courses', 'products', 'new_product', 'admin_product', 'prod_email', 'prod_toggle', 'prod_media_add',
                'prod_media_del', 'prod_desc_add', 'prod_desc_del', 'prod_rename', 'prod_preview', 'prod_delete',
                'prod_delete_yes', 'prod_resources', 'prod_res_new', 'prod_res_quick', 'prod_res_community', 'check_community', 'prod_res_link', 'prod_res_toggle',
                'prod_tariffs', 'prod_tariff_new',
                'prod_tariff_kind', 'prod_tariff_cur', 'prod_tariff_days', 'prod_tariff', 'tariff_edit', 'tariff_cur',
                'tariff_cur_set', 'tariff_folder', 'tariff_folder_set', 'tariff_vis', 'tariff_vis_set', 'tariff_vis_tag', 'tariff_toggle', 'tariff_ext', 'tariff_ext_set',
                'tariff_orders', 'tariff_del', 'tariff_del_yes', 'tariff_res', 'tariff_res_toggle', 'tariff_res_all',
                'tariff_pay', 'tariff_pay_toggle',
                'prod_folder_new', 'prod_folder_rename', 'prod_folder_del',
                'prod_notify', 'prod_notify_card', 'prod_notify_edit', 'prod_notify_del_media', 'prod_notify_days',
                'prod_notify_toggle', 'prod_notify_preview', 'prod_notify_del', 'prod_notify_new', 'prod_notify_type',
                'new_course', 'admin_course', 'rename_course', 'desc_course', 'del_course', 'del_course_yes',
                'new_lesson', 'edit_lessons', 'edit_lesson',
                'sales', 'refund_info', 'refund_confirm',
                'settings', 'welcome_setting', 'automation', 'new_rule', 'rule_info', 'rule_on', 'rule_off', 'rule_del', 'rule_del_yes', 'rule_event', 'rule_step',
                'broadcast', 'broadcast_scope', 'broadcast_lang', 'broadcast_tag', 'broadcast_course', 'broadcast_tariff', 'broadcast_media', 'broadcast_btn', 'broadcast_form', 'broadcast_send', 'broadcast_info', 'broadcast_stop',
                'support_team', 'support_add', 'support_remove',
                'ext_cfg', 'ps_list', 'ps_add', 'ps_cat', 'ps_create', 'ps_view', 'ps_rename', 'ps_stars_rate', 'ps_stars_rate_reset', 'ps_details', 'ps_token', 'ps_keys', 'ps_media_add', 'ps_media_del', 'ps_preview', 'ps_cur_new',
                'ps_cur_del', 'ps_cur_del_pick', 'ps_cur_add', 'ps_cur_add_pick', 'ps_del', 'ps_del_yes',
                'manual_order', 'manual_ok', 'manual_no', 'crypto_order', 'coinpayments_order', 'cryptomus_order', 'stripe_order', 'wayforpay_order', 'paypal_order', 'freedompay_kz_order', 'freedompay_kg_order', 'freedompay_uz_order', 'yoomoney_order', 'robokassa_kz_order',
                'ext_orders', 'ext_order', 'ext_revoke', 'ext_confirm', 'ext_manual_ok', 'ext_manual_no', 'ext_manual_paid', 'ext_manual_reject',
                'cb_menu', 'cb_bots', 'cb_lang', 'cb_lang_set', 'cb_lang_ask', 'cb_tz', 'cb_tz_set', 'cb_tz_input',
                'cb_msgs', 'cb_msg_slot', 'cb_msg_edit', 'cb_msg_reset', 'cb_msg_del_media', 'cb_msg_preview', 'cb_msg_toggle',
                'cb_msg_delay', 'cb_msg_delay_set', 'cb_msg_required',
                'cb_utm', 'cb_utm_new', 'cb_utm_target', 'cb_utm_info', 'cb_utm_del',
                'cb_forms', 'cb_form_new', 'cb_form_info', 'cb_form_media', 'cb_form_del_media', 'cb_form_preview', 'cb_form_q_text', 'cb_form_q_choice', 'cb_form_stats', 'cb_form_export', 'cb_form_toggle', 'cb_form_del',
                'cb_ref', 'cb_protect', 'cb_protect_toggle', 'cb_sub', 'cb_sub_toggle', 'cb_sub_add', 'cb_sub_res', 'cb_sub_pick', 'cb_sub_del',
                'cb_gift', 'cb_gift_toggle', 'cb_donate', 'cb_donate_toggle', 'cb_donate_amounts', 'cb_donate_cur', 'cb_donate_cur_set', 'cb_donate_ps', 'cb_donate_ps_toggle', 'cb_donate_msg', 'cb_donate_msg_text', 'cb_donate_msg_reset', 'cb_donate_msg_media', 'cb_donate_msg_del_media', 'cb_donate_msg_preview',
                'cb_promo', 'cb_promo_new', 'cb_promo_target', 'cb_promo_tariffs', 'cb_promo_tariff_toggle', 'cb_promo_tariffs_all', 'cb_promo_info', 'cb_promo_toggle', 'cb_promo_del',
                'cb_display', 'cb_display_set',
                'pa', 'stats', 'stats_custom', 'stats_export',
            ], true)) {
                return;
            }
        }
        if (isset($update['message']) && trim($update['message']['text'] ?? '') === '/cancel') {
            $update['message']['text'] = '/admin';
        }
        $this->update($update);
    }

    private function buyerScreen(int $user): ?array
    {
        $raw = $this->setting("buyer_screen_{$user}");
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_int($decoded['id'] ?? null)) {
            return null;
        }

        return ['id' => $decoded['id'], 'media' => (bool) ($decoded['media'] ?? false)];
    }

    private function saveBuyerScreen(int $user, int $messageId, bool $media): void
    {
        $this->setSetting("buyer_screen_{$user}", json_encode(['id' => $messageId, 'media' => $media], JSON_THROW_ON_ERROR));
    }

    private function deleteTelegramMessage(int $user, int $messageId): void
    {
        try {
            ($this->control ?? $this->api)('deleteMessage', ['chat_id' => $user, 'message_id' => $messageId]);
        } catch (TelegramError $exception) {
            if (! in_array($exception->getCode(), [400, 403], true)) {
                throw $exception;
            }
        }
    }

    private function clearBuyerScreen(int $user): void
    {
        $screen = $this->buyerScreen($user);
        if ($screen === null) {
            return;
        }
        $this->query('DELETE FROM bot_bot_settings WHERE {{store}} = store_id AND name = ?', ["buyer_screen_{$user}"]);
        $this->deleteTelegramMessage($user, $screen['id']);
    }

    private function shouldVanishFor(int $user): bool
    {
        return $this->control === null && ! $this->targetBuyerBot && $this->vanishingUser === $user && ! $this->vanishingAnchor;
    }

    private function withVanishingAnchor(Closure $work): void
    {
        $previous = $this->vanishingAnchor;
        $this->vanishingAnchor = true;
        try {
            $work();
        } finally {
            $this->vanishingAnchor = $previous;
        }
    }

    private function sendOrReplace(int $user, string $method, array $data, bool $isMedia): void
    {
        $api = ($this->targetBuyerBot || $this->control === null) ? $this->api : $this->control;
        if (! $this->shouldVanishFor($user)) {
            $api($method, $data);

            return;
        }

        $screen = $this->buyerScreen($user);
        $canEditInPlace = ! $this->vanishingAfterUserMessage
            && ! $isMedia
            && $screen !== null
            && ! $screen['media']
            && ($this->vanishingCallbackMsgId === null || $this->vanishingCallbackMsgId === $screen['id']);

        if ($canEditInPlace) {
            $edit = [
                'chat_id' => $user,
                'message_id' => $screen['id'],
                'text' => $data['text'],
                'link_preview_options' => $data['link_preview_options'] ?? ['is_disabled' => true],
                'reply_markup' => $data['reply_markup'] ?? ['inline_keyboard' => []],
            ];
            if (isset($data['entities'])) {
                $edit['entities'] = $data['entities'];
            }
            try {
                ($this->control ?? $this->api)('editMessageText', $edit);

                return;
            } catch (TelegramError $exception) {
                if (str_contains($exception->getMessage(), 'message is not modified')) {
                    return;
                }
                if (! in_array($exception->getCode(), [400, 403], true)) {
                    throw $exception;
                }
            }
        }

        $result = ($this->control ?? $this->api)($method, $data);
        $newId = is_array($result) && is_int($result['message_id'] ?? null) ? $result['message_id'] : null;
        if ($screen !== null && $screen['id'] !== $newId) {
            $this->deleteTelegramMessage($user, $screen['id']);
        }
        if ($newId !== null) {
            $this->saveBuyerScreen($user, $newId, $isMedia);
        } elseif ($screen !== null) {
            $this->query('DELETE FROM bot_bot_settings WHERE {{store}} = store_id AND name = ?', ["buyer_screen_{$user}"]);
        }
        $this->vanishingAfterUserMessage = false;
    }

    private function send(int $user, string $text, array $buttons = [], bool $protected = false, bool $boldHeading = true, ?array $entities = null): void
    {
        $data = ['chat_id' => $user, 'text' => $text, 'link_preview_options' => ['is_disabled' => true]];
        $resolvedEntities = $entities ?? ($boldHeading ? TelegramApi::boldHeadingEntities($text) : []);
        if ($resolvedEntities !== []) {
            $data['entities'] = $resolvedEntities;
        }
        if ($buttons !== []) {
            $data['reply_markup'] = ['inline_keyboard' => $buttons];
        }
        if ($protected && $this->protectContentEnabled()) {
            $data['protect_content'] = true;
        }
        $this->sendOrReplace($user, 'sendMessage', $data, isMedia: false);
    }

    /** Send an in-memory text document directly into the active admin or user chat. */
    private function sendDocumentBytes(
        int $user,
        string $fileName,
        string $contents,
        string $caption = '',
        string $mime = 'text/plain; charset=UTF-8',
    ): void {
        $payload = [
            'chat_id' => $user,
            '_file' => ['field' => 'document', 'bytes' => $contents, 'name' => $fileName, 'mime' => $mime],
        ];
        if ($caption !== '') {
            $payload['caption'] = mb_strimwidth($caption, 0, 1020, '…', 'UTF-8');
        }
        ($this->control ?? $this->api)('sendDocument', $payload);
    }

    private function button(string $text, string $action, ?string $style = null): array
    {
        if ($this->project !== null && ! $this->targetBuyerBot) {
            $action = $action === 'menu' ? 'projects' : "p{$this->project}|{$action}";
        }
        $button = ['text' => $text, 'callback_data' => $action];
        if (in_array($style, ['primary', 'success', 'danger'], true)) {
            $button['style'] = $style;
        }

        return $button;
    }

    private function message(array $message, int $updateId): void
    {
        $user = $message['chat']['id'];
        $direct = $this->control === null;
        if ($direct && $this->canHandleTickets($user)) {
            $this->query('INSERT OR IGNORE INTO bot_support_contacts (store_id, user_id) VALUES ({{store}}, ?)', [$user]);
        }
        if (isset($message['successful_payment'])) {
            $this->payment($user, $message['successful_payment'], (int) $message['date'], false);

            return;
        }
        if (isset($message['refunded_payment'])) {
            $this->payment($user, $message['refunded_payment'], (int) $message['date'], true);

            return;
        }

        if ($direct && $this->customerBlocked($user)) {
            return;
        }
        $text = trim($message['text'] ?? '');
        $admin = $this->canManageInChat($user);
        if (preg_match('~^/([a-z_]+)(?:@[a-z0-9_]+)?(?:\s+(.*))?$~isD', $text, $command)) {
            $argument = trim($command[2] ?? '');
            if ($direct && in_array(strtolower($command[1]), [
                'start', 'language', 'catalog', 'mycourses', 'support', 'paysupport', 'terms', 'id', 'cancel', 'admin', 'tickets',
            ], true)) {
                $this->query('DELETE FROM bot_support_composers WHERE {{store}} = store_id AND user_id = ?', [$user]);
            }
            if ($direct) {
                $this->clearSubscriberState($user);
            }
            switch (strtolower($command[1])) {
                case 'start':
                    if ($direct && $this->projectMeta !== null && ! str_starts_with($argument, 'preview_')) {
                        $this->recordTelegramStart($updateId, $user, (int) ($message['date'] ?? time()));
                    }
                    $this->start($user, $argument);

                    return;
                case 'language':
                    $this->languageMenu($user);

                    return;
                case 'catalog':
                    $this->catalog($user, false, 0);

                    return;
                case 'mycourses':
                    $this->allowProjects ? $this->catalog($user, true, 0) : $this->mySubscriptions($user, 0);

                    return;
                case 'support':
                case 'paysupport':
                    $this->support($user);

                    return;
                case 'tickets':
                    if ($direct && $this->canHandleTickets($user)) {
                        $this->supportList($user, 'open', 0);
                    } else {
                        $this->support($user);
                    }

                    return;
                case 'terms':
                    $this->terms($user);

                    return;
                case 'id':
                    $this->send($user, $this->ui($user, 'telegram_id', ['id' => $user]));

                    return;
                case 'menu':
                    $this->sendLearnerKeyboard($user);
                    $this->menu($user);

                    return;
                case 'cancel':
                    $this->menu($user);

                    return;
                case 'admin':
                    if ($admin) {
                        $this->saveSession($user, null);
                        $this->adminList($user);
                    } elseif (in_array($user, $this->admins, true) && $this->projectMeta !== null) {
                        $this->send($user, $this->adminUi($user, 'manage_in_controller_bot', ['bot' => 'jogos360bot']), [
                            [['text' => $this->adminUi($user, 'btn_go_to_bot', ['username' => 'jogos360bot']), 'url' => 'https://t.me/jogos360bot']],
                        ]);
                    } else {
                        $this->send($user, $this->ui($user, 'creators_only'));
                    }

                    return;
            }
        }

        if ($direct && $this->matchLearnerReplyButton($user, $text)) {
            return;
        }

        if ($direct && ($composer = $this->row('SELECT * FROM {{read:support_composers}} WHERE user_id = ?', [$user]))) {
            $this->submitSupportMessage($user, $composer, $message, $updateId);

            return;
        }

        if ($direct && $this->submitOrderEmail($user, $text)) {
            return;
        }
        if ($admin && ($session = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]))) {
            $session = json_decode($session['data'], true, flags: JSON_THROW_ON_ERROR);
            if (isset($this->projectMeta['manager_id']) && ! in_array($session['type'] ?? '', ['pa', 'stats_custom'], true)) {
                $this->adminList($user);

                return;
            }
            $content = null;
            if (($session['type'] === 'lesson' && $session['step'] === 'content')
                || ($session['type'] === 'broadcast' && in_array($session['step'] ?? '', ['text', 'media'], true))
                || in_array($session['type'], ['custom_msg', 'prod_media', 'prod_notify_msg', 'ps_media', 'form_media', 'donate_msg_media'], true)) {
                $content = $this->lessonContent($message);
                if ($content && $content[1] !== null) {
                    if ($this->control !== null && ! $this->hasBot()) {
                        $this->send($user, $this->adminUi($user, 'bot_required_for_media'), [
                            [$this->button($this->adminUi($user, 'btn_connect_bot'), 'connect_bot')],
                            [$this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')],
                        ]);

                        return;
                    }
                    if ($this->transfer !== null) {
                        $fileName = is_string($message[$content[0]]['file_name'] ?? null)
                            ? basename($message[$content[0]]['file_name'])
                            : null;
                        try {
                            $content[1] = ($this->transfer)($user, $content[0], $content[1], $fileName);
                        } catch (TelegramError $exception) {
                            $this->send($user, 'Не удалось перенести файл. Откройте бота проекта, нажмите «Старт» и повторите отправку (до 20 МБ).');

                            return;
                        }
                    }
                }
            }
            $this->transaction(function () use ($user, $message, $session, $updateId, $content): void {
                $this->adminInput($user, $message, $session, $content);
                $this->query('INSERT INTO bot_processed_updates (store_id, id, received_at) VALUES ({{store}}, ?, ?)', [$updateId, time()]);
            });

            return;
        }
        if ($direct && $this->submitManualReceipt($user, $message, $updateId)) {
            return;
        }
        if ($direct && ($this->submitBuyerPromo($user, $text) || $this->submitCustomStarsDonate($user, $text) || $this->submitFormText($user, $text) || $this->submitLearnerAccountInput($user, $text))) {
            return;
        }

        if ($this->control !== null) {
            $this->adminList($user);

            return;
        }
        $this->menu($user);
    }

    private function callback(array $callback): void
    {
        $this->callbackQueryId = $callback['id'] ?? null;
        $this->callbackMessage = is_array($callback['message'] ?? null) ? $callback['message'] : null;
        $this->callbackAnswered = false;
        try {
            $chat = $callback['message']['chat'] ?? [];
            $user = $callback['from']['id'];
            if (($chat['type'] ?? null) !== 'private' || ($chat['id'] ?? null) !== $user) {
                return;
            }
            [$action, $argument] = array_pad(explode(':', $callback['data'] ?? '', 2), 2, '');
            if ($this->control === null && $this->customerBlocked($user)) {
                return;
            }
            $id = ctype_digit($argument) && strlen($argument) <= 18 ? (int) $argument : 0;
            $page = min($id, 1_000_000);
            if ($this->control === null) {
                $this->query('DELETE FROM bot_support_composers WHERE {{store}} = store_id AND user_id = ?', [$user]);
            }

            if ($this->control === null && ! in_array($action, ['form_ans', 'invoice_skip', 'email_skip'], true)) {
                $this->clearSubscriberState($user);
            }

            match ($action) {
                'menu' => $this->menu($user),
                'cancel_form' => $this->menu($user),
                'form_ans' => $this->submitFormChoice($user, $argument),
                'check_sub' => $this->checkSubscription($user),
                'catalog' => $this->catalog($user, false, $page),
                'product' => $this->product($user, $id),
                'prod_folder' => $this->productFolder($user, $argument),
                'tariff' => $this->customerTariff($user, $argument),
                'buy_tariff' => $this->tariffPurchaseTerms($user, $argument),
                'buy_web', 'gift_web' => $this->beginWebTariffCheckout($user, $argument, $action === 'gift_web'),
                'buy_manual' => $this->beginManualTariffCheckout($user, $argument),
                'buy_manual_cancel' => $this->customerTariff($user, $argument),
                'buy_crypto' => $this->beginCryptoTariffCheckout($user, $argument),
                'crypto_check' => $this->checkCryptoOrder($user, $id),
                'buy_coinpayments' => $this->beginCoinPaymentsTariffCheckout($user, $argument),
                'coinpayments_check' => $this->checkCoinPaymentsOrder($user, $id),
                'buy_cryptomus' => $this->beginCryptomusTariffCheckout($user, $argument),
                'cryptomus_check' => $this->checkCryptomusOrder($user, $id),
                'buy_stripe' => $this->beginStripeTariffCheckout($user, $argument),
                'stripe_check' => $this->checkStripeOrder($user, $id),
                'buy_wayforpay' => $this->beginWayForPayTariffCheckout($user, $argument),
                'wayforpay_check' => $this->checkWayForPayOrder($user, $id),
                'buy_paypal' => $this->beginPayPalTariffCheckout($user, $argument),
                'paypal_check' => $this->checkPayPalOrder($user, $id),
                'buy_freedompay_kz' => $this->beginFreedomPayKzTariffCheckout($user, $argument),
                'freedompay_kz_check' => $this->checkFreedomPayKzOrder($user, $id),
                'buy_freedompay_kg' => $this->beginFreedomPayKgTariffCheckout($user, $argument),
                'freedompay_kg_check' => $this->checkFreedomPayKgOrder($user, $id),
                'buy_freedompay_uz' => $this->beginFreedomPayUzTariffCheckout($user, $argument),
                'freedompay_uz_check' => $this->checkFreedomPayUzOrder($user, $id),
                'buy_yoomoney' => $this->beginYooMoneyTariffCheckout($user, $argument),
                'yoomoney_check' => $this->checkYooMoneyOrder($user, $id),
                'buy_robokassa_kz' => $this->beginRobokassaKzTariffCheckout($user, $argument),
                'robokassa_kz_check' => $this->checkRobokassaKzOrder($user, $id),
                'tariff_terms' => $this->tariffPurchaseTerms($user, $argument, accepted: true),
                'email_skip' => $this->submitOrderEmail($user, '', $argument),
                'test_buy_tariff' => $this->testTariffPurchase($user, $id),
                'promo_prod' => $this->beginEnterProductPromo($user, $id),
                'gift_prod' => $this->giftProductMenu($user, $id),
                'gift_tariff_stars' => $this->buyTariffGiftWithStars($user, $id),
                'gift_tariff_test' => $this->buyTariffTestGift($user, $id),
                'mine' => $this->allowProjects ? $this->catalog($user, true, $page) : $this->mySubscriptions($user, $page),
                'course' => $this->course($user, $id),
                'join' => $this->join($user, $id),
                'test_buy' => $this->testPurchase($user, $id),
                'buy' => $this->purchaseTerms($user, $id),
                'enter_promo' => $this->beginEnterPromo($user, $id),
                'doc' => $this->sendLegalSlot($user, $argument),
                'gift_buy' => $this->giftMenu($user, $id),
                'gift_stars' => $this->buyGiftWithStars($user, $id),
                'gift_test' => $this->buyTestGift($user, $id),
                'donate' => $this->donateMenu($user),
                'donate_amount' => $this->donateSelectPaymentSystem($user, $id),
                'donate_custom' => $this->beginCustomStarsDonate($user),
                'donate_ps_pay' => $this->donateWithPaymentSystemPair($user, $argument),
                'donate_ps' => $this->donateWithPaymentSystem($user, $id),
                'donate_stars' => $this->donateWithStars($user, $id),
                'donate_stars_custom' => $this->beginCustomStarsDonate($user),
                'donate_test' => $this->donateTest($user),
                'invoice' => $this->invoice($user, $argument),
                'invoice_skip' => $this->submitOrderEmail($user, '', $argument),
                'learn' => $this->courseLessons($user, $argument),
                'communities' => $this->courseCommunities($user, $id),
                'lesson' => $this->openLesson($user, $id, false),
                'done' => $this->openLesson($user, $id, true),
                'support' => $this->support($user),
                'support_write' => $this->composeSupport($user, $id),
                'support_ticket' => $this->supportTicket($user, $id, 0),
                'support_history' => $this->supportHistory($user, $argument),
                'support_message' => $this->supportMessage($user, $id),
                'support_close' => $this->closeSupportTicket($user, $id),
                'support_mine' => $this->supportList($user, 'mine', $page),
                'support_inbox' => $this->supportList($user, 'open', $page),
                'support_closed' => $this->supportList($user, 'closed', $page),
                'language' => $this->languageMenu($user),
                'set_language' => $this->chooseLanguage($user, $argument),
                'my_account' => $this->learnerAccount($user),
                'my_subs' => $this->mySubscriptions($user, $page),
                'my_tz' => $this->learnerTimezoneMenu($user),
                'my_tz_set' => $this->setLearnerTimezone($user, $argument),
                'my_tz_input' => $this->beginLearnerTimezoneInput($user),
                'my_email' => $this->beginLearnerEmailInput($user),
                'welcome_setting' => $this->beginSetting($user, $argument),
                'rule_event' => $this->beginRule($user, $argument),
                'rule_step' => $this->ruleChoice($user, $argument),
                'broadcast_scope' => $this->requirePlanFeature($user, 'broadcast', 'cb_menu')
                    ? $this->beginBroadcast($user, $argument)
                    : null,
                'notifications', 'mute', 'unmute' => $this->notifications($user, $action),
                default => $this->adminAction($user, $action, $id, $argument),
            };
        } finally {
            if ($this->callbackQueryId !== null && ! $this->callbackAnswered) {
                try {
                    ($this->control ?? $this->api)('answerCallbackQuery', ['callback_query_id' => $this->callbackQueryId]);
                } catch (TelegramError $exception) {
                    if ($exception->getCode() !== 400) {
                        throw $exception;
                    }
                }
            }
            $this->callbackQueryId = null;
            $this->callbackMessage = null;
            $this->callbackAnswered = false;
        }
    }

    private function planOwnerId(): ?int
    {
        $ownerId = $this->projectMeta['owner_id'] ?? null;
        if ($ownerId !== null && (int) $ownerId > 0) {
            return (int) $ownerId;
        }
        if ($this->project !== null && $this->project > 0) {
            return RevenueLimitService::ownerForStore($this->project);
        }

        return null;
    }

    private function sellerHasFeature(string $feature): bool
    {
        $ownerId = $this->planOwnerId();
        if ($ownerId === null || $ownerId <= 0) {
            return true;
        }

        return PlanFeatures::allowsUser($ownerId, $feature);
    }

    private function planLockedLabel(string $label, string $feature): string
    {
        return $this->sellerHasFeature($feature) ? $label : '🔒 '.$label;
    }

    private function requirePlanFeature(int $user, string $feature, string $back = 'admin:0'): bool
    {
        $ownerId = $this->planOwnerId();
        if ($ownerId === null || $ownerId <= 0) {
            return true;
        }
        if (PlanFeatures::allowsUser($ownerId, $feature)) {
            return true;
        }

        $details = PlanFeatures::denialDetails($ownerId, $feature);
        $featureName = $this->adminUi($user, 'plan_feature_'.$feature);
        $params = [
            'feature' => $featureName,
            'current' => $details['current_name'],
            'required' => $details['required_name'],
        ];
        $this->answerCallbackAlert($this->adminUi($user, 'plan_feature_locked_alert', $params), true);
        $buttons = [];
        if ($this->project !== null) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_plan_upgrade'), 'rev_upgrade')];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), $back)];
        $this->send($user, $this->adminUi($user, 'plan_feature_locked', $params), $buttons);

        return false;
    }

    private function answerCallbackAlert(string $text, bool $showAlert = false): void
    {
        if ($this->callbackQueryId === null || $this->callbackAnswered) {
            return;
        }
        $this->callbackAnswered = true;
        try {
            ($this->control ?? $this->api)('answerCallbackQuery', [
                'callback_query_id' => $this->callbackQueryId,
                'text' => $text,
                'show_alert' => $showAlert,
            ]);
        } catch (TelegramError $exception) {
            if ($exception->getCode() !== 400) {
                throw $exception;
            }
        }
    }

    /** Approve or decline a join request for a managed chat belonging to this store. */
    public function handleCommunityJoinRequest(array $request): void
    {
        $this->joinRequest($request);
    }

    public function tick(): void
    {
        $this->deliverSupportMessages();
        $this->expireManagedMembers();
        $this->runAutomations();
        $this->deliverProductNotifications();
        $this->deliverDelayedTariffPlans();
        foreach ($this->checkout?->pendingTochkaOrders() ?? [] as $order) {
            try {
                $signal = $this->checkout->providerStatus($order);
                $this->transaction(fn () => $this->checkout->confirmAdditionalPayment('tochka', $signal));
            } catch (CheckoutError $exception) {
                error_log('Статус платежа Точки: '.$exception->getMessage());
            }
        }
        $now = time();
        $this->query('DELETE FROM bot_processed_updates WHERE {{store}} = store_id AND received_at < ?', [$now - 7 * BotConfig::DAY]);
        $this->query('DELETE FROM bot_orders WHERE {{store}} = store_id AND checkout_id IS NULL AND issued_at < ?
            AND NOT EXISTS (SELECT 1 FROM {{read:payments:p}} WHERE p.payload = bot_orders.payload)', [$now - 7 * BotConfig::DAY]);
        $due = $this->query(
            'SELECT e.user_id, l.id, l.title, c.title AS course_title
             FROM {{read:enrollments:e}} JOIN {{read:active_access:a}} USING (user_id, course_id)
             JOIN {{read:courses:c}} ON c.id = e.course_id JOIN {{read:lessons:l}} ON l.course_id = e.course_id
             WHERE l.delay_days > 0 AND (e.started_at + l.delay_days * 86400) BETWEEN ? AND ?
               AND NOT EXISTS (SELECT 1 FROM {{read:notifications:n}} WHERE n.user_id = e.user_id AND n.lesson_id = l.id)
               AND NOT EXISTS (SELECT 1 FROM {{read:progress:p}} WHERE p.user_id = e.user_id AND p.lesson_id = l.id)
               AND NOT EXISTS (SELECT 1 FROM {{read:muted_users:m}} WHERE m.user_id = e.user_id)
             ORDER BY e.started_at + l.delay_days * 86400, e.user_id, l.id LIMIT 100',
            [$now - BotConfig::DAY, $now],
        );
        $lessons = $due->fetchAll();
        foreach ($lessons as $lesson) {
            try {
                $user = $lesson['user_id'];
                $this->send($user, $this->ui($user, 'new_lesson', ['lesson' => $lesson['title'], 'course' => $lesson['course_title']]), [
                        [$this->button($this->ui($user, 'open_lesson'), "lesson:{$lesson['id']}")],
                    ]);
            } catch (TelegramError $exception) {
                if (! in_array($exception->getCode(), [400, 403], true)) {
                    throw $exception;
                }
                error_log($exception->getMessage());
            }

            $this->query('INSERT OR IGNORE INTO bot_notifications (store_id, user_id, lesson_id) VALUES ({{store}}, ?, ?)', [$lesson['user_id'], $lesson['id']]);
            usleep(80_000);
        }
    }
}
