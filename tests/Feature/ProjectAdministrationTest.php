<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use ZipArchive;

class ProjectAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private int $update = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bot.bot_token' => '123:example_key', 'bot.webhook_secret' => 'telegram-webhook-test-secret',
            'bot.project_key' => str_repeat('ab', 32), 'bot.admins' => '17', 'app.url' => 'https://bot.test',
            'bot.support' => 'jogos_support', 'bot.timezone' => 'UTC',
        ]);
        Http::fake([
            'api.telegram.org/*/getChatMember' => Http::response(['ok' => true, 'result' => ['status' => 'member']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        foreach ([41, 42, 43] as $user) {
            DB::table('bot_platform_authors')->insert(['user_id' => $user, 'lang' => 'ru']);
            DB::table('bot_subscribers')->insert(['store_id' => 0, 'user_id' => $user, 'username' => 'author'.$user]);
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $token = base64_encode($nonce.sodium_crypto_secretbox('994:test_token', $nonce, hex2bin(config('bot.project_key'))));
        DB::table('bot_stores')->insert(['id' => 1]);
        DB::table('bot_projects')->insert(['id' => 1, 'bot_id' => 994, 'name' => 'Flex Power', 'username' => 'flex_bot', 'token' => $token,
            'route' => str_repeat('a', 32), 'secret' => 'project_secret', 'enabled' => 1]);
        DB::table('bot_project_owners')->insert(['project_id' => 1, 'user_id' => 41]);
        DB::table('bot_subscribers')->insert(['store_id' => 1, 'user_id' => 501, 'username' => 'buyer', 'lang' => 'ru', 'started_at' => time()]);
        DB::table('bot_products')->insert(['store_id' => 1, 'id' => 1, 'public_id' => 'prt_example', 'title' => 'Gym', 'published' => 1, 'created_at' => time()]);
        DB::table('bot_courses')->insert(['store_id' => 1, 'id' => 1, 'title' => 'Chat', 'description' => '', 'stars' => 0, 'days' => 0, 'chat_id' => -100001, 'chat_type' => 'supergroup']);
        DB::table('bot_product_resources')->insert(['store_id' => 1, 'product_id' => 1, 'course_id' => 1]);
    }

    private function push(array $payload, bool $buyer = false): void
    {
        $this->postJson('/api/bot/telegram'.($buyer ? '?project='.str_repeat('a', 32) : ''), ['update_id' => ++$this->update] + $payload,
            ['X-Telegram-Bot-Api-Secret-Token' => $buyer ? 'project_secret' : config('bot.webhook_secret')])->assertNoContent();
    }

    private function click(string $action, int $user = 41): void
    {
        $this->push(['callback_query' => ['id' => 'cb'.$this->update, 'data' => 'p1|'.$action, 'from' => ['id' => $user],
            'message' => ['chat' => ['id' => $user, 'type' => 'private']]]]);
    }

    private function input(string $text, int $user = 41): void
    {
        $this->push(['message' => ['message_id' => 51, 'text' => $text, 'chat' => ['id' => $user, 'type' => 'private'], 'date' => time()]], $user === 501);
    }

    private function lastMessage(int $user = 41): array
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === $user)->last()[0]->data();
    }

    private function confirm(int $user = 41): string
    {
        $data = $this->lastMessage($user)['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->assertStringStartsWith('p1|pa:ok.', $data);
        $this->click(substr($data, 3), $user);

        return substr($data, 3);
    }

    public function test_project_menu_and_template(): void
    {
        $this->click('admin:0');
        $this->assertStringContainsString('🆔 Администрирование', json_encode($this->lastMessage(), JSON_UNESCAPED_UNICODE));
        $this->click('pa');
        $menu = $this->lastMessage();
        $this->assertStringContainsString('📁 Проект: Flex Power', $menu['text']);
        $this->assertSame([2, 2, 2, 1], array_map('count', $menu['reply_markup']['inline_keyboard']));
        $this->click('pa:import');
        $this->assertContains('https://t.me/jogos_support', array_column($this->lastMessage()['entities'], 'url'));
        $this->click('pa:template');
        $doc = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendDocument'))->last()[0];
        $part = collect($doc->data())->firstWhere('name', 'document');
        $this->assertSame('jogos_import_subscription_template.xlsx', $part['filename']);
        $this->assertSame(file_get_contents(resource_path('templates/import_subscription_template.xlsx')), $part['contents']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(resource_path('templates/import_subscription_template.xlsx')));
        $this->assertStringContainsString('Telegram ID', $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
    }

    public function test_permissions_and_transfer_are_owner_only_and_confirmation_is_one_time(): void
    {
        $this->click('pa:permit');
        $this->input('@AUTHOR42');
        $this->confirm();
        $this->assertDatabaseHas('bot_project_managers', ['store_id' => 1, 'user_id' => 42]);
        $this->click('pa:users', 42);
        $this->input('501', 42);
        $this->assertStringContainsString('@buyer', $this->lastMessage(42)['text']);
        $this->click('pa:transfer', 42);
        $this->input('43', 42);
        $this->click('disconnect_confirm', 42);
        $this->assertDatabaseHas('bot_projects', ['id' => 1, 'enabled' => 1]);
        $this->assertDatabaseHas('bot_project_owners', ['user_id' => 41]);
        $this->click('pa:remove.42');
        $this->confirm();
        $this->assertDatabaseCount('bot_project_managers', 0);
        $this->click('pa:users', 42);
        $this->assertDatabaseMissing('bot_admin_sessions', ['store_id' => 1, 'user_id' => 42]);
        $this->click('pa:transfer');
        $this->input('43');
        $old = $this->lastMessage()['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->click('pa');
        $this->click(substr($old, 3));
        $this->assertDatabaseHas('bot_project_owners', ['user_id' => 41]);
        $this->click('pa:transfer');
        $this->input('43');
        $this->confirm();
        $this->assertDatabaseHas('bot_project_owners', ['project_id' => 1, 'user_id' => 43]);
        $this->click('disconnect_confirm');
        $this->assertDatabaseHas('bot_projects', ['id' => 1, 'enabled' => 1]);
    }

    public function test_customer_actions_modify_only_selected_access(): void
    {
        $this->click('pa:users');
        $this->input('author42');
        $this->assertStringContainsString('Клиент не найден', $this->lastMessage()['text']);
        $this->input('@Buyer');
        $this->assertStringContainsString('ID 501', $this->lastMessage()['text']);
        $this->click('pa:grant.501');
        $this->click('pa:plans.501.1');
        $this->click('pa:product.501.1');
        $this->input('30');
        $nonce = $this->confirm();
        $this->click($nonce);
        $this->assertDatabaseCount('bot_product_subscriptions', 1);
        $this->assertDatabaseHas('bot_access_grants', ['user_id' => 501, 'course_id' => 1]);
        $this->click('pa:expiry.501.1');
        $this->input('31.02.2040 17:00');
        $this->assertStringContainsString('Введите будущую дату', $this->lastMessage()['text']);
        $this->input('01.02.2040 17:00');
        $this->confirm();
        foreach (['bot_product_subscriptions', 'bot_access_grants'] as $table) {
            $this->assertDatabaseHas($table, ['user_id' => 501, 'expires_at' => strtotime('2040-02-01 17:00 UTC')]);
        }
        $this->click('pa:block.501');
        $this->confirm();
        $this->input('/start', 501);
        $this->assertDatabaseCount('bot_telegram_events', 0);
        $this->click('pa:unblock.501');
        $this->confirm();
        $this->input('/start', 501);
        $this->assertDatabaseCount('bot_telegram_events', 1);
        DB::table('bot_access_grants')->insert(['user_id' => 501, 'store_id' => 1, 'course_id' => 1, 'source' => 'other']);
        $this->click('pa:revoke.501.1');
        $this->confirm();
        $this->assertDatabaseHas('bot_product_subscriptions', ['user_id' => 501, 'revoked' => 1]);
        $this->assertDatabaseCount('bot_access_grants', 1);
        $this->assertDatabaseHas('bot_access_grants', ['source' => 'other']);
    }

    public function test_manual_grant_respects_selected_tariff_and_store(): void
    {
        DB::table('bot_courses')->insert(['store_id' => 1, 'id' => 2, 'title' => 'Course', 'description' => '', 'stars' => 0, 'days' => 0]);
        DB::table('bot_product_resources')->insert(['store_id' => 1, 'product_id' => 1, 'course_id' => 2]);
        DB::table('bot_tariffs')->insert(['store_id' => 1, 'id' => 7, 'product_id' => 1, 'kind' => 'regular', 'title' => 'Limited',
            'currency' => 'EUR', 'amount' => 500, 'days' => 30, 'created_at' => time()]);
        DB::table('bot_tariff_resources')->insert(['store_id' => 1, 'tariff_id' => 7, 'course_id' => 2]);
        $this->click('pa:plans.501.1');
        $this->click('pa:plan.501.7');
        $this->input('0');
        $this->confirm();
        $this->assertDatabaseHas('bot_product_subscriptions', ['user_id' => 501, 'tariff_id' => 7, 'expires_at' => null]);
        $this->assertDatabaseHas('bot_access_grants', ['store_id' => 1, 'user_id' => 501, 'course_id' => 2, 'expires_at' => null]);
        $this->assertDatabaseMissing('bot_access_grants', ['course_id' => 1]);
        $this->click('pa:block.42');
        $this->assertDatabaseHas('bot_subscribers', ['store_id' => 0, 'user_id' => 42, 'blocked' => 0]);
    }

    public function test_stop_recurring_stars_preserves_paid_period(): void
    {
        DB::table('bot_orders')->insert([
            'store_id' => 1, 'payload' => 'renewal', 'user_id' => 501, 'course_id' => 0, 'product_id' => 1,
            'stars' => 100, 'days' => 30, 'issued_at' => time(),
        ]);
        $this->push(['message' => ['date' => time(), 'chat' => ['id' => 501, 'type' => 'private'], 'successful_payment' => [
            'telegram_payment_charge_id' => 'star_charge', 'invoice_payload' => 'renewal', 'is_recurring' => true,
            'currency' => 'XTR', 'total_amount' => 100,
        ]]], true);
        $this->click('pa:client.501');
        $this->assertStringContainsString('Отключить автоплатёж', json_encode($this->lastMessage(), JSON_UNESCAPED_UNICODE));
        $this->click('pa:stop.501.1');
        $this->confirm();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/editUserStarSubscription')
            && $r['telegram_payment_charge_id'] === 'star_charge' && $r['is_canceled'] === true && $r['user_id'] === 501);
        $this->assertDatabaseHas('bot_payments', ['charge' => 'star_charge', 'auto_renew' => 0]);
        $this->assertDatabaseHas('bot_product_subscriptions', ['user_id' => 501, 'revoked' => 0]);
    }

    public function test_auto_delete_applies_only_to_linked_groups_and_selected_notices(): void
    {
        $notice = fn ($id, $chat, $field) => $this->push(['message' => ['chat' => ['id' => $chat, 'type' => 'supergroup'], 'message_id' => $id, $field => [['id' => 501]]]]);
        $this->click('pa:auto');
        $this->assertSame(2, substr_count($this->lastMessage()['text'], 'Выкл'));
        $notice(10, -100001, 'new_chat_members');
        $this->click('pa:auto.join');
        $notice(11, -100001, 'new_chat_members');
        $notice(12, -100002, 'new_chat_members');
        $notice(13, -100001, 'left_chat_member');
        $this->click('pa:auto.leave');
        $notice(14, -100001, 'left_chat_member');
        $this->assertSame([11, 14], Http::recorded(fn ($r) => str_ends_with($r->url(), '/deleteMessage'))->map(fn ($pair) => $pair[0]['message_id'])->values()->all());
    }

    public function test_cleanup_checks_access_again_before_removal(): void
    {
        foreach ([501, 502] as $id) {
            DB::table('bot_managed_members')->insert(['store_id' => 1, 'chat_id' => -100001, 'user_id' => $id, 'state' => 'joined']);
        }
        $this->click('pa:purge');
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/banChatMember'));
        DB::table('bot_enrollments')->insert(['store_id' => 1, 'user_id' => 501, 'course_id' => 1, 'started_at' => time()]);
        DB::table('bot_managed_access')->insert(['store_id' => 1, 'user_id' => 501, 'chat_id' => -100001, 'course_id' => 1]);
        DB::table('bot_access_grants')->insert(['store_id' => 1, 'user_id' => 501, 'course_id' => 1, 'source' => 'renewed']);
        $this->confirm();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/banChatMember') && $r['user_id'] === 502);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/banChatMember') && $r['user_id'] === 501);
        $this->assertDatabaseCount('bot_managed_members', 1);
    }
}
