<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Bot\BotApplication;
use App\Services\Bot\Platform\SupportKnowledgeBase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class HybridSupportTest extends TestCase
{
    use RefreshDatabase;

    private int $updateSeq = 1;

    private int $msgSeq = 100;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SupportKnowledgeBase::flush();
        config([
            'bot.bot_token' => '123:main_bot_token',
            'bot.webhook_secret' => 'telegram-webhook-test-secret',
            'bot.project_key' => str_repeat('ab', 32),
            'bot.api_token' => str_repeat('cd', 32),
            'bot.terms_url' => 'https://bot.test/terms',
            'bot.support' => 'support_contact',
            'bot.admins' => '9001',
            'app.url' => 'https://bot.test',
            'bot.ai_support_enabled' => true,
            'bot.ai_support_url' => 'https://ai.example.test/gemini_bot.php?api=1',
            'bot.ai_support_api_key' => 'test_ai_secret_key',
            'bot.ai_support_debounce_seconds' => 0,
            'bot.ai_support_manager_ids' => '9002',
            'bot.ai_support_rate_limit' => 20,
            'bot.ai_support_context_messages' => 10,
            'bot.ai_support_retention_days' => 90,
        ]);
    }

    private bool $failManager = false;

    private function fakeServices(mixed $aiReply = 'Попробуйте переподключить бота.', bool $failManager = false): void
    {
        $this->failManager = $failManager;
        Http::fake([
            'https://ai.example.test/*' => function () use ($aiReply) {
                if ($aiReply instanceof \Closure) {
                    return $aiReply();
                }

                return Http::response([
                    'ok' => true,
                    'provider' => 'gemini',
                    'model' => 'gemini-3.5-flash-lite',
                    'fallback_used' => false,
                    'text' => $aiReply,
                ]);
            },
            'https://api.telegram.org/file/*' => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII='), 200, ['Content-Type' => 'image/png']),
            'https://api.telegram.org/*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/screen.png']]),
            'https://api.telegram.org/*/sendMessage' => function ($request) {
                $chatId = (int) ($request->data()['chat_id'] ?? 0);
                if ($this->failManager && in_array($chatId, [9001, 9002], true)) {
                    return Http::response(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], 403);
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => ++$this->msgSeq]]);
            },
            'https://api.telegram.org/*' => fn () => Http::response(['ok' => true, 'result' => ['message_id' => ++$this->msgSeq]]),
        ]);
    }

    private function push(array $update): void
    {
        $this->postJson('/api/bot/telegram', $update, [
            'X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret'),
        ])->assertNoContent();
    }

    private function textMsg(int $user, string $text, string $firstName = 'Seller', ?string $username = null): array
    {
        $id = ++$this->updateSeq;

        return [
            'update_id' => $id,
            'message' => [
                'message_id' => $id,
                'text' => $text,
                'from' => array_filter(['id' => $user, 'first_name' => $firstName, 'username' => $username]),
                'chat' => ['id' => $user, 'type' => 'private'],
                'date' => time(),
            ],
        ];
    }

    private function photoMsg(int $user, string $fileId, string $caption = ''): array
    {
        $id = ++$this->updateSeq;
        $msg = [
            'message_id' => $id,
            'from' => ['id' => $user, 'first_name' => 'Seller'],
            'photo' => [['file_id' => $fileId, 'width' => 100, 'height' => 100]],
            'chat' => ['id' => $user, 'type' => 'private'],
            'date' => time(),
        ];
        if ($caption !== '') {
            $msg['caption'] = $caption;
        }

        return ['update_id' => $id, 'message' => $msg];
    }

    private function cb(int $user, string $data, int $messageId = 10): array
    {
        $id = ++$this->updateSeq;

        return [
            'update_id' => $id,
            'callback_query' => [
                'id' => 'cb-'.$id,
                'data' => $data,
                'from' => ['id' => $user, 'first_name' => 'User'.$user],
                'message' => ['message_id' => $messageId, 'chat' => ['id' => $user, 'type' => 'private']],
            ],
        ];
    }

    private function sentTo(int $chatId, string $method = 'sendMessage'): array
    {
        return Http::recorded(fn ($r) => str_ends_with($r->url(), '/'.$method) && (int) ($r->data()['chat_id'] ?? 0) === $chatId)
            ->map(fn ($pair) => $pair[0]->data())
            ->values()
            ->all();
    }

    private function aiCalls(): array
    {
        return Http::recorded(fn ($r) => str_starts_with($r->url(), 'https://ai.example.test/'))
            ->map(fn ($pair) => $pair[0]->data())
            ->values()
            ->all();
    }

    private function seedSeller(int $user, string $lang = 'ru'): void
    {
        DB::table('bot_platform_authors')->updateOrInsert(
            ['user_id' => $user],
            ['lang' => $lang, 'seen_at' => time()],
        );
    }

    public function test_entry_screen_hides_old_buttons_and_waits_for_message(): void
    {
        $this->fakeServices();
        $this->seedSeller(501, 'ru');

        $this->push($this->textMsg(501, '🤝 Поддержка'));
        $msgs = $this->sentTo(501);
        $this->assertNotEmpty($msgs);
        $intro = end($msgs);
        $this->assertStringContainsString('👋 Чем можем вам помочь?', $intro['text']);
        $this->assertStringNotContainsString('Новый диалог', json_encode($intro['reply_markup'], JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Написать оператору', json_encode($intro['reply_markup'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('projects:0', json_encode($intro['reply_markup'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('ai_support', DB::table('bot_platform_authors')->where('user_id', 501)->value('input_state'));
    }

    public function test_text_and_multimodal_photo_with_context_and_vertical_buttons(): void
    {
        $this->fakeServices('Вот пошаговая инструкция.');
        $this->seedSeller(502, 'ru');

        $this->push($this->textMsg(502, '🤝 Поддержка'));
        $this->push($this->textMsg(502, 'Как настроить CoinPayments?'));

        $ticketId = (int) DB::table('bot_ai_support_tickets')->where('user_id', 502)->value('id');
        $this->assertGreaterThan(0, $ticketId);

        $calls = $this->aiCalls();
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('CoinPayments', (string) ($calls[0]['system'] ?? ''));

        $msgs = $this->sentTo(502);
        $reply = end($msgs);
        $this->assertSame('Вот пошаговая инструкция.', $reply['text']);
        $kb = $reply['reply_markup']['inline_keyboard'];
        $this->assertCount(2, $kb);
        $this->assertSame("sup_ok:{$ticketId}", $kb[0][0]['callback_data']);
        $this->assertSame("sup_mgr:{$ticketId}", $kb[1][0]['callback_data']);

        // Send a screenshot with caption -> multimodal base64 image passed and prior history included
        $this->push($this->photoMsg(502, 'file_photo_1', 'Вот ошибка на экране'));
        $calls = $this->aiCalls();
        $this->assertCount(2, $calls);
        $this->assertStringStartsWith('data:image/png;base64,', (string) ($calls[1]['image_base64'] ?? ''));
        $this->assertNotEmpty($calls[1]['messages'] ?? []);
    }

    public function test_resolve_handoff_manager_reply_and_close_flow(): void
    {
        $this->fakeServices('Ответ ИИ');
        $this->seedSeller(503, 'ru');
        $this->seedSeller(9001, 'ru');
        $this->seedSeller(9002, 'ru');

        $this->push($this->textMsg(503, '🤝 Поддержка'));
        $this->push($this->textMsg(503, 'Не подключается бот'));
        $this->push($this->photoMsg(503, 'file_screen_1', 'Скрин'));

        $ticketId = (int) DB::table('bot_ai_support_tickets')->where('user_id', 503)->value('id');

        // User requests manager hand-off
        $this->push($this->cb(503, "sup_mgr:{$ticketId}"));
        $this->assertSame('waiting_for_manager', DB::table('bot_ai_support_tickets')->where('id', $ticketId)->value('status'));
        $userMsgs = $this->sentTo(503);
        $this->assertStringContainsString('Ваше обращение передано специалисту.', end($userMsgs)['text']);

        // Both managers receive the card
        $number = sprintf('#SUP-%04d', $ticketId);
        $mgrMsgs = $this->sentTo(9001);
        $this->assertStringContainsString($number, $mgrMsgs[0]['text']);
        $this->assertStringContainsString('Не подключается бот', implode("\n", array_column($mgrMsgs, 'text')));
        $this->assertNotEmpty($this->sentTo(9001, 'sendPhoto'));

        // Double tap is ignored safely
        $this->push($this->cb(503, "sup_mgr:{$ticketId}"));
        $this->assertSame('waiting_for_manager', DB::table('bot_ai_support_tickets')->where('id', $ticketId)->value('status'));

        // Manager presses Reply and answers
        $this->push($this->cb(9001, "sup_reply:{$ticketId}"));
        $this->push($this->textMsg(9001, 'Проверьте токен в @BotFather', 'Manager'));
        $this->assertSame('manager_active', DB::table('bot_ai_support_tickets')->where('id', $ticketId)->value('status'));
        $userMsgs = $this->sentTo(503);
        $this->assertStringContainsString('👨‍💻 Служба поддержки Jogos', end($userMsgs)['text']);
        $this->assertStringContainsString('Проверьте токен в @BotFather', end($userMsgs)['text']);

        // User follow-up goes to manager, AI stays silent
        $aiBefore = count($this->aiCalls());
        $this->push($this->textMsg(503, 'Проверил, вот новый вопрос'));
        $this->assertSame($aiBefore, count($this->aiCalls()));
        $mgrMsgs = $this->sentTo(9001);
        $this->assertStringContainsString('Проверил, вот новый вопрос', end($mgrMsgs)['text']);

        // Manager closes ticket
        $this->push($this->cb(9001, "sup_close:{$ticketId}"));
        $this->assertSame('resolved', DB::table('bot_ai_support_tickets')->where('id', $ticketId)->value('status'));
        $this->assertNotNull(DB::table('bot_ai_support_tickets')->where('id', $ticketId)->value('resolved_at'));

        // Next open starts a brand new ticket in ai_active
        $this->push($this->textMsg(503, '🤝 Поддержка'));
        $this->push($this->textMsg(503, 'Новый вопрос'));
        $newId = (int) DB::table('bot_ai_support_tickets')->where('user_id', 503)->orderByDesc('id')->value('id');
        $this->assertNotSame($ticketId, $newId);
        $this->assertSame('ai_active', DB::table('bot_ai_support_tickets')->where('id', $newId)->value('status'));
    }

    public function test_user_resolve_button_closes_ticket(): void
    {
        $this->fakeServices('Готово');
        $this->seedSeller(504, 'ru');

        $this->push($this->textMsg(504, '🤝 Поддержка'));
        $this->push($this->textMsg(504, 'Как создать тариф?'));
        $ticketId = (int) DB::table('bot_ai_support_tickets')->where('user_id', 504)->value('id');

        $this->push($this->cb(504, "sup_ok:{$ticketId}"));
        $this->assertSame('resolved', DB::table('bot_ai_support_tickets')->where('id', $ticketId)->value('status'));
        $this->assertNull(DB::table('bot_platform_authors')->where('user_id', 504)->value('input_state'));
        $msgs = $this->sentTo(504);
        $this->assertStringContainsString('Спасибо! Рады, что смогли помочь. 💜', end($msgs)['text']);
    }

    public function test_concurrent_users_and_manager_ticket_switching(): void
    {
        $this->fakeServices('Ответ ИИ');
        $this->seedSeller(510, 'ru');
        $this->seedSeller(511, 'en');
        $this->seedSeller(9001, 'ru');

        $this->push($this->textMsg(510, '🤝 Поддержка'));
        $this->push($this->textMsg(510, 'Вопрос от 510'));
        $t1 = (int) DB::table('bot_ai_support_tickets')->where('user_id', 510)->value('id');

        $this->push($this->textMsg(511, '🤝 Support'));
        $this->push($this->textMsg(511, 'Question from 511'));
        $t2 = (int) DB::table('bot_ai_support_tickets')->where('user_id', 511)->value('id');

        $this->assertNotSame($t1, $t2);
        $this->push($this->cb(510, "sup_mgr:{$t1}"));
        $this->push($this->cb(511, "sup_mgr:{$t2}"));

        // Manager switches between tickets without mixing threads
        $this->push($this->cb(9001, "sup_reply:{$t1}"));
        $this->push($this->textMsg(9001, 'Ответ для 510'));
        $this->push($this->cb(9001, "sup_reply:{$t2}"));
        $this->push($this->textMsg(9001, 'Answer for 511'));

        $m510 = $this->sentTo(510);
        $m511 = $this->sentTo(511);
        $this->assertStringContainsString('Ответ для 510', end($m510)['text']);
        $this->assertStringNotContainsString('Answer for 511', json_encode($m510, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Answer for 511', end($m511)['text']);
        $this->assertStringNotContainsString('Ответ для 510', json_encode($m511, JSON_UNESCAPED_UNICODE));
    }

    public function test_unauthorized_access_is_blocked(): void
    {
        $this->fakeServices('Ответ ИИ');
        $this->seedSeller(520, 'ru');
        $this->seedSeller(521, 'ru');

        $this->push($this->textMsg(520, '🤝 Поддержка'));
        $this->push($this->textMsg(520, 'Секретный вопрос'));
        $ticketId = (int) DB::table('bot_ai_support_tickets')->where('user_id', 520)->value('id');

        // Another user cannot resolve or escalate ticket 520 or use manager callbacks
        $this->push($this->cb(521, "sup_ok:{$ticketId}"));
        $this->push($this->cb(521, "sup_mgr:{$ticketId}"));
        $this->push($this->cb(521, "sup_reply:{$ticketId}"));
        $this->push($this->cb(521, "sup_close:{$ticketId}"));

        $this->assertSame('ai_active', DB::table('bot_ai_support_tickets')->where('id', $ticketId)->value('status'));
    }

    public function test_ai_outage_shows_fallback_with_manager_button(): void
    {
        $this->fakeServices(fn () => Http::response(['ok' => false, 'error' => 'upstream down'], 503));
        $this->seedSeller(530, 'ru');

        $this->push($this->textMsg(530, '🤝 Поддержка'));
        $this->push($this->textMsg(530, 'Помогите'));
        $m530 = $this->sentTo(530);
        $last = end($m530);
        $this->assertStringContainsString('временно недоступен', $last['text']);
        $this->assertStringContainsString('sup_mgr:', json_encode($last['reply_markup'], JSON_UNESCAPED_UNICODE));
    }

    public function test_failed_handoff_delivery_stays_pending_and_retries_on_tick(): void
    {
        $this->fakeServices('Ответ ИИ', failManager: true);
        $this->seedSeller(540, 'ru');
        $this->seedSeller(9001, 'ru');

        $this->push($this->textMsg(540, '🤝 Поддержка'));
        $this->push($this->textMsg(540, 'Помогите с оплатой'));
        $ticketId = (int) DB::table('bot_ai_support_tickets')->where('user_id', 540)->value('id');

        $this->push($this->cb(540, "sup_mgr:{$ticketId}"));
        $row = DB::table('bot_ai_support_tickets')->where('id', $ticketId)->first();
        $this->assertSame('waiting_for_manager', $row->status);
        $this->assertNull($row->handoff_delivered_at);
        $this->assertGreaterThan(0, (int) $row->handoff_attempts);
        $m540 = $this->sentTo(540);
        $this->assertStringContainsString('повторяем доставку', end($m540)['text']);

        // Now Telegram recovers and tick() delivers the hand-off
        $this->failManager = false;
        DB::table('bot_ai_support_tickets')->where('id', $ticketId)->update(['handoff_next_at' => time() - 1]);
        app(BotApplication::class)->tick();

        $row = DB::table('bot_ai_support_tickets')->where('id', $ticketId)->first();
        $this->assertNotNull($row->handoff_delivered_at);
    }
}
