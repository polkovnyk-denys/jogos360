<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\Telegram\TelegramApi;
use App\Services\Bot\Telegram\TelegramError;

trait ProductAdministration
{
    private function getProduct(int $id): ?array
    {
        return $this->row('SELECT * FROM {{read:products}} WHERE id = ?', [$id]);
    }

    private function getProductByPublicId(string $publicId): ?array
    {
        return $this->row('SELECT * FROM {{read:products}} WHERE public_id = ?', [$publicId]);
    }

    private function adminSessionData(int $user): array
    {
        $row = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);

        return $row ? (json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR) ?: []) : [];
    }

    private function productHeader(int $user, array $product): string
    {
        $prefix = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';

        return $prefix.$this->adminUi($user, 'product_title_line', ['title' => $product['title']]);
    }

    private function boldEntitiesForLines(string $text, array $prefixes): array
    {
        if (in_array('📚', $prefixes, true) && ! in_array('📁', $prefixes, true)) {
            $prefixes[] = '📁';
        }
        $entities = [];
        $lines = explode("\n", $text);
        foreach ($lines as $line) {
            foreach ($prefixes as $prefix) {
                if ($prefix !== '' && str_starts_with($line, $prefix)) {
                    $entity = TelegramApi::boldLineEntity($text, $line);
                    if ($entity !== null) {
                        $entities[] = $entity;
                    }
                    break;
                }
            }
        }

        return $entities;
    }

    private function productMediaLabel(int $user, ?string $kind): string
    {
        if ($kind === null || $kind === '') {
            return $this->adminUi($user, 'media_none');
        }

        return $this->adminUi(
            $user,
            in_array($kind, ['photo', 'video', 'animation', 'document', 'audio', 'voice', 'video_note'], true)
                ? 'media_'.$kind
                : 'media_document',
        );
    }

    private function productDirectUrl(int $user, array $product): string
    {
        $username = $this->botUsername();
        if ($this->hasBot() && $username !== '') {
            return $this->telegramStartLink($username, $product['public_id']);
        }

        return $product['public_id'].' ('.$this->adminUi($user, 'bot_not_connected_short').')';
    }

    private function productResourceCourseIds(int $productId): array
    {
        return array_map('intval', $this->query(
            'SELECT course_id FROM {{read:product_resources}} WHERE product_id = ? ORDER BY course_id',
            [$productId],
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function generateProductPublicId(): string
    {
        return $this->generatePublicId('prt_', 'products');
    }

    private function generatePublicId(string $prefix, string $table): string
    {
        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $max = strlen($alphabet) - 1;
        do {
            $suffix = '';
            for ($i = 0; $i < 16; $i++) {
                $suffix .= $alphabet[random_int(0, $max)];
            }
            $publicId = $prefix.$suffix;
        } while ($this->row("SELECT 1 FROM {{read:{$table}}} WHERE public_id = ?", [$publicId]) !== null);

        return $publicId;
    }

    private function productsList(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $products = $this->query(
            'SELECT * FROM {{read:products}} ORDER BY id DESC LIMIT ? OFFSET ?',
            [$limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button($this->adminUi($user, 'btn_create_product'), 'new_product')]];
        foreach (array_slice($products, 0, BotConfig::PAGE) as $product) {
            $buttons[] = [$this->button($product['title'], "admin_product:{$product['id']}")];
        }
        $this->send(
            $user,
            $this->adminUi($user, 'products_screen'),
            $this->pages($user, $buttons, 'products:', $page, count($products) === $limit, [$this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')], true),
        );
    }

    private function beginProductCreate(int $user): void
    {
        $this->saveSession($user, ['type' => 'product_create']);
        $this->send($user, $this->adminUi($user, 'product_prompt_title'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'products:0')],
        ]);
    }

    private function saveNewProduct(int $user, string $text): void
    {
        if ($text === '' || mb_strlen($text) > 80 || str_contains($text, "\n")) {
            $this->send($user, $this->adminUi($user, 'product_title_invalid'));

            return;
        }

        $productId = $this->transaction(function () use ($user, $text): int {
            $publicId = $this->generateProductPublicId();
            $this->query(
                'INSERT INTO bot_products (store_id, id, public_id, title, published, created_at)
                 VALUES ({{store}}, {{next:products}}, ?, ?, 0, ?)',
                [$publicId, $text, time()],
            );
            $id = (int) $this->database->lastInsertId();
            $this->initDefaultProductNotifications($id, $this->adminLocale($user));

            return $id;
        });

        $this->saveSession($user, null);
        $this->productCard($user, $productId);
    }

    private function productCard(int $user, int $id): void
    {
        $this->saveSession($user, null);
        $product = $this->getProduct($id);
        if (! $product) {
            $this->productsList($user, 0);

            return;
        }

        $tariffs = (int) $this->row('SELECT COUNT(*) AS count FROM {{read:tariffs}} WHERE product_id = ?', [$id])['count'];
        $resources = (int) $this->row('SELECT COUNT(*) AS count FROM {{read:product_resources}} WHERE product_id = ?', [$id])['count'];
        $notifications = (int) $this->row('SELECT COUNT(*) AS count FROM {{read:product_notifications}} WHERE product_id = ? AND enabled = 1', [$id])['count'];
        $isOpen = (bool) $product['published'];
        $status = $this->adminUi($user, $isOpen ? 'product_status_open' : 'product_status_closed');
        $media = $this->productMediaLabel($user, $product['media_kind']);
        $descStatus = $this->adminUi($user, ($product['description'] ?? '') !== '' ? 'product_desc_added' : 'product_desc_none');

        $header = $this->productHeader($user, $product);
        $info = $this->adminUi($user, 'product_card_body', [
            'public_id' => $product['public_id'],
            'tariffs' => $tariffs,
            'resources' => $resources,
            'notifications' => $notifications,
            'status' => $status,
            'media' => $media,
            'desc_status' => $descStatus,
            'url' => $this->productDirectUrl($user, $product),
        ]);
        $text = $header."\n\n".$info;
        $entities = $this->boldEntitiesForLines($text, [
            '🗂',
            '📚',
            $this->adminUi($user, 'product_info_heading'),
            $this->adminUi($user, 'product_link_heading'),
        ]);

        $hasMedia = ($product['media_kind'] ?? '') !== '' && ($product['file_id'] ?? '') !== '';
        $hasDesc = ($product['description'] ?? '') !== '';

        $buttons = [
            [
                $this->button($this->adminUi($user, 'btn_prod_tariffs'), "prod_tariffs:{$id}.0.0"),
                $this->button($this->adminUi($user, 'btn_prod_resources'), "prod_resources:{$id}.0"),
            ],
            [
                $this->button($this->planLockedLabel($this->adminUi($user, 'btn_prod_notifications'), 'push_notifications'), "prod_notify:{$id}.0"),
                $this->button($this->adminUi($user, 'btn_prod_status', ['status' => $status]), "prod_toggle:{$id}"),
            ],
            [
                $hasMedia
                    ? $this->button($this->adminUi($user, 'btn_prod_media_del'), "prod_media_del:{$id}")
                    : $this->button($this->adminUi($user, 'btn_prod_media_add'), "prod_media_add:{$id}"),
                $hasDesc
                    ? $this->button($this->adminUi($user, 'btn_prod_desc_del'), "prod_desc_del:{$id}")
                    : $this->button($this->adminUi($user, 'btn_prod_desc_add'), "prod_desc_add:{$id}"),
            ],
            [
                $this->button($this->adminUi($user, 'btn_prod_rename'), "prod_rename:{$id}"),
                $this->button($this->adminUi($user, 'btn_prod_preview'), "prod_preview:{$id}"),
            ],
        ];
        $buttons[] = [$this->button($this->adminUi($user, 'btn_prod_delete'), "prod_delete:{$id}")];
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'products:0')];

        $this->send($user, $text, $buttons, entities: $entities ?: null);
    }

    private function productEmailSettings(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})(?:\.(default|optional|required|off))?$/D', $argument, $match)) {
            return;
        }
        $id = (int) $match[1];
        $product = $this->getProduct($id);
        if (! $product || ! $this->isSlotEnabled('order_email')) {
            $this->productCard($user, $id);

            return;
        }
        $this->saveSession($user, null);
        $key = "product_email_{$id}";
        if (isset($match[2])) {
            if ($match[2] === 'default') {
                $this->query('DELETE FROM bot_bot_settings WHERE store_id = {{store}} AND name = ?', [$key]);
            } else {
                $this->setSetting($key, $match[2]);
            }
        }

        $current = $this->setting($key, 'default');
        $buttons = [];
        foreach (['default', 'required', 'optional', 'off'] as $mode) {
            $label = $this->adminUi($user, 'email_'.$mode);
            $buttons[] = [$this->button(($current === $mode ? '✅ ' : '').$label, "prod_email:{$id}.{$mode}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "admin_product:{$id}")];
        $this->send($user, $this->productHeader($user, $product)."\n\n".$this->adminUi($user, 'email_scope'), $buttons);
    }

    private function toggleProductStatus(int $user, int $id): void
    {
        $product = $this->getProduct($id);
        if (! $product) {
            $this->productsList($user, 0);

            return;
        }
        $next = $product['published'] ? 0 : 1;
        $this->query('UPDATE bot_products SET published = ? WHERE {{store}} = store_id AND id = ?', [$next, $id]);
        $this->answerCallbackAlert($this->adminUi($user, $next ? 'prod_opened_alert' : 'prod_closed_alert'), true);
        $this->productCard($user, $id);
    }

    private function beginProductMedia(int $user, int $id): void
    {
        if (! $this->getProduct($id)) {
            return;
        }
        if (! $this->hasBot()) {
            $this->send($user, $this->adminUi($user, 'bot_required_for_media'));

            return;
        }
        $this->saveSession($user, ['type' => 'prod_media', 'product_id' => $id]);
        $product = $this->getProduct($id);
        $text = $this->productHeader($user, $product)."\n\n".$this->adminUi($user, 'prod_media_prompt');
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel'), "admin_product:{$id}")],
        ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚']) ?: null);
    }

    private function saveProductMedia(int $user, array $session, array $message, ?array $content = null): void
    {
        $id = (int) ($session['product_id'] ?? 0);
        if (! $this->getProduct($id)) {
            $this->saveSession($user, null);

            return;
        }
        $content ??= $this->lessonContent($message);
        if ($content === null || $content[0] === 'text') {
            $this->send($user, $this->adminUi($user, 'prod_media_invalid'));

            return;
        }
        [$kind, $fileId] = $content;
        if (! is_string($fileId) || $fileId === '') {
            $this->send($user, $this->adminUi($user, 'prod_media_invalid'));

            return;
        }
        $this->query('UPDATE bot_products SET media_kind = ?, file_id = ? WHERE {{store}} = store_id AND id = ?', [$kind, $fileId, $id]);
        $this->saveSession($user, null);
        $this->productCard($user, $id);
    }

    private function deleteProductMedia(int $user, int $id): void
    {
        $this->query('UPDATE bot_products SET media_kind = NULL, file_id = NULL WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->productCard($user, $id);
    }

    private function beginProductDescription(int $user, int $id): void
    {
        $product = $this->getProduct($id);
        if (! $product) {
            return;
        }
        $this->saveSession($user, ['type' => 'prod_desc', 'product_id' => $id]);
        $text = $this->productHeader($user, $product)."\n\n".$this->adminUi($user, 'prod_desc_prompt');
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel'), "admin_product:{$id}")],
        ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚']) ?: null);
    }

    private function saveProductDescription(int $user, int $id, string $text): void
    {
        if (! $this->getProduct($id)) {
            $this->saveSession($user, null);

            return;
        }
        if ($text === '' || mb_strlen($text) > 1500) {
            $this->send($user, $this->adminUi($user, 'course_desc_invalid'));

            return;
        }
        $this->query('UPDATE bot_products SET description = ? WHERE {{store}} = store_id AND id = ?', [$text, $id]);
        $this->saveSession($user, null);
        $this->productCard($user, $id);
    }

    private function deleteProductDescription(int $user, int $id): void
    {
        $this->query('UPDATE bot_products SET description = NULL WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->productCard($user, $id);
    }

    private function beginProductRename(int $user, int $id): void
    {
        $product = $this->getProduct($id);
        if (! $product) {
            return;
        }
        $this->saveSession($user, ['type' => 'prod_rename', 'product_id' => $id]);
        $text = $this->productHeader($user, $product)."\n\n".$this->adminUi($user, 'product_prompt_title');
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel'), "admin_product:{$id}")],
        ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚']) ?: null);
    }

    private function saveProductRename(int $user, int $id, string $text): void
    {
        if (! $this->getProduct($id)) {
            $this->saveSession($user, null);

            return;
        }
        if ($text === '' || mb_strlen($text) > 80 || str_contains($text, "\n")) {
            $this->send($user, $this->adminUi($user, 'product_title_invalid'));

            return;
        }
        $this->query('UPDATE bot_products SET title = ? WHERE {{store}} = store_id AND id = ?', [$text, $id]);
        $this->saveSession($user, null);
        $this->productCard($user, $id);
    }

    private function confirmProductDelete(int $user, int $id, bool $confirmed): void
    {
        $product = $this->getProduct($id);
        if (! $product) {
            $this->productsList($user, 0);

            return;
        }
        if (! $confirmed) {
            $text = $this->productHeader($user, $product)."\n\n".$this->adminUi($user, 'prod_delete_confirm', ['title' => $product['title']]);
            $this->send($user, $text, [
                [$this->button($this->adminUi($user, 'btn_confirm_delete'), "prod_delete_yes:{$id}")],
                [$this->button($this->adminUi($user, 'btn_cancel'), "admin_product:{$id}")],
            ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚']) ?: null);

            return;
        }
        $this->transaction(function () use ($id): void {
            $ownedCourses = array_map('intval', $this->query(
                'SELECT id FROM {{read:courses}} WHERE product_id = ?',
                [$id],
            )->fetchAll(\PDO::FETCH_COLUMN));
            foreach ($ownedCourses as $courseId) {
                $this->query('DELETE FROM bot_progress WHERE {{store}} = store_id AND lesson_id IN (SELECT id FROM {{read:lessons}} WHERE course_id = ?)', [$courseId]);
                $this->query('DELETE FROM bot_notifications WHERE {{store}} = store_id AND lesson_id IN (SELECT id FROM {{read:lessons}} WHERE course_id = ?)', [$courseId]);
                $this->query('DELETE FROM bot_lessons WHERE {{store}} = store_id AND course_id = ?', [$courseId]);
                $this->query('DELETE FROM bot_managed_access WHERE {{store}} = store_id AND course_id = ?', [$courseId]);
                $this->query('DELETE FROM bot_access_grants WHERE {{store}} = store_id AND course_id = ?', [$courseId]);
                $this->query('DELETE FROM bot_enrollments WHERE {{store}} = store_id AND course_id = ?', [$courseId]);
                $this->query('DELETE FROM bot_courses WHERE {{store}} = store_id AND id = ?', [$courseId]);
            }
            $this->query('DELETE FROM bot_product_notification_logs WHERE {{store}} = store_id AND notification_id IN (SELECT id FROM {{read:product_notifications}} WHERE product_id = ?)', [$id]);
            $this->query('DELETE FROM bot_product_notifications WHERE {{store}} = store_id AND product_id = ?', [$id]);
            $this->query('DELETE FROM bot_product_subscriptions WHERE {{store}} = store_id AND product_id = ?', [$id]);
            $this->query('DELETE FROM bot_tariff_payment_systems WHERE {{store}} = store_id AND tariff_id IN (SELECT id FROM {{read:tariffs}} WHERE product_id = ?)', [$id]);
            $this->query('DELETE FROM bot_tariff_resources WHERE {{store}} = store_id AND tariff_id IN (SELECT id FROM {{read:tariffs}} WHERE product_id = ?)', [$id]);
            $this->query('DELETE FROM bot_external_tariff_products WHERE {{store}} = store_id AND tariff_id IN (SELECT id FROM {{read:tariffs}} WHERE product_id = ?)', [$id]);
            $this->query('DELETE FROM bot_tariffs WHERE {{store}} = store_id AND product_id = ?', [$id]);
            $this->query('DELETE FROM bot_tariff_folders WHERE {{store}} = store_id AND product_id = ?', [$id]);
            $this->query('DELETE FROM bot_product_resources WHERE {{store}} = store_id AND product_id = ?', [$id]);
            $this->query('DELETE FROM bot_bot_settings WHERE store_id = {{store}} AND name = ?', ["product_email_{$id}"]);
            $this->query('DELETE FROM bot_products WHERE {{store}} = store_id AND id = ?', [$id]);
        });
        $this->productsList($user, 0);
    }

    private function previewProduct(int $user, int $id): void
    {
        $product = $this->getProduct($id);
        if (! $product) {
            return;
        }
        if ($this->project !== null) {
            $username = ltrim($this->botUsername(), '@');
            if (! $this->hasBot() || $username === '') {
                $this->sendBotRequired($user, "admin_product:{$id}");

                return;
            }
            $text = $this->productHeader($user, $product)
                ."\n\n".$this->adminUi($user, 'prod_preview_in_bot', ['username' => $username]);
            $entities = $this->boldEntitiesForLines($text, ['🗂', '📚']);
            $url = 'https://t.me/'.$username.'?start=preview_'.$product['public_id'];
            $this->send($user, $text, [
                [['text' => $this->adminUi($user, 'btn_go_to_bot', ['username' => $username]), 'url' => $url]],
                [$this->button($this->adminUi($user, 'btn_back'), "admin_product:{$id}")],
            ], entities: $entities ?: null);

            return;
        }
        $this->sendProductOffer($user, $product, folderId: 0, preview: true);
    }

    private function productResources(int $user, int $productId, int $page): void
    {
        $this->saveSession($user, null);
        $product = $this->getProduct($productId);
        if (! $product) {
            $this->productsList($user, 0);

            return;
        }
        $limit = BotConfig::PAGE + 1;
        $resources = $this->query(
            'SELECT c.*, (SELECT COUNT(*) FROM {{read:lessons:l}} WHERE l.course_id = c.id) AS lessons_count
             FROM {{read:courses:c}}
             JOIN {{read:product_resources:r}} ON r.course_id = c.id
             WHERE r.product_id = ?
             ORDER BY c.id ASC LIMIT ? OFFSET ?',
            [$productId, $limit, $page * BotConfig::PAGE],
        )->fetchAll();

        $buttons = [];
        foreach (array_slice($resources, 0, BotConfig::PAGE) as $res) {
            $buttons[] = [$this->button($this->resourceButtonLabel($res, true, true), "admin_course:{$res['id']}")];
        }
        $buttons[] = [
            $this->button($this->adminUi($user, 'btn_create_resource'), "prod_res_new:{$productId}"),
            $this->button($this->adminUi($user, 'btn_add_community'), "prod_res_community:{$productId}"),
        ];
        if ($this->row('SELECT 1 FROM {{read:courses}} WHERE product_id IS NULL LIMIT 1')) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_attach_existing_res'), "prod_res_link:{$productId}.0")];
        }

        $header = ($this->project !== null ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n" : '')
            .$this->adminUi($user, 'product_resources_screen_hdr', ['title' => $product['title']]);
        $prompt = $this->adminUi($user, $resources !== [] || $page > 0 ? 'prod_resources_prompt' : 'prod_resources_empty');
        $text = $header."\n\n".$prompt;
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📁']);

        $this->send(
            $user,
            $text,
            $this->pages($user, $buttons, "prod_resources:{$productId}.", $page, count($resources) === $limit, [$this->button($this->adminUi($user, 'btn_back'), "admin_product:{$productId}")], true),
            entities: $entities ?: null,
        );
    }

    /** Format resource button text using Group/Channel icons without lesson counts for Telegram communities. */
    private function resourceButtonLabel(array $resource, bool $folderIcon = true, bool $withCount = true): string
    {
        if (! empty($resource['chat_id'])) {
            $icon = ($resource['chat_type'] ?? '') === 'channel' ? '📢 ' : '👥 ';

            return $icon.$resource['title'];
        }
        $prefix = $folderIcon ? '📁 ' : '';
        $suffix = $withCount ? ' ('.(int) ($resource['lessons_count'] ?? 0).')' : '';

        return $prefix.$resource['title'].$suffix;
    }

    private function beginProductResourceCreate(int $user, int $productId): void
    {
        if (! $this->getProduct($productId)) {
            return;
        }
        $this->beginCourse($user, null, $productId);
    }

    private function beginProductCommunityAttach(int $user, int $productId): void
    {
        if (! $this->getProduct($productId) || ! $this->isPlatformSellerOrAdmin($user)) {
            return;
        }
        $sync = $this->communityWebhookSync ?? $this->webhookSync;
        if ($sync !== null) {
            try {
                $sync();
            } catch (TelegramError) {
            }
        }
        $botUsername = ltrim($this->communityBotUsername(), '@');
        if (! $this->hasCommunityBot() || $botUsername === '') {
            $this->send($user, $this->adminUi($user, 'community_check_failed'), [
                [$this->button($this->adminUi($user, 'btn_back'), "prod_resources:{$productId}.0")],
            ]);

            return;
        }
        $this->saveSession($user, ['type' => 'prod_res_community', 'product_id' => $productId, 'step' => 'title']);
        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        $text = $header.$this->adminUi($user, 'community_step_title');
        $entities = $this->boldEntitiesForLines($text, ['🗂', '🆕']);
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_resources:{$productId}.0")],
        ], entities: $entities ?: null);
    }

    /** Build bold line/term entities and support link entity for community attach guides. */
    private function communityGuideEntities(int $user, string $text, string $supportWord, array $prefixes = ['🗂', '🆕', '🎫']): array
    {
        $entities = $this->boldEntitiesForLines($text, $prefixes);
        foreach (explode('|', $this->adminUi($user, 'community_attach_bold_terms')) as $term) {
            $entity = TelegramApi::inlineEntity($text, trim($term));
            if ($entity !== null) {
                $entities[] = $entity;
            }
        }
        $supportLink = TelegramApi::inlineEntity($text, $supportWord, 'text_link', $this->cryptoSupportUrl());
        if ($supportLink !== null) {
            $entities[] = $supportLink;
        }

        return $entities;
    }

    /** Send the instruction screen asking the seller to add @jogos360bot and submit the /get_id value. */
    private function sendCommunityAttachGuide(int $user, int $productId, string $botUsername): void
    {
        $supportWord = $this->adminUi($user, 'pay_crypto_support_word');
        $header = $this->project !== null
            ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
            : '';
        $text = $header.$this->adminUi($user, 'community_attach_guide', [
            'bot' => $botUsername,
            'support_word' => $supportWord,
        ]);
        $entities = $this->communityGuideEntities($user, $text, $supportWord, ['🗂', '🆕']);
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_resources:{$productId}.0")],
        ], entities: $entities ?: null);
    }

    /** Inspect a Telegram group or channel via the platform community bot and check required admin permissions. */
    private function inspectCommunityChat(int|string $target): array
    {
        if (! $this->hasCommunityBot()) {
            return ['ok' => false, 'reason' => 'check_failed', 'bot' => ''];
        }
        $api = $this->communityApi();
        $botUsername = '';
        try {
            $chatArg = is_int($target) ? $target : ($target[0] === '@' ? $target : (int) $target);
            $info = $api('getChat', ['chat_id' => $chatArg]);
            $me = $api('getMe');
            $botUsername = ltrim((string) ($me['username'] ?? ''), '@');
            if ($botUsername !== '') {
                $this->communityBot = $botUsername;
            }
            $member = $api('getChatMember', ['chat_id' => $info['id'], 'user_id' => $me['id']]);
        } catch (TelegramError $exception) {
            error_log('Community check error ('.$exception->getCode().'): '.$exception->getMessage());

            return ['ok' => false, 'reason' => 'check_failed', 'bot' => $botUsername ?: ltrim($this->communityBotUsername(), '@')];
        }
        $chatType = (string) ($info['type'] ?? '');
        $status = (string) ($member['status'] ?? '');
        $canManage = in_array($chatType, ['group', 'supergroup', 'channel'], true)
            && in_array($status, ['administrator', 'creator'], true)
            && ($status === 'creator' || (! empty($member['can_invite_users']) && ! empty($member['can_restrict_members'])));
        if (! $canManage) {
            return [
                'ok' => false,
                'reason' => 'need_rights',
                'bot' => $botUsername ?: ltrim($this->communityBotUsername(), '@'),
            ];
        }
        $fallbackInvite = is_string($info['invite_link'] ?? null) && $info['invite_link'] !== ''
            ? $info['invite_link']
            : (! empty($info['username']) ? 'https://t.me/'.$info['username'] : null);

        return [
            'ok' => true,
            'info' => $info,
            'chat_id' => (int) $info['id'],
            'chat_type' => $chatType,
            'fallback_invite' => $fallbackInvite,
        ];
    }

    private function saveProductCommunity(int $user, array $session, string $text): void
    {
        $productId = (int) ($session['product_id'] ?? 0);
        if (! $this->getProduct($productId) || ! $this->isPlatformSellerOrAdmin($user)) {
            $this->saveSession($user, null);
            $this->productsList($user, 0);

            return;
        }
        $cancel = [[$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_resources:{$productId}.0")]];
        if (($session['step'] ?? 'target') === 'title') {
            $title = trim($text);
            if ($title === '' || mb_strlen($title) > 40 || preg_match('/\R/u', $title) === 1) {
                $this->send($user, $this->adminUi($user, 'prompt_title_invalid'), $cancel);

                return;
            }
            $botUsername = ltrim($this->communityBotUsername(), '@');
            if (! $this->hasCommunityBot() || $botUsername === '') {
                $this->saveSession($user, null);
                $this->send($user, $this->adminUi($user, 'community_check_failed'), [
                    [$this->button($this->adminUi($user, 'btn_back'), "prod_resources:{$productId}.0")],
                ]);

                return;
            }
            $this->saveSession($user, [
                'type' => 'prod_res_community',
                'product_id' => $productId,
                'step' => 'target',
                'title' => $title,
            ]);
            $this->sendCommunityAttachGuide($user, $productId, $botUsername);

            return;
        }
        $target = trim($text);
        if (! preg_match('/^(?:-[1-9][0-9]{1,17}|@[A-Za-z0-9_]{4,32})$/D', $target)) {
            $this->send($user, $this->adminUi($user, 'community_target_invalid'), $cancel);

            return;
        }
        $check = $this->inspectCommunityChat($target);
        if (! $check['ok']) {
            $msg = $check['reason'] === 'need_rights'
                ? $this->adminUi($user, 'community_need_admin_rights', ['bot' => $check['bot']])
                : $this->adminUi($user, 'community_check_failed');
            $this->send($user, $msg, $cancel);

            return;
        }
        $chatId = $check['chat_id'];
        $chatType = $check['chat_type'];
        $customTitle = trim((string) ($session['title'] ?? ''));
        $title = $customTitle !== ''
            ? $customTitle
            : mb_strimwidth(trim((string) ($check['info']['title'] ?? '')) ?: $target, 0, 40, '…');
        $this->ensureManagedChatInvite($chatId, $check['fallback_invite']);

        $courseId = $this->transaction(function () use ($user, $productId, $chatId, $chatType, $title): int {
            $existing = $this->row(
                'SELECT c.id, c.public_id FROM {{read:courses:c}}
                 JOIN {{read:product_resources:r}} ON r.course_id = c.id
                 WHERE r.product_id = ? AND c.chat_id = ?
                 LIMIT 1',
                [$productId, $chatId],
            );
            if ($existing) {
                $courseId = (int) $existing['id'];
                $publicId = trim((string) ($existing['public_id'] ?? '')) !== ''
                    ? $existing['public_id']
                    : $this->generatePublicId('cha_', 'courses');
                $this->query(
                    'UPDATE bot_courses SET public_id = ?, title = ?, chat_type = ? WHERE {{store}} = store_id AND id = ?',
                    [$publicId, $title, $chatType, $courseId],
                );
            } else {
                $publicId = $this->generatePublicId('cha_', 'courses');
                $this->query(
                    'INSERT INTO bot_courses (store_id, id, public_id, product_id, title, description, stars, days, chat_id, chat_type)
                     VALUES ({{store}}, {{next:courses}}, ?, ?, ?, ?, 0, 0, ?, ?)',
                    [$publicId, $productId, $title, '', $chatId, $chatType],
                );
                $courseId = (int) $this->database->lastInsertId();
                $this->query(
                    'INSERT OR IGNORE INTO bot_product_resources (store_id, product_id, course_id) VALUES ({{store}}, ?, ?)',
                    [$productId, $courseId],
                );
            }
            $this->saveSession($user, null);

            return $courseId;
        });
        $this->adminCourse($user, $courseId);
    }

    private function checkProductCommunity(int $user, int $courseId): void
    {
        $course = $this->getCourse($courseId);
        if (! $course || empty($course['chat_id']) || ! $this->isPlatformSellerOrAdmin($user)) {
            return;
        }
        $chatId = (int) $course['chat_id'];
        $check = $this->inspectCommunityChat($chatId);
        if (! $check['ok']) {
            $msg = $check['reason'] === 'need_rights'
                ? $this->adminUi($user, 'community_need_admin_rights', ['bot' => $check['bot']])
                : $this->adminUi($user, 'community_check_failed');
            $this->answerCallbackAlert($msg, true);

            return;
        }
        $chatType = $check['chat_type'];
        $this->ensureManagedChatInvite($chatId, $check['fallback_invite']);
        if ($chatType !== ($course['chat_type'] ?? '')) {
            $this->query(
                'UPDATE bot_courses SET chat_type = ? WHERE {{store}} = store_id AND id = ?',
                [$chatType, $courseId],
            );
        }
        $this->answerCallbackAlert($this->adminUi($user, $chatType === 'channel' ? 'community_check_ok_channel' : 'community_check_ok_group'), true);
    }

    private function quickAddProductLesson(int $user, int $productId): void
    {
        $product = $this->getProduct($productId);
        if (! $product) {
            return;
        }
        $resources = $this->query(
            'SELECT c.id, c.title FROM {{read:courses:c}}
             JOIN {{read:product_resources:r}} ON r.course_id = c.id
             WHERE r.product_id = ? ORDER BY c.id ASC',
            [$productId],
        )->fetchAll();

        if ($resources === []) {
            $courseId = $this->transaction(function () use ($product, $productId): int {
                $desc = trim((string) ($product['description'] ?? ''));
                $title = mb_strimwidth($product['title'], 0, 40, '');
                $this->query(
                    'INSERT INTO bot_courses (store_id, id, product_id, title, description, stars, days) VALUES ({{store}}, {{next:courses}}, ?, ?, ?, 0, 0)',
                    [$productId, $title, $desc],
                );
                $id = (int) $this->database->lastInsertId();
                $this->query(
                    'INSERT OR IGNORE INTO bot_product_resources (store_id, product_id, course_id) VALUES ({{store}}, ?, ?)',
                    [$productId, $id],
                );

                return $id;
            });
            $this->beginLesson($user, $courseId, null);

            return;
        }
        if (count($resources) === 1) {
            $this->beginLesson($user, (int) $resources[0]['id'], null);

            return;
        }

        $buttons = array_map(
            fn (array $res): array => [$this->button("📁 {$res['title']}", "new_lesson:{$res['id']}")],
            $resources,
        );
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "prod_resources:{$productId}.0")];
        $this->send($user, $this->adminUi($user, 'prod_res_pick_for_lesson'), $buttons);
    }

    private function productResourcesLink(int $user, int $productId, int $page): void
    {
        $this->saveSession($user, null);
        $product = $this->getProduct($productId);
        if (! $product) {
            $this->productsList($user, 0);

            return;
        }
        $selected = array_flip($this->productResourceCourseIds($productId));
        $limit = BotConfig::PAGE + 1;
        $courses = $this->query(
            'SELECT * FROM {{read:courses}} WHERE product_id IS NULL ORDER BY id ASC LIMIT ? OFFSET ?',
            [$limit, $page * BotConfig::PAGE],
        )->fetchAll();

        $buttons = [];
        foreach (array_slice($courses, 0, BotConfig::PAGE) as $course) {
            $prefix = isset($selected[(int) $course['id']]) ? '✅ ' : '';
            $buttons[] = [$this->button($prefix.$this->resourceButtonLabel($course, false, false), "prod_res_toggle:{$productId}.{$course['id']}.{$page}")];
        }
        $header = ($this->project !== null ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n" : '')
            .$this->adminUi($user, 'prod_edit_heading', ['title' => $product['title']]);
        $text = $header."\n\n".$this->adminUi($user, 'prod_resources_link_prompt');
        $this->send(
            $user,
            $text,
            $this->pages($user, $buttons, "prod_res_link:{$productId}.", $page, count($courses) === $limit, [$this->button($this->adminUi($user, 'btn_back'), "prod_resources:{$productId}.0")], true),
            entities: $this->boldEntitiesForLines($text, ['🗂', '📝']) ?: null,
        );
    }

    private function toggleProductResource(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            return;
        }
        $productId = (int) $match[1];
        $courseId = (int) $match[2];
        $page = (int) $match[3];
        if (! $this->getProduct($productId) || ! $this->getCourse($courseId)) {
            return;
        }
        $exists = $this->row(
            'SELECT 1 FROM {{read:product_resources}} WHERE product_id = ? AND course_id = ?',
            [$productId, $courseId],
        );
        if ($exists) {
            $this->query(
                'DELETE FROM bot_product_resources WHERE {{store}} = store_id AND product_id = ? AND course_id = ?',
                [$productId, $courseId],
            );
        } else {
            $this->query(
                'INSERT OR IGNORE INTO bot_product_resources (store_id, product_id, course_id) VALUES ({{store}}, ?, ?)',
                [$productId, $courseId],
            );
        }
        $this->productResourcesLink($user, $productId, $page);
    }
}
