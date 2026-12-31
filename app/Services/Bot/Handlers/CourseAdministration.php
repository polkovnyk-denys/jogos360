<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Telegram\TelegramApi;

trait CourseAdministration
{
    private function adminAction(int $user, string $action, int $id, string $argument): void
    {
        if (! $this->canManageInChat($user)) {
            return;
        }

        $gatedFeature = match ($action) {
            'cb_forms', 'cb_form_new', 'cb_form_info', 'cb_form_media', 'cb_form_del_media',
            'cb_form_preview', 'cb_form_q_text', 'cb_form_q_choice', 'cb_form_stats',
            'cb_form_export', 'cb_form_toggle', 'cb_form_del' => ['user_auth', 'cb_menu'],
            'broadcast', 'broadcast_lang', 'broadcast_tag', 'broadcast_course', 'broadcast_tariff',
            'broadcast_media', 'broadcast_btn', 'broadcast_form', 'broadcast_send',
            'broadcast_info', 'broadcast_stop' => ['broadcast', 'cb_menu'],
            'prod_notify', 'prod_notify_card', 'prod_notify_edit', 'prod_notify_del_media',
            'prod_notify_days', 'prod_notify_toggle', 'prod_notify_preview', 'prod_notify_del',
            'prod_notify_new', 'prod_notify_type' => ['push_notifications', 'products:0'],
            'cb_promo', 'cb_promo_new', 'cb_promo_target', 'cb_promo_tariffs',
            'cb_promo_tariff_toggle', 'cb_promo_tariffs_all', 'cb_promo_info',
            'cb_promo_toggle', 'cb_promo_del' => ['promo_codes', 'cb_menu'],
            default => null,
        };
        if ($gatedFeature !== null && ! $this->requirePlanFeature($user, $gatedFeature[0], $gatedFeature[1])) {
            return;
        }

        if (in_array($action, ['edit_lessons', 'sales', 'automation', 'ext_orders'], true)) {
            if (preg_match('/^([0-9]{1,18})\.([0-9]{1,7})$/D', $argument, $matches)) {
                $course = (int) $matches[1];
                $page = (int) $matches[2];
                if ($action === 'edit_lessons') {
                    $this->adminLessons($user, $course, $page);
                } elseif ($action === 'sales') {
                    $this->sales($user, $course, $page);
                } elseif ($action === 'ext_orders') {
                    $this->externalOrders($user, $course, $page);
                } else {
                    $this->automations($user, $course, $page);
                }
            }

            return;
        }

        match ($action) {
            'admin' => $this->adminList($user),
            'courses' => $this->coursesList($user, min($id, 1_000_000)),
            'products' => $this->productsList($user, min($id, 1_000_000)),
            'new_product' => $this->beginProductCreate($user),
            'admin_product' => $this->productCard($user, $id),
            'prod_email' => $this->productEmailSettings($user, $argument),
            'prod_toggle' => $this->toggleProductStatus($user, $id),
            'prod_media_add' => $this->beginProductMedia($user, $id),
            'prod_media_del' => $this->deleteProductMedia($user, $id),
            'prod_desc_add' => $this->beginProductDescription($user, $id),
            'prod_desc_del' => $this->deleteProductDescription($user, $id),
            'prod_rename' => $this->beginProductRename($user, $id),
            'prod_preview' => $this->previewProduct($user, $id),
            'prod_delete' => $this->confirmProductDelete($user, $id, false),
            'prod_delete_yes' => $this->confirmProductDelete($user, $id, true),
            'prod_resources' => $this->productResourcesPair($user, $argument),
            'prod_res_new' => $this->beginProductResourceCreate($user, $id),
            'prod_res_quick' => $this->quickAddProductLesson($user, $id),
            'prod_res_community' => $this->beginProductCommunityAttach($user, $id),
            'check_community' => $this->checkProductCommunity($user, $id),
            'prod_res_link' => $this->productResourcesLinkPair($user, $argument),
            'prod_res_toggle' => $this->toggleProductResource($user, $argument),
            'prod_tariffs' => $this->productTariffs($user, $argument),
            'prod_tariff_new' => $this->beginTariffCreate($user, $argument),
            'prod_tariff_kind' => $this->chooseTariffKind($user, $argument),
            'prod_tariff_cur' => $this->chooseTariffCurrency($user, $argument),
            'prod_tariff_days' => $this->chooseTariffDaysPreset($user, $argument),
            'prod_tariff' => $this->tariffCard($user, $id),
            'tariff_edit' => $this->beginTariffEdit($user, $argument),
            'tariff_cur' => $this->editTariffCurrencyMenu($user, $id),
            'tariff_cur_set' => $this->setTariffCurrency($user, $argument),
            'tariff_folder' => $this->tariffFolderMenu($user, $id),
            'tariff_folder_set' => $this->setTariffFolder($user, $argument),
            'tariff_vis' => $this->tariffVisibilityMenu($user, $id),
            'tariff_vis_set' => $this->setTariffVisibility($user, $argument),
            'tariff_vis_tag' => $this->selectTariffVisibilityTag($user, $argument),
            'tariff_toggle' => $this->toggleTariffEnabled($user, $id),
            'tariff_ext' => $this->tariffExternalCatalogMenu($user, $id),
            'tariff_ext_set' => $this->beginTariffExternalProduct($user, $argument),
            'tariff_orders' => $this->tariffOrdersPair($user, $argument),
            'tariff_del' => $this->confirmTariffDelete($user, $id, false),
            'tariff_del_yes' => $this->confirmTariffDelete($user, $id, true),
            'tariff_res' => $this->tariffResourcesPair($user, $argument),
            'tariff_res_toggle' => $this->toggleTariffResource($user, $argument),
            'tariff_res_all' => $this->resetTariffResources($user, $id),
            'tariff_pay' => $this->tariffPaymentsPair($user, $argument),
            'tariff_pay_toggle' => $this->toggleTariffPaymentMethod($user, $argument),
            'prod_folder_new' => $this->beginFolderCreate($user, $id),
            'prod_folder_rename' => $this->beginFolderRename($user, $id),
            'prod_folder_del' => $this->deleteTariffFolder($user, $id),
            'prod_notify' => $this->productNotificationsPair($user, $argument),
            'prod_notify_card' => $this->productNotificationCard($user, $id),
            'prod_notify_edit' => $this->beginNotificationMessage($user, $id),
            'prod_notify_del_media' => $this->deleteNotificationMedia($user, $id),
            'prod_notify_days' => $this->beginNotificationDays($user, $id),
            'prod_notify_toggle' => $this->toggleProductNotification($user, $id),
            'prod_notify_preview' => $this->previewProductNotification($user, $id),
            'prod_notify_del' => $this->deleteProductNotification($user, $id),
            'prod_notify_new' => $this->beginNotificationCreate($user, $id),
            'prod_notify_type' => $this->chooseNotificationTrigger($user, $argument),
            'new_course' => $this->beginCourse($user, null),
            'admin_course' => $this->adminCourse($user, $id),
            'rename_course' => $this->beginCourseFieldEdit($user, $id, 'title'),
            'desc_course' => $this->beginCourseFieldEdit($user, $id, 'description'),
            'del_course' => $this->confirmCourseDelete($user, $id, false),
            'del_course_yes' => $this->confirmCourseDelete($user, $id, true),
            'new_lesson' => $this->beginLesson($user, $id, null),
            'edit_lesson' => $this->editLesson($user, $id),
            'refund_info', 'refund_confirm' => $this->refund($user, $id, $action === 'refund_confirm'),
            'settings' => $this->chatBotsMenu($user),
            'new_rule' => $this->newRule($user, $id),
            'rule_info' => $this->ruleInfo($user, $id),
            'rule_on', 'rule_off' => $this->toggleRule($user, $id, $action === 'rule_on'),
            'rule_del' => $this->confirmRuleDelete($user, $id, false),
            'rule_del_yes' => $this->confirmRuleDelete($user, $id, true),
            'broadcast' => $this->broadcasts($user, min($id, 1_000_000)),
            'broadcast_lang' => $this->selectBroadcastLang($user, $argument),
            'broadcast_tag' => $this->selectBroadcastTag($user, $argument),
            'broadcast_course' => $this->selectBroadcastCourse($user, $argument),
            'broadcast_tariff' => $this->handleBroadcastTariffAction($user, $argument),
            'broadcast_media' => $this->handleBroadcastMediaAction($user, $argument),
            'broadcast_btn' => $this->handleBroadcastButtonAction($user, $argument),
            'broadcast_form' => $this->handleBroadcastFormAction($user, $argument),
            'broadcast_send' => $this->confirmBroadcast($user, $argument),
            'broadcast_info', 'broadcast_stop' => $this->broadcastInfo($user, $id, $action === 'broadcast_stop'),
            'support_team' => $this->supportTeam($user, min($id, 1_000_000)),
            'support_add' => $this->beginSupportAgent($user),
            'support_remove' => $this->removeSupportAgent($user, $id),
            'ext_cfg' => $this->checkoutSettings($user),
            'ps_list' => $this->checkoutSettings($user, min($id, 1_000_000)),
            'ps_add' => $this->addPaymentSystemMenu($user),
            'ps_cat' => $this->paymentCategoryMenu($user, $argument),
            'ps_create' => $this->createPaymentSystem($user, $argument),
            'ps_view' => $this->paymentSystemCard($user, $id),
            'ps_rename' => $this->beginPaymentSystemRename($user, $id),
            'ps_stars_rate' => $this->beginPaymentSystemStarsRate($user, $id),
            'ps_stars_rate_reset' => $this->resetPaymentSystemStarsRate($user, $id),
            'ps_details' => $this->beginPaymentSystemDetails($user, $id),
            'ps_token' => $this->beginCryptoBotTokenEdit($user, $id),
            'ps_keys' => $this->beginProviderKeysEdit($user, $id),
            'ps_media_add' => $this->beginPaymentSystemMedia($user, $id),
            'ps_media_del' => $this->deletePaymentSystemMedia($user, $id),
            'ps_preview' => $this->previewPaymentSystem($user, $id),
            'ps_cur_new' => $this->pickManualPaymentCurrency($user, $argument),
            'ps_cur_del' => $this->deletePaymentSystemCurrency($user, $id),
            'ps_cur_del_pick' => $this->pickDeletePaymentSystemCurrency($user, $argument),
            'ps_cur_add' => $this->addPaymentSystemCurrency($user, $id),
            'ps_cur_add_pick' => $this->pickAddPaymentSystemCurrency($user, $argument),
            'ps_del' => $this->deletePaymentSystem($user, $id, false),
            'ps_del_yes' => $this->deletePaymentSystem($user, $id, true),
            'manual_order' => $this->manualOrderCard($user, $id),
            'manual_ok' => $this->reviewManualOrder($user, $id, true),
            'manual_no' => $this->reviewManualOrder($user, $id, false),
            'crypto_order' => $this->cryptoOrderCard($user, $id),
            'coinpayments_order' => $this->coinpaymentsOrderCard($user, $id),
            'cryptomus_order' => $this->cryptomusOrderCard($user, $id),
            'stripe_order' => $this->stripeOrderCard($user, $id),
            'wayforpay_order' => $this->wayforpayOrderCard($user, $id),
            'paypal_order' => $this->paypalOrderCard($user, $id),
            'freedompay_kz_order' => $this->freedompayKzOrderCard($user, $id),
            'freedompay_kg_order' => $this->freedompayKgOrderCard($user, $id),
            'freedompay_uz_order' => $this->freedompayUzOrderCard($user, $id),
            'yoomoney_order' => $this->yoomoneyOrderCard($user, $id),
            'robokassa_kz_order' => $this->robokassaKzOrderCard($user, $id),
            'ext_order', 'ext_revoke', 'ext_confirm', 'ext_manual_ok', 'ext_manual_no', 'ext_manual_paid', 'ext_manual_reject' => $this->externalOrder($user, $id, $action),
            'cb_menu' => $this->chatBotMenu($user),
            'cb_bots' => $this->chatBotsMenu($user),
            'cb_lang' => $this->languageSettingsMenu($user),
            'cb_lang_set' => $this->selectSellingLanguage($user, $argument),
            'cb_lang_ask' => $this->toggleAskLanguage($user, $argument),
            'cb_tz' => $this->timezoneMenu($user),
            'cb_tz_set' => $this->selectTimezone($user, $argument),
            'cb_tz_input' => $this->beginTimezoneInput($user),
            'cb_msgs' => $this->botMessagesMenu($user, $argument),
            'cb_msg_slot' => $this->botMessageSlotCard($user, $argument),
            'cb_msg_edit' => $this->beginCustomMessage($user, $argument),
            'cb_msg_reset' => $this->resetBotMessage($user, $argument),
            'cb_msg_del_media' => $this->deleteBotMessageMedia($user, $argument),
            'cb_msg_preview' => $this->previewBotMessage($user, $argument),
            'cb_msg_required' => $this->toggleOrderEmailRequired($user, $argument),
            'cb_msg_toggle' => $this->toggleBotMessageSlot($user, $argument),
            'cb_msg_delay' => $this->beginTariffPlansDelay($user, $argument),
            'cb_msg_delay_set' => $this->selectTariffPlansDelay($user, $argument),
            'cb_utm' => $this->utmList($user, min($id, 1_000_000)),
            'cb_utm_new' => $this->beginUtmCreate($user),
            'cb_utm_target' => $this->selectUtmTarget($user, $id),
            'cb_utm_info' => $this->utmInfo($user, $id),
            'cb_utm_del' => $this->deleteUtmLink($user, $id),
            'cb_protect' => $this->protectContentMenu($user),
            'cb_protect_toggle' => $this->toggleProtectContent($user, $argument),
            'cb_sub' => $this->requiredSubscriptionMenu($user),
            'cb_sub_toggle' => $this->toggleRequiredSubscription($user, $argument),
            'cb_sub_add' => $this->beginAddRequiredChat($user),
            'cb_sub_res' => $this->requiredSubscriptionResourcePicker($user, min($id, 1_000_000)),
            'cb_sub_pick' => $this->toggleRequiredResourceChat($user, $argument),
            'cb_sub_del' => $this->deleteRequiredChat($user, $argument),
            'cb_ref' => $this->referralStub($user),
            'cb_forms' => $this->formsList($user, min($id, 1_000_000)),
            'cb_form_new' => $this->beginFormCreate($user),
            'cb_form_info' => $this->formInfo($user, $id),
            'cb_form_media' => $this->beginFormMedia($user, $id),
            'cb_form_del_media' => $this->deleteFormMedia($user, $id),
            'cb_form_preview' => $this->previewForm($user, $id),
            'cb_form_q_text' => $this->beginFormQuestion($user, $id, 'text'),
            'cb_form_q_choice' => $this->beginFormQuestion($user, $id, 'choice'),
            'cb_form_stats' => $this->formStats($user, $argument),
            'cb_form_export' => $this->exportFormStatsTxt($user, $id),
            'cb_form_toggle' => $this->toggleForm($user, $id),
            'cb_form_del' => $this->deleteForm($user, $id),
            'cb_gift' => $this->giftSettingsMenu($user),
            'cb_gift_toggle' => $this->toggleGifts($user, $argument),
            'cb_donate' => $this->donateSettingsMenu($user),
            'cb_donate_toggle' => $this->toggleDonations($user, $argument),
            'cb_donate_amounts' => $this->beginDonateAmounts($user),
            'cb_donate_cur' => $this->donateCurrencyMenu($user),
            'cb_donate_cur_set' => $this->selectDonateCurrency($user, $argument),
            'cb_donate_ps' => $this->donatePaymentSystemsMenu($user),
            'cb_donate_ps_toggle' => $this->toggleDonatePaymentSystem($user, $id),
            'cb_donate_msg' => $this->donateMessageMenu($user),
            'cb_donate_msg_text' => $this->beginDonateMessageText($user),
            'cb_donate_msg_reset' => $this->resetDonateMessageText($user),
            'cb_donate_msg_media' => $this->beginDonateMessageMedia($user),
            'cb_donate_msg_del_media' => $this->deleteDonateMessageMedia($user),
            'cb_donate_msg_preview' => $this->previewDonateMessage($user),
            'cb_promo' => $this->promoList($user, min($id, 1_000_000)),
            'cb_promo_new' => $this->beginPromoCreate($user),
            'cb_promo_target' => $this->handlePromoTargetAction($user, $argument),
            'cb_promo_tariffs' => $this->promoTariffsPair($user, $argument),
            'cb_promo_tariff_toggle' => $this->togglePromoTariff($user, $argument),
            'cb_promo_tariffs_all' => $this->resetPromoTariffs($user, $id),
            'cb_promo_info' => $this->promoInfo($user, $id),
            'cb_promo_toggle' => $this->togglePromo($user, $id),
            'cb_promo_del' => $this->deletePromo($user, $id),
            'cb_display' => $this->displayStyleMenu($user),
            'cb_display_set' => $this->selectDisplayStyle($user, $argument),
            'pa' => $this->projectAdministration($user, $argument),
            'stats' => $this->showStatistics($user, $argument !== '' ? $argument : 'month'),
            'stats_custom' => $this->beginStatisticsCustomPeriod($user),
            'stats_export' => $this->exportStatisticsExcel($user, $argument !== '' ? $argument : 'month'),
            default => null,
        };
    }

