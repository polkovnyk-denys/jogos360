<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Bot\Platform\RevenueLimitService;
use App\Services\Bot\Platform\SupportKnowledgeBase;
use App\Services\Bot\Platform\WalletService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WalletTest extends TestCase
{
    use RefreshDatabase;

    private int $owner = 8001;

    private int $storeId = 201;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bot.bot_token' => '123:main_bot_token',
            'bot.webhook_secret' => 'telegram-webhook-test-secret',
            'bot.project_key' => str_repeat('ab', 32),
            'bot.api_token' => str_repeat('cd', 32),
            'bot.admins' => '9999',
            'bot.wallet_grace_days' => 3,
            'app.url' => 'https://bot.test',
        ]);
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        DB::table('bot_platform_authors')->insert(['user_id' => $this->owner, 'lang' => 'en', 'seen_at' => time()]);
        DB::table('bot_stores')->insert(['id' => $this->storeId]);
        DB::table('bot_projects')->insert([
            'id' => $this->storeId,
            'username' => 'store_201',
            'token' => 'tok_201',
            'route' => 'route_201',
            'secret' => 'sec_201',
            'enabled' => 1,
        ]);
        DB::table('bot_project_owners')->insert(['project_id' => $this->storeId, 'user_id' => $this->owner]);
    }

    private function sentTo(int $chatId): array
    {
        return Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && (int) ($r->data()['chat_id'] ?? 0) === $chatId)
            ->map(fn ($pair) => $pair[0]->data()['text'] ?? '')
            ->values()
            ->all();
    }

    private function seedTopUp(string $ref, int $usdCents, ?int $origMinor = null, string $origCurrency = 'USD'): void
    {
        $wallet = WalletService::ensureWallet($this->owner);
        $now = time();
        DB::table('bot_platform_topups')->insert([
            'user_id' => $this->owner,
            'wallet_id' => $wallet['id'],
            'provider' => 'stripe',
            'reference' => $ref,
            'usd_cents' => $usdCents,
            'original_amount_minor' => $origMinor ?? $usdCents,
            'original_currency' => $origCurrency,
            'fx_rate_per_usd' => '1.0000000000',
            'fee_cents' => 0,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function test_new_user_wallet_starts_at_zero_and_kb_includes_wallet_guide(): void
    {
        $wallet = WalletService::ensureWallet($this->owner);
        $this->assertSame('USD', $wallet['currency']);
        $this->assertSame(0, (int) $wallet['balance_minor']);
        $this->assertSame(0, (int) $wallet['debt_minor']);

        $kb = SupportKnowledgeBase::compose('Jogos Balance');
        $this->assertStringContainsString('Jogos Balance', $kb);
        $this->assertStringContainsString('past_due', $kb);
    }

    public function test_topup_idempotency_mismatch_and_multi_currency(): void
    {
        $this->seedTopUp('tu_1', 5000, 4000, 'EUR');

        // Wrong amount rejected
        $badAmt = WalletService::processTopUp('tu_1', 'ext_1', 3999, 'EUR');
        $this->assertFalse($badAmt['ok']);
        $this->assertSame('amount_mismatch', $badAmt['error']);

        // Wrong currency rejected
        $badCur = WalletService::processTopUp('tu_1', 'ext_1', 4000, 'USD');
        $this->assertFalse($badCur['ok']);
        $this->assertSame('currency_mismatch', $badCur['error']);

        // Correct confirmation credits $50.00 once
        $ok = WalletService::processTopUp('tu_1', 'ext_1', 4000, 'EUR');
        $this->assertTrue($ok['ok']);
        $this->assertSame(5000, WalletService::getBalance($this->owner));
        $this->assertStringContainsString('Balance successfully topped up!', implode("\n", $this->sentTo($this->owner)));

        // Duplicate webhook is a no-op
        $dup = WalletService::processTopUp('tu_1', 'ext_1', 4000, 'EUR');
        $this->assertTrue($dup['duplicate'] ?? false);
        $this->assertSame(5000, WalletService::getBalance($this->owner));
    }

    public function test_plan_activation_with_sufficient_and_insufficient_balance(): void
    {
        $creator = RevenueLimitService::planBySlug('creator');

        // Insufficient balance -> blocked, no negative balance
        $fail = WalletService::processSubscriptionPayment($this->owner, (int) $creator['id']);
        $this->assertFalse($fail['ok']);
        $this->assertSame('insufficient_balance', $fail['error']);
        $this->assertSame(0, WalletService::getBalance($this->owner));

        // Top up $50, activate Creator ($19) -> balance becomes $31
        WalletService::credit($this->owner, 5000, 'top_up', 'Balance top-up', 'tu_act');
        $ok = WalletService::processSubscriptionPayment($this->owner, (int) $creator['id']);
        $this->assertTrue($ok['ok']);
        $this->assertSame(3100, WalletService::getBalance($this->owner));
        $this->assertSame('active', $ok['subscription']['status']);
    }

    public function test_auto_renewal_idempotency_and_31st_of_month_rollover(): void
    {
        $jan31 = (new DateTimeImmutable('2026-01-31 10:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $creator = RevenueLimitService::planBySlug('creator');
        WalletService::credit($this->owner, 4000, 'top_up', 'Balance top-up', 'tu_31', now: $jan31);
        $act = WalletService::processSubscriptionPayment($this->owner, (int) $creator['id'], 'act_31', $jan31);
        DB::table('bot_platform_subscriptions')->where('id', $act['subscription']['id'])->update(['auto_renew' => 1]);

        // Jan 31 + 1 billing month = Feb 28 (non-leap year)
        $feb28 = (new DateTimeImmutable('2026-02-28 10:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $this->assertSame($feb28, (int) $act['subscription']['period_end']);

        // Run scheduler on Feb 28 -> renews once (-$19, remaining $2)
        $res1 = WalletService::processDueRenewals($feb28);
        $this->assertSame(1, $res1['renewed']);
        $this->assertSame(200, WalletService::getBalance($this->owner));

        // Re-run scheduler -> must NOT double-charge
        $res2 = WalletService::processDueRenewals($feb28);
        $this->assertSame(0, $res2['renewed']);
        $this->assertSame(200, WalletService::getBalance($this->owner));
    }

    public function test_insufficient_renewal_grace_period_suspension_and_auto_recovery(): void
    {
        $jan15 = (new DateTimeImmutable('2026-01-15 10:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $creator = RevenueLimitService::planBySlug('creator');
        WalletService::credit($this->owner, 2500, 'top_up', 'Top-up', 'tu_g', now: $jan15);
        $act = WalletService::processSubscriptionPayment($this->owner, (int) $creator['id'], 'act_g', $jan15);
        DB::table('bot_platform_subscriptions')->where('id', $act['subscription']['id'])->update(['auto_renew' => 1]);
        // Balance is now $6.00; Creator costs $19.00

        // Reminder 3 days before renewal (only because balance < $19)
        $feb12 = (new DateTimeImmutable('2026-02-12 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $this->assertSame(1, WalletService::sendUpcomingPaymentReminders($feb12));
        $this->assertSame(0, WalletService::sendUpcomingPaymentReminders($feb12)); // once per period

        // Renewal due Feb 15 -> past_due + 3-day grace period, payments still allowed inside grace
        $feb15 = (new DateTimeImmutable('2026-02-15 10:00:00', new DateTimeZone('UTC')))->getTimestamp();
        WalletService::processDueRenewals($feb15);
        $sub = DB::table('bot_platform_subscriptions')->where('user_id', $this->owner)->first();
        $this->assertSame('past_due', $sub->status);
        $this->assertSame(600, WalletService::getBalance($this->owner)); // no partial debit
        $this->assertTrue(RevenueLimitService::canAcceptAmount($this->storeId, 1000, 'USD', $feb15)['allowed']);

        // Grace expires Feb 19 -> suspended, new buyer orders blocked
        $feb19 = (new DateTimeImmutable('2026-02-19 10:00:00', new DateTimeZone('UTC')))->getTimestamp();
        WalletService::processDueRenewals($feb19);
        $this->assertSame('suspended', DB::table('bot_platform_subscriptions')->where('user_id', $this->owner)->value('status'));
        $this->assertFalse(RevenueLimitService::canAcceptAmount($this->storeId, 1000, 'USD', $feb19)['allowed']);

        // Top up $20 -> balance $26 -> automatically recovers, debits $19 (balance $7), starts new period from Feb 19!
        $this->seedTopUp('tu_rec', 2000);
        $rec = WalletService::processTopUp('tu_rec', 'ext_rec', 2000, 'USD', $feb19);
        $this->assertTrue($rec['recovery']['recovered'] ?? false);
        $this->assertSame('active', DB::table('bot_platform_subscriptions')->where('user_id', $this->owner)->value('status'));
        $this->assertSame(700, WalletService::getBalance($this->owner));
        $this->assertTrue(RevenueLimitService::canAcceptAmount($this->storeId, 1000, 'USD', $feb19)['allowed']);
    }

    public function test_prorated_upgrade_auto_renew_disable_reversal_and_reconciliation(): void
    {
        $start = (new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $end = RevenueLimitService::addOneBillingMonth($start);
        $mid = $start + intdiv($end - $start, 2);

        // Start on Free ($9) and top up $50
        WalletService::credit($this->owner, 5000, 'top_up', 'Top-up', 'tu_up', now: $start);
        $free = RevenueLimitService::planBySlug('free');
        $creator = RevenueLimitService::planBySlug('creator');
        WalletService::processSubscriptionPayment($this->owner, (int) $free['id'], 'act_free', $start);
        // Balance = $41.00. At 50% remaining, upgrade Free ($9) -> Creator ($19) = $5.00
        $quote = WalletService::calculateUpgradeProration($this->owner, (int) $creator['id'], $mid);
        $this->assertSame(500, $quote['cost_cents']);

        $up = WalletService::processUpgrade($this->owner, (int) $creator['id'], $mid);
        $this->assertTrue($up['ok']);
        $this->assertSame(3600, WalletService::getBalance($this->owner));
        $this->assertSame('Creator', RevenueLimitService::usageSummary($this->owner, $mid)['plan']['name']);

        // Chargeback exceeding remaining balance records debt separately and blocks new paid orders
        $txId = (int) DB::table('bot_platform_wallet_transactions')->where('idempotency_key', 'tu_up')->value('id');
        $rev = WalletService::reverseTransaction($txId, 'Chargeback', 9999, 'payment_reversal', $mid);
        $this->assertTrue($rev['ok']);
        $this->assertSame(0, WalletService::getBalance($this->owner));
        $this->assertSame(1400, WalletService::getDebt($this->owner));
        $this->assertFalse(RevenueLimitService::canAcceptAmount($this->storeId, 500, 'USD', $mid)['allowed']);

        // Ledger reconciliation matches net balance (-$14.00)
        $rec = WalletService::reconcileWallet($this->owner);
        $this->assertFalse($rec['drift']);
        $this->assertSame(-1400, $rec['ledger_net_minor']);

        // Disable auto-renew -> end of period suspends instead of charging
        DB::table('bot_platform_subscriptions')->where('user_id', $this->owner)->update(['auto_renew' => 0]);
        WalletService::processDueRenewals($end);
        $this->assertSame('suspended', DB::table('bot_platform_subscriptions')->where('user_id', $this->owner)->value('status'));
    }

    public function test_wallet_ui_screen_via_telegram_webhook(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        WalletService::credit($this->owner, 4200, 'top_up', 'Balance top-up', 'tu_ui');

        $this->postJson('/api/bot/telegram', [
            'update_id' => 2001,
            'callback_query' => [
                'id' => 'cb-2001',
                'data' => 'wal_home',
                'from' => ['id' => $this->owner],
                'message' => ['message_id' => 1, 'chat' => ['id' => $this->owner, 'type' => 'private']],
            ],
        ], $headers)->assertNoContent();

        $text = implode("\n", $this->sentTo($this->owner));
        $this->assertStringContainsString('Balance', $text);
        $this->assertStringNotContainsString('Jogos Balance', $text);
        $this->assertStringContainsString('$42.00', $text);
    }
}