    private function adminList(int $user): void
    {
        $this->saveSession($user, null);
        $buttons = [
            [$this->button($this->adminUi($user, 'btn_products'), 'products:0')],
            [$this->button($this->adminUi($user, 'btn_chatbot'), 'cb_menu'), $this->button($this->adminUi($user, 'btn_payment_systems'), 'ext_cfg')],
            [$this->button($this->adminUi($user, 'btn_automation'), 'automation:0.0'), $this->button($this->adminUi($user, 'btn_support_team'), 'support_team:0')],
        ];
        if ($this->control === null) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_support_inbox'), 'support_inbox:0')];
        }
        if ($this->project !== null) {
            if (isset($this->projectMeta['manager_id'])) {
                $buttons = [
                    [$this->button($this->adminUi($user, 'btn_statistics'), 'stats:month')],
                    [$this->button($this->adminUi($user, 'pa_title'), 'pa')],
                ];
            } else {
                $buttons[] = [
                    $this->button($this->adminUi($user, 'btn_statistics'), 'stats:month'),
                    $this->button($this->adminUi($user, 'pa_title'), 'pa'),
                ];
                $buttons[] = [$this->button($this->adminUi($user, 'btn_project_settings'), 'project_settings')];
            }
        } else {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_statistics'), 'stats:month')];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_home'), 'menu')];
        $cabinet = $this->adminUi($user, 'admin_cabinet_title');
        if (isset($this->projectMeta['manager_id'])) {
            $cabinet = $this->adminUi($user, 'pa_role');
        }
        $text = $cabinet;
        $entities = null;
        if ($this->project !== null) {
            if (! $this->hasBot()) {
                $header = $this->adminUi($user, 'project_header_no_bot', ['name' => $this->projectTitle()]);
            } elseif (($this->projectMeta['name'] ?? '') !== '') {
                $header = $this->adminUi($user, 'project_header_bot', ['name' => $this->projectTitle(), 'username' => $this->botUsername()]);
            } else {
                $header = '🤖 @'.$this->botUsername();
            }
            $text = "{$header}\n\n{$cabinet}";
            $cabinetTitle = explode("\n", $cabinet, 2)[0];
            $entity = TelegramApi::boldLineEntity($text, $cabinetTitle);
            $entities = $entity !== null ? [$entity] : [];
        }
        $this->send($user, $text, $buttons, entities: $entities);
    }

    private function productResourcesPair(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            $this->productResources($user, (int) $match[1], (int) $match[2]);
        }
    }

    private function productResourcesLinkPair(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            $this->productResourcesLink($user, (int) $match[1], (int) $match[2]);
        }
    }

    private function productNotificationsPair(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            $this->productNotifications($user, (int) $match[1], (int) $match[2]);
        }
    }

    private function tariffOrdersPair(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            $this->tariffOrders($user, (int) $match[1], (int) $match[2]);
        }
    }

    private function tariffResourcesPair(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            $this->tariffResources($user, (int) $match[1], (int) $match[2]);
        }
    }

    private function tariffPaymentsPair(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            $this->tariffPayments($user, (int) $match[1], (int) $match[2]);
        }
    }

    /** Show the courses section with creation button and existing courses. */
    private function coursesList(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $courses = $this->query(
            'SELECT * FROM {{read:courses}} ORDER BY id DESC LIMIT ? OFFSET ?',
            [$limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button($this->adminUi($user, 'btn_create_course'), 'new_course')]];
        foreach (array_slice($courses, 0, BotConfig::PAGE) as $course) {
            $buttons[] = [$this->button($this->resourceButtonLabel($course, false, false), "admin_course:{$course['id']}")];
        }
        $this->send(
            $user,
            $this->adminUi($user, 'courses_screen'),
            $this->pages($user, $buttons, 'courses:', $page, count($courses) === $limit, [$this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')], true),
        );
    }

    private function adminCourse(int $user, int $id): void
    {
        $this->saveSession($user, null);
        $course = $this->getCourse($id);
        if (! $course) {
            $this->productsList($user, 0);

            return;
        }
        $lessons = $this->row('SELECT COUNT(*) AS count FROM {{read:lessons}} WHERE course_id = ?', [$id])['count'];
        $students = $this->row('SELECT COUNT(*) AS count FROM {{read:active_access}} WHERE course_id = ?', [$id])['count'];
        $products = $this->row('SELECT COUNT(*) AS count FROM {{read:product_resources}} WHERE course_id = ?', [$id])['count'];
        $ownerProductId = (int) ($course['product_id'] ?? 0);
        if ($ownerProductId <= 0) {
            $ownerProductId = (int) ($this->row('SELECT product_id FROM {{read:product_resources}} WHERE course_id = ? LIMIT 1', [$id])['product_id'] ?? 0);
        }
        $backRow = $ownerProductId > 0
            ? [$this->button($this->adminUi($user, 'btn_to_product_resources'), "prod_resources:{$ownerProductId}.0"), $this->button($this->adminUi($user, 'btn_to_product_card'), "admin_product:{$ownerProductId}")]
            : [$this->button($this->adminUi($user, 'btn_to_products'), 'products:0'), $this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')];
        if (! empty($course['chat_id'])) {
            $chatId = (int) $course['chat_id'];
            $publicId = trim((string) ($course['public_id'] ?? ''));
            if ($publicId === '') {
                $publicId = $this->generatePublicId('cha_', 'courses');
                $this->query('UPDATE bot_courses SET public_id = ? WHERE {{store}} = store_id AND id = ?', [$publicId, $id]);
            }
            $invite = $this->ensureManagedChatInvite($chatId) ?: $this->adminUi($user, 'pay_ps_none');
            $kindLabel = $this->adminUi($user, ($course['chat_type'] ?? '') === 'channel' ? 'community_kind_channel' : 'community_kind_group');
            $header = $this->project !== null
                ? $this->adminUi($user, 'product_project_line', ['name' => $this->projectTitle()])."\n\n"
                : '';
            $text = $header.$this->adminUi($user, 'community_course_card', [
                'kind' => $kindLabel,
                'title' => $course['title'],
                'public_id' => $publicId,
                'chat_id' => $chatId,
                'invite' => $invite,
            ]);
            $entities = [];
            foreach ([
                $this->adminUi($user, 'community_lbl_project'),
                $this->adminUi($user, 'community_lbl_resource'),
                $this->adminUi($user, 'product_info_heading'),
            ] as $boldLabel) {
                $entity = TelegramApi::inlineEntity($text, $boldLabel, 'bold');
                if ($entity !== null) {
                    $entities[] = $entity;
                }
            }
            foreach ([
                '— '.$this->adminUi($user, 'community_lbl_id') => $this->adminUi($user, 'community_lbl_id'),
                '— '.$this->adminUi($user, 'community_lbl_telegram_id') => $this->adminUi($user, 'community_lbl_telegram_id'),
                '— '.$this->adminUi($user, 'community_lbl_link') => $this->adminUi($user, 'community_lbl_link'),
            ] as $lineNeedle => $italicLabel) {
                $lineEntity = TelegramApi::inlineEntity($text, $lineNeedle);
                if ($lineEntity === null) {
                    continue;
                }
                $prefixLen = mb_strlen(mb_convert_encoding('— ', 'UTF-16BE', 'UTF-8'), '8bit') / 2;
                $labelLen = mb_strlen(mb_convert_encoding($italicLabel, 'UTF-16BE', 'UTF-8'), '8bit') / 2;
                $entities[] = ['offset' => $lineEntity['offset'] + (int) $prefixLen, 'length' => (int) $labelLen, 'type' => 'italic'];
            }
            $backAction = $ownerProductId > 0 ? "prod_resources:{$ownerProductId}.0" : 'products:0';
            $buttons = [
                [$this->button($this->adminUi($user, 'btn_community_check'), "check_community:{$id}")],
                [
                    $this->button($this->adminUi($user, 'btn_prod_rename'), "rename_course:{$id}"),
                    $this->button($this->adminUi($user, 'btn_prod_delete'), "del_course:{$id}"),
                ],
                [$this->button($this->adminUi($user, 'btn_back'), $backAction)],
            ];
            $this->send($user, $text, $buttons, entities: $entities ?: null);

            return;
        }
        $text = $this->adminUi($user, 'course_card', [
            'title' => $course['title'],
            'id' => $id,
            'lessons' => $lessons,
            'students' => $students,
            'products' => $products,
        ]);
        $buttons = [
            [$this->button($this->adminUi($user, 'btn_add_lesson'), "new_lesson:{$id}")],
            [$this->button($this->adminUi($user, 'btn_edit_lessons'), "edit_lessons:{$id}.0")],
            [$this->button($this->adminUi($user, 'btn_prod_rename'), "rename_course:{$id}"), $this->button($this->adminUi($user, 'btn_course_desc'), "desc_course:{$id}")],
            [$this->button($this->adminUi($user, 'btn_course_actions'), "automation:{$id}.0"), $this->button($this->adminUi($user, 'btn_prod_delete'), "del_course:{$id}")],
            $backRow,
        ];
        $this->send($user, $text, $buttons);
    }

    private function adminLessons(int $user, int $id, int $page): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $lessons = $this->query(
            'SELECT * FROM {{read:lessons}} WHERE course_id = ? ORDER BY delay_days, id LIMIT ? OFFSET ?',
            [$id, $limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [];
        foreach (array_slice($lessons, 0, BotConfig::PAGE) as $lesson) {
            $buttons[] = [$this->button($this->adminUi($user, 'lesson_row', ['days' => $lesson['delay_days'], 'title' => $lesson['title']]), "edit_lesson:{$lesson['id']}")];
        }
        $this->send($user, $this->adminUi($user, $lessons ? 'lessons_choose' : 'lessons_empty'),
            $this->pages($user, $buttons, "edit_lessons:{$id}.", $page, count($lessons) === $limit, [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")], true));
    }

    private function publish(int $user, int $id, bool $published): void
    {
        $course = $this->getCourse($id);
        if (! $course) {
            $this->productsList($user, 0);

            return;
        }
        if ($published) {
            if (! $this->row('SELECT id FROM {{read:lessons}} WHERE course_id = ? LIMIT 1', [$id])) {
                $this->send($user, $this->adminUi($user, 'publish_need_lesson'), [
                    [$this->button($this->adminUi($user, 'btn_add_lesson'), "new_lesson:{$id}")],
                    [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")],
                ]);

                return;
            }
            if ($course['stars'] && ! $this->paymentsEnabled()) {
                $this->send($user, $this->adminUi($user, 'publish_stars_disabled'), [
                    [$this->button($this->adminUi($user, 'btn_payment_systems'), 'ext_cfg')],
                    [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")],
                ]);

                return;
            }
        }
        $this->query('UPDATE bot_courses SET published = ? WHERE {{store}} = store_id AND id = ?', [(int) $published, $id]);
        $this->adminCourse($user, $id);
    }

    private function share(int $user, int $id): void
    {
        $course = $this->getCourse($id);
        if (! $course || ! $course['published']) {
            $this->adminCourse($user, $id);

            return;
        }
        if (! $this->hasBot()) {
            $this->sendBotRequired($user, "admin_course:{$id}");

            return;
        }
        $username = $this->botUsername();
        if ($username === '') {
            $this->sendBotRequired($user, "admin_course:{$id}");

            return;
        }
        $this->send($user, $this->adminUi($user, 'course_share', ['url' => $this->telegramStartLink($username, "course_{$id}")]), [
            [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")],
        ]);
    }

    private function botSettingLabels(int $user): array
    {
        $labels = [];
        foreach (BotLocale::NAMES as $locale => $name) {
            $labels['welcome_'.$locale] = $this->adminUi($user, 'setting_welcome', ['name' => $name]);
        }
        foreach (['default_language', 'ask_language', 'support', 'terms'] as $name) {
            $labels[$name] = $this->adminUi($user, 'setting_'.$name);
        }

        return $labels;
    }

    private function settingReturnAction(string $name): string
    {
        return match ($name) {
            'support' => 'support_team:0',
            'default_language', 'ask_language' => 'cb_lang',
            'terms' => 'cb_msgs:menu',
            default => 'cb_msgs:welcome',
        };
    }

    private function beginSetting(int $user, string $name): void
    {
        $labels = $this->botSettingLabels($user);
        if (! $this->canManageInChat($user) || ! isset($labels[$name])) {
            return;
        }
        $prompt = match ($name) {
            'default_language' => $this->adminUi($user, 'setting_prompt_lang', ['codes' => implode(', ', array_keys(BotLocale::NAMES))]),
            'ask_language' => $this->adminUi($user, 'setting_prompt_ask_lang'),
            'support' => $this->adminUi($user, 'setting_prompt_support'),
            'terms' => $this->adminUi($user, 'setting_prompt_terms'),
            default => $this->adminUi($user, 'setting_prompt_welcome'),
        };
        $this->saveSession($user, ['type' => 'setting', 'name' => $name]);
        $this->send($user, $labels[$name]."\n\n".$prompt, [[$this->button($this->adminUi($user, 'btn_cancel'), $this->settingReturnAction($name))]]);
    }

    private function settingInput(int $user, string $name, string $value): void
    {
        $value = $value === '-' ? '' : $value;
        if ($name === 'support') {
            $value = ltrim($value, '@');
        }
        $valid = match ($name) {
            'default_language' => BotLocale::supports($value),
            'ask_language' => in_array($value, ['0', '1'], true),
            'support' => $value === '' || preg_match('/^[A-Za-z0-9_]{4,32}$/D', $value),
            'terms' => $value === '' || BotConfig::https($value),
            default => mb_strlen($value) <= 4096,
        };
        if (! $valid) {
            $this->send($user, $this->adminUi($user, 'setting_invalid'));

            return;
        }
        $this->setSetting($name, $value);
        match ($name) {
            'support' => $this->supportTeam($user, 0),
            'default_language', 'ask_language' => $this->languageSettingsMenu($user),
            'terms' => $this->botMessagesMenu($user, 'menu'),
            default => $this->botMessagesMenu($user, 'welcome'),
        };
    }

    private function saveSession(int $user, ?array $data): void
    {
        if ($data === null) {
            $this->query('DELETE FROM bot_admin_sessions WHERE {{store}} = store_id AND user_id = ?', [$user]);

            return;
        }
        $this->query(
            'INSERT INTO bot_admin_sessions (store_id, user_id, data) VALUES ({{store}}, ?, ?) ON CONFLICT(store_id, user_id) DO UPDATE SET data = excluded.data',
            [$user, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );
    }

    private function beginCourse(int $user, ?array $course, int $productId = 0): void
    {
        if ($course === []) {
            $productId > 0 ? $this->productResources($user, $productId, 0) : $this->coursesList($user, 0);

            return;
        }
        $this->prompt(
            $user,
            ['type' => 'course', 'id' => $course['id'] ?? 0, 'product_id' => $productId, 'step' => 'title'],
            $this->adminUi($user, $productId > 0 ? 'res_prompt_title' : 'course_prompt_title'),
        );
    }

    private function beginCourseFieldEdit(int $user, int $id, string $field): void
    {
        $course = $this->getCourse($id);
        if (! $course || ! in_array($field, ['title', 'description'], true)) {
            return;
        }
        $this->saveSession($user, ['type' => 'course_field', 'course_id' => $id, 'field' => $field]);
        $titleKey = ! empty($course['chat_id']) ? 'community_rename_prompt' : 'course_prompt_title';
        $prompt = $this->adminUi($user, $field === 'title' ? $titleKey : 'course_prompt_desc');
        $this->send($user, $prompt, [
            [$this->button($this->adminUi($user, 'btn_cancel'), "admin_course:{$id}")],
        ]);
    }

    private function saveCourseFieldEdit(int $user, array $session, string $text): void
    {
        $id = (int) ($session['course_id'] ?? 0);
        $field = (string) ($session['field'] ?? '');
        if (! $this->getCourse($id)) {
            $this->saveSession($user, null);

            return;
        }
        if ($field === 'title') {
            if ($text === '' || mb_strlen($text) > 40 || str_contains($text, "\n")) {
                $this->send($user, $this->adminUi($user, 'prompt_title_invalid'));

                return;
            }
            $this->query('UPDATE bot_courses SET title = ? WHERE {{store}} = store_id AND id = ?', [$text, $id]);
        } elseif ($field === 'description') {
            if ($text === '' || mb_strlen($text) > 1500) {
                $this->send($user, $this->adminUi($user, 'course_desc_invalid'));

                return;
            }
            $this->query('UPDATE bot_courses SET description = ? WHERE {{store}} = store_id AND id = ?', [$text, $id]);
        }
        $this->saveSession($user, null);
        $this->adminCourse($user, $id);
    }

    private function confirmCourseDelete(int $user, int $id, bool $confirmed): void
    {
        $course = $this->getCourse($id);
        if (! $course) {
            $this->productsList($user, 0);

            return;
        }
        if (! $confirmed) {
            $confirmKey = ! empty($course['chat_id']) ? 'community_delete_confirm' : 'course_delete_confirm';
            $this->send($user, $this->adminUi($user, $confirmKey, ['title' => $course['title']]), [
                [$this->button($this->adminUi($user, 'btn_confirm_delete'), "del_course_yes:{$id}")],
                [$this->button($this->adminUi($user, 'btn_cancel'), "admin_course:{$id}")],
            ]);

            return;
        }
        $ownerProductId = (int) ($course['product_id'] ?? 0);
        $chatId = ! empty($course['chat_id']) ? (int) $course['chat_id'] : null;
        $this->transaction(function () use ($id, $chatId): void {
            $this->query('DELETE FROM bot_tariff_resources WHERE {{store}} = store_id AND course_id = ?', [$id]);
            $this->query('DELETE FROM bot_product_resources WHERE {{store}} = store_id AND course_id = ?', [$id]);
            $this->query('DELETE FROM bot_progress WHERE {{store}} = store_id AND lesson_id IN (SELECT id FROM {{read:lessons}} WHERE course_id = ?)', [$id]);
            $this->query('DELETE FROM bot_notifications WHERE {{store}} = store_id AND lesson_id IN (SELECT id FROM {{read:lessons}} WHERE course_id = ?)', [$id]);
            $this->query('DELETE FROM bot_lessons WHERE {{store}} = store_id AND course_id = ?', [$id]);
            $this->query('DELETE FROM bot_managed_access WHERE {{store}} = store_id AND course_id = ?', [$id]);
            $this->query('DELETE FROM bot_access_grants WHERE {{store}} = store_id AND course_id = ?', [$id]);
            $this->query('DELETE FROM bot_enrollments WHERE {{store}} = store_id AND course_id = ?', [$id]);
            $this->query('DELETE FROM bot_courses WHERE {{store}} = store_id AND id = ?', [$id]);
            if ($chatId !== null && ! $this->row('SELECT 1 FROM {{read:courses}} WHERE chat_id = ? LIMIT 1', [$chatId])) {
                $this->query('DELETE FROM bot_managed_chats WHERE {{store}} = store_id AND chat_id = ?', [$chatId]);
            }
        });
        $ownerProductId > 0 ? $this->productResources($user, $ownerProductId, 0) : $this->productsList($user, 0);
    }

    private function editLesson(int $user, int $id): void
    {
        $lesson = $this->row('SELECT * FROM {{read:lessons}} WHERE id = ?', [$id]);
        if ($lesson) {
            $this->beginLesson($user, $lesson['course_id'], $lesson);
        }
    }

    private function beginLesson(int $user, int $course, ?array $lesson): void
    {
        if (! $this->getCourse($course)) {
            $this->coursesList($user, 0);

            return;
        }
        $this->prompt($user, [
            'type' => 'lesson', 'id' => $lesson['id'] ?? 0, 'course' => $course, 'step' => 'title',
        ], $this->adminUi($user, 'lesson_prompt_title'));
    }

    private function prompt(int $user, array $session, string $text): void
    {
        $this->saveSession($user, $session);
        $course = $session['course'] ?? $session['id'];
        $productId = (int) ($session['product_id'] ?? 0);
        $action = $course
            ? "admin_course:{$course}"
            : ($productId > 0 ? "prod_resources:{$productId}.0" : 'products:0');
        $this->send($user, $text, [[$this->button($this->adminUi($user, 'btn_cancel'), $action)]]);
    }

    private function advance(int $user, array $session, array $values, string $next, string $text): void
    {
        $this->prompt($user, array_replace($session, $values, ['step' => $next]), $text);
    }

    private function adminInput(int $user, array $message, array $session, ?array $content = null): void
    {
        $text = trim($message['text'] ?? '');
        $handled = match ($session['type'] ?? '') {
            'product_create' => fn () => $this->saveNewProduct($user, $text),
            'prod_media' => fn () => $this->saveProductMedia($user, $session, $message, $content),
            'prod_desc' => fn () => $this->saveProductDescription($user, (int) ($session['product_id'] ?? 0), $text),
            'prod_rename' => fn () => $this->saveProductRename($user, (int) ($session['product_id'] ?? 0), $text),
            'tariff_create' => fn () => $this->tariffInput($user, $session, $text),
            'tariff_edit' => fn () => $this->tariffEditInput($user, $session, $text),
            'tariff_vis_tag' => fn () => $this->saveTariffVisibilityTagInput($user, $session, $text),
            'tariff_ext_product' => fn () => $this->saveTariffExternalProduct($user, $session, $text),
            'folder_create', 'folder_rename' => fn () => $this->saveFolderTitle($user, $session, $text),
            'prod_notify_msg' => fn () => $this->saveNotificationMessage($user, $session, $message, $content),
            'prod_notify_days' => fn () => $this->saveNotificationDays($user, (int) ($session['notification_id'] ?? 0), $text),
            'prod_notify_create' => fn () => $this->notificationCreateInput($user, $session, $text),
            'course_field' => fn () => $this->saveCourseFieldEdit($user, $session, $text),
            'prod_res_community' => fn () => $this->saveProductCommunity($user, $session, $text),
            'support_agent' => fn () => $this->saveSupportAgent($user, $text),
            'ps_rename' => fn () => $this->savePaymentSystemTitle($user, $session, $text),
            'ps_stars_rate' => fn () => $this->savePaymentSystemStarsRate($user, $session, $text),
            'ps_details' => fn () => $this->savePaymentSystemDetails($user, $session, $text),
            'ps_crypto_token' => fn () => $this->saveCryptoBotToken($user, $session, $message, $text),
            'ps_coinpayments_keys' => fn () => $this->saveCoinPaymentsCredentials($user, $session, $message, $text),
            'ps_cryptomus_keys' => fn () => $this->saveCryptomusCredentials($user, $session, $message, $text),
            'ps_stripe_keys' => fn () => $this->saveStripeCredentials($user, $session, $message, $text),
            'ps_wayforpay_keys' => fn () => $this->saveWayForPayCredentials($user, $session, $message, $text),
            'ps_paypal_keys' => fn () => $this->savePayPalCredentials($user, $session, $message, $text),
            'ps_freedompay_kz_keys' => fn () => $this->saveFreedomPayKzCredentials($user, $session, $message, $text),
            'ps_freedompay_kg_keys' => fn () => $this->saveFreedomPayKgCredentials($user, $session, $message, $text),
            'ps_freedompay_uz_keys' => fn () => $this->saveFreedomPayUzCredentials($user, $session, $message, $text),
            'ps_yoomoney_keys' => fn () => $this->saveYooMoneyCredentials($user, $session, $message, $text),
            'ps_robokassa_kz_keys' => fn () => $this->saveRobokassaKzCredentials($user, $session, $message, $text),
            'ps_media' => fn () => $this->savePaymentSystemMedia($user, $session, $message, $content),
            'ps_manual_create' => fn () => $this->manualPaymentCreateInput($user, $session, $text),
            'setting' => fn () => $this->settingInput($user, $session['name'], $text),
            'rule' => fn () => $this->ruleInput($user, $session, $text),
            'broadcast' => fn () => $this->broadcastInput($user, $session, $text, $content),
            'timezone' => fn () => $this->saveTimezoneInput($user, $text),
            'custom_msg' => fn () => $this->saveCustomMessage($user, $session, $message, $content),
            'custom_msg_delay' => fn () => $this->saveTariffPlansDelayInput($user, $session, $text),
            'required_chat' => fn () => $this->saveRequiredChat($user, $text),
            'utm' => fn () => $this->utmInput($user, $session, $text),
            'promo' => fn () => $this->promoInput($user, $session, $text),
            'donate_amounts' => fn () => $this->saveDonateAmounts($user, $text),
            'donate_msg_text' => fn () => $this->saveDonateMessageText($user, $text),
            'donate_msg_media' => fn () => $this->saveDonateMessageMedia($user, $message, $content),
            'form_create' => fn () => $this->saveNewForm($user, $text),
            'form_media' => fn () => $this->saveFormMedia($user, $session, $message, $content),
            'form_question' => fn () => $this->formQuestionInput($user, $session, $text),
            'pa' => fn () => $this->administrationInput($user, $session, $text),
            'stats_custom' => fn () => $this->handleStatisticsCustomPeriodInput($user, $text),
            default => null,
        };
        if ($handled !== null) {
            $handled();

            return;
        }
        $isCourse = $session['type'] === 'course';
        if ($session['step'] === 'title') {
            if ($text === '' || mb_strlen($text) > 40 || str_contains($text, "\n")) {
                $this->send($user, $this->adminUi($user, 'prompt_title_invalid'));

                return;
            }
            if ($isCourse) {
                $descPrompt = $this->adminUi($user, ($session['product_id'] ?? 0) > 0 ? 'res_prompt_desc' : 'course_prompt_desc');
                $this->advance($user, $session, ['title' => $text], 'description', $descPrompt);
            } else {
                $this->advance($user, $session, ['title' => $text], 'delay', $this->adminUi($user, 'lesson_prompt_delay'));
            }

            return;
        }

        if ($isCourse) {
            $this->courseInput($user, $session, $text);

            return;
        }
        if ($session['step'] === 'delay') {
            if (! ctype_digit($text) || (int) $text > 365) {
                $this->send($user, $this->adminUi($user, 'lesson_delay_invalid'));

                return;
            }
            $course = $this->getCourse($session['course']);
            if ($course['days'] && (int) $text >= $course['days']) {
                $this->send($user, $this->adminUi($user, 'lesson_delay_over', ['days' => $course['days']]));

                return;
            }
            $this->advance($user, $session, ['delay' => (int) $text], 'content', $this->adminUi($user, 'lesson_prompt_content'));

            return;
        }

        $content ??= $this->lessonContent($message);
        if ($content === null) {
            $this->send($user, $this->adminUi($user, 'lesson_content_invalid'));

            return;
        }
        $course = $this->getCourse($session['course']);
        if ($course['days'] && $session['delay'] >= $course['days']) {
            $this->advance($user, $session, [], 'delay', $this->adminUi($user, 'lesson_delay_changed'));

            return;
        }

        $fields = [$session['title'], $session['delay'], ...$content];
        if ($session['id']) {
            $this->query('UPDATE bot_lessons SET title = ?, delay_days = ?, kind = ?, file_id = ?, body = ? WHERE {{store}} = store_id AND id = ?',
                [...$fields, $session['id']]);
        } else {
            $this->query('INSERT INTO bot_lessons (store_id, id, title, delay_days, kind, file_id, body, course_id) VALUES ({{store}}, {{next:lessons}}, ?, ?, ?, ?, ?, ?)',
                [...$fields, $session['course']]);
        }
        $this->adminCourse($user, $session['course']);
    }

    private function courseInput(int $user, array $session, string $text): void
    {
        $id = (int) ($session['id'] ?? 0);
        if ($session['step'] === 'description') {
            if ($text === '' || mb_strlen($text) > 1500) {
                $this->send($user, $this->adminUi($user, 'course_desc_invalid'));

                return;
            }
            $this->saveCourse($user, $id, $session['title'], $text, 0, 0, (int) ($session['product_id'] ?? 0));

            return;
        }
    }

    /** Persist a newly created or updated resource/course record and show its card. */
    private function saveCourse(int $user, int $id, string $title, string $description, int $stars, int $days, int $productId = 0): void
    {
        $fields = [$title, $description, $stars, $days];
        if ($id) {
            $this->query('UPDATE bot_courses SET title = ?, description = ?, stars = ?, days = ? WHERE {{store}} = store_id AND id = ?', [...$fields, $id]);
        } else {
            $id = $this->transaction(function () use ($fields, $productId): int {
                $this->query(
                    'INSERT INTO bot_courses (store_id, id, product_id, title, description, stars, days) VALUES ({{store}}, {{next:courses}}, ?, ?, ?, ?, ?)',
                    [$productId > 0 ? $productId : null, ...$fields],
                );
                $courseId = (int) $this->database->lastInsertId();
                if ($productId > 0) {
                    $this->query(
                        'INSERT OR IGNORE INTO bot_product_resources (store_id, product_id, course_id) VALUES ({{store}}, ?, ?)',
                        [$productId, $courseId],
                    );
                }

                return $courseId;
            });
        }
        $this->adminCourse($user, $id);
    }

    private function lessonContent(array $message): ?array
    {
        if (isset($message['text']) && trim($message['text']) !== '') {
            return ['text', null, $message['text']];
        }
        if (! empty($message['photo'])) {
            return ['photo', end($message['photo'])['file_id'], $message['caption'] ?? ''];
        }
        foreach (['animation', 'video', 'audio', 'voice', 'document', 'video_note'] as $kind) {
            if (isset($message[$kind]['file_id'])) {
                return [$kind, $message[$kind]['file_id'], $message['caption'] ?? ''];
            }
        }

        return null;
    }
}
