<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Bot\Platform\RevenueLimitService;
use App\Services\Bot\Platform\SupportKnowledgeBase;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class RevenueLimitsTest extends TestCase
{
    use RefreshDatabase;

    private int $owner = 7001;

    private int $storeA = 101;

    private int $storeB = 102;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bot.bot_token' => '123:main_bot_token',
            'bot.webhook_secret' => 'telegram-webhook-test-secret',
            'bot.project_key' => str_repeat('ab', 32),
            'bot.api_token' => str_repeat('cd', 32),
            'bot.admins' => '9999',
            'app.url' => 'https://bot.test',
        ]);
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        // Seed owner + two projects
        DB::table('bot_platform_authors')->insert([
            'user_id' => $this->owner,
            'lang' => 'ru',
            'seen_at' => time(),
        ]);
        foreach ([$this->storeA, $this->storeB] as $sid) {
            DB::table('bot_stores')->insert(['id' => $sid]);
            DB::table('bot_projects')->insert([
                'id' => $sid,
                'username' => "bot_{$sid}",
                'token' => "token_{$sid}",
                'route' => "route_{$sid}",
                'secret' => "secret_{$sid}",
                'enabled' => 1,
            ]);
            DB::table('bot_project_owners')->insert([
                'project_id' => $sid,
                'user_id' => $this->owner,
            ]);
        }

        // Seed FX rates: 1 USD = 0.80 EUR, 1 USD = 40.00 UAH
        DB::table('bot_currency_rates')->upsert([
            ['code' => 'EUR', 'rate_per_usd' => '0.8000000000', 'updated_at' => 1700000000],
            ['code' => 'UAH', 'rate_per_usd' => '40.0000000000', 'updated_at' => 1700000000],
        ], ['code'], ['rate_per_usd', 'updated_at']);
    }

    private function sentMessagesTo(int $chatId): array
    {
        return Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && (int) ($r->data()['chat_id'] ?? 0) === $chatId)
            ->map(fn ($pair) => $pair[0]->data()['text'] ?? '')
            ->values()
            ->all();
    }

    public function test_seeded_plans_and_dynamic_ai_knowledge_base(): void
    {
        $plans = RevenueLimitService::plans();
        $this->assertCount(4, $plans);
        $this->assertSame(['Launch', 'Creator', 'Scale', 'Unlimited'], array_column($plans, 'name'));
        $this->assertSame([900, 1900, 2900, 4900], array_map('intval', array_column($plans, 'monthly_price_cents')));
        $this->assertSame([5000, 20000, 60000, 0], array_map(fn ($v) => (int) ($v ?? 0), array_column($plans, 'monthly_revenue_limit_cents')));

        $kb = SupportKnowledgeBase::compose('тарифы и лимиты');
        $this->assertStringContainsString('Launch', $kb);
        $this->assertStringContainsString('$9', $kb);
        $this->assertStringContainsString('$50', $kb);
        $this->assertStringContainsString('Unlimited', $kb);
    }

    public function test_exact_limit_blocking_and_concurrent_reservations(): void
    {
        $now = (new DateTimeImmutable('2026-01-15 10:00:00', new DateTimeZone('UTC')))->getTimestamp();
        RevenueLimitService::ensureSubscription($this->owner, $now);

        // Launch limit is $50. Reserve $35 (allowed)
        $r1 = RevenueLimitService::checkAndReserve($this->storeA, 'stripe_orders', 'ord_1', 3500, 'USD', 3600, $now);
        $this->assertTrue($r1['allowed']);
        RevenueLimitService::recordPaid($this->storeA, 'stripe_orders', 'ord_1', 3500, 'USD', $now);

        // Attempt $20 (would be $55 > $50) -> blocked + owner notified
        $r2 = RevenueLimitService::checkAndReserve($this->storeA, 'stripe_orders', 'ord_2', 2000, 'USD', 3600, $now);
        $this->assertFalse($r2['allowed']);
        $this->assertSame('limit_exceeded', $r2['reason']);
        $this->assertStringContainsString('не принят', implode("\n", $this->sentMessagesTo($this->owner)));

        // Reserve $10 from store A, then concurrent $10 from store B (total would be $55 > $50) -> second blocked!
        $r3 = RevenueLimitService::checkAndReserve($this->storeA, 'stripe_orders', 'ord_3', 1000, 'USD', 3600, $now);
        $this->assertTrue($r3['allowed']);
        $r4 = RevenueLimitService::checkAndReserve($this->storeB, 'stripe_orders', 'ord_4', 1000, 'USD', 3600, $now);
        $this->assertFalse($r4['allowed']);

        // Release ord_3 reservation, now exact remaining $15 fits!
        RevenueLimitService::releaseReservation($this->storeA, 'stripe_orders', 'ord_3', $now);
        $r5 = RevenueLimitService::checkAndReserve($this->storeB, 'stripe_orders', 'ord_5', 1500, 'USD', 3600, $now);
        $this->assertTrue($r5['allowed']);
        RevenueLimitService::recordPaid($this->storeB, 'stripe_orders', 'ord_5', 1500, 'USD', $now);

        $summary = RevenueLimitService::usageSummary($this->owner, $now);
        $this->assertSame(5000, $summary['revenue_cents']);
        $this->assertSame(0, $summary['remaining_cents']);
        $this->assertFalse($summary['can_accept_payments']);
    }

    public function test_idempotent_webhooks_refunds_and_multi_currency_snapshot(): void
    {
        $now = (new DateTimeImmutable('2026-01-15 10:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $sub = RevenueLimitService::ensureSubscription($this->owner, $now);

        // EUR 8.00 at 0.80 EUR/USD = $10.00 USD
        $r = RevenueLimitService::checkAndReserve($this->storeA, 'paypal_orders', 'pp_1', 800, 'EUR', 3600, $now);
        $this->assertTrue($r['allowed']);
        $this->assertSame(1000, $r['usd_cents']);

        // Record paid twice -> idempotent, counted only once!
        RevenueLimitService::recordPaid($this->storeA, 'paypal_orders', 'pp_1', 800, 'EUR', $now);
        RevenueLimitService::recordPaid($this->storeA, 'paypal_orders', 'pp_1', 800, 'EUR', $now);
        $this->assertSame(1000, RevenueLimitService::usageSummary($this->owner, $now)['revenue_cents']);

        // Change EUR FX rate -> historical transaction MUST NOT be recalculated
        DB::table('bot_currency_rates')->where('code', 'EUR')->update(['rate_per_usd' => '0.5000000000']);
        $tx = DB::table('bot_platform_revenue_transactions')->where('source_id', 'pp_1')->first();
        $this->assertSame(1000, (int) $tx->usd_cents);
        $this->assertSame(800, (int) $tx->original_amount_minor);
        $this->assertSame('EUR', $tx->original_currency);

        // Unknown currency -> blocked safely (no arbitrary fallback rate)
        $badFx = RevenueLimitService::checkAndReserve($this->storeA, 'paypal_orders', 'pp_bad', 1000, 'XYZ', 3600, $now);
        $this->assertFalse($badFx['allowed']);
        $this->assertSame('fx_unavailable', $badFx['reason']);

        // Refund reduces revenue within the same period
        RevenueLimitService::recordRefund($this->storeA, 'paypal_orders', 'pp_1', $now + 60);
        $this->assertSame(0, RevenueLimitService::usageSummary($this->owner, $now + 60)['revenue_cents']);

        // Reconciliation check matches source of truth
        $period = RevenueLimitService::ensurePeriodRow($sub, $now);
        $rec = RevenueLimitService::reconcilePeriod((int) $period['id']);
        $this->assertTrue($rec['ok']);
        $this->assertFalse($rec['drift']);
    }

    public function test_notifications_upgrade_downgrade_and_period_rollover(): void
    {
        $jan15 = (new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
        RevenueLimitService::ensureSubscription($this->owner, $jan15);

        // 70% of $50 = $35
        RevenueLimitService::recordPaid($this->storeA, 'stripe_orders', 'n_70', 3500, 'USD', $jan15);
        $this->assertStringContainsString('70%', implode("\n", $this->sentMessagesTo($this->owner)));

        // Duplicate notification suppressed for same period
        RevenueLimitService::evaluateAndSendNotifications($this->owner, $jan15);
        $count70 = count(array_filter($this->sentMessagesTo($this->owner), fn ($t) => str_contains($t, '70%')));
        $this->assertSame(1, $count70);

        // 90% of $50 = $45 (+$10)
        RevenueLimitService::recordPaid($this->storeA, 'stripe_orders', 'n_90', 1000, 'USD', $jan15);
        $this->assertStringContainsString('приближаетесь к лимиту', implode("\n", $this->sentMessagesTo($this->owner)));

        // 100% of $50 = $50 (+$5)
        RevenueLimitService::recordPaid($this->storeA, 'stripe_orders', 'n_100', 500, 'USD', $jan15);
        $this->assertStringContainsString('достигли месячного лимита', implode("\n", $this->sentMessagesTo($this->owner)));

        // Upgrade to Creator ($200 limit): accumulated $50 preserved, notifications reset, sales unblocked
        $creator = RevenueLimitService::planBySlug('creator');
        RevenueLimitService::upgradePlan($this->owner, (int) $creator['id'], $this->owner, 'Upgrade', $jan15);
        $summary = RevenueLimitService::usageSummary($this->owner, $jan15);
        $this->assertSame(5000, $summary['revenue_cents']);
        $this->assertSame(20000, $summary['limit_cents']);
        $this->assertTrue($summary['can_accept_payments']);
        $this->assertNull($summary['period']['notified_70_at']);

        // Schedule downgrade back to Launch -> current Creator limit stays active until Feb 15
        $launch = RevenueLimitService::planBySlug('launch');
        RevenueLimitService::scheduleDowngrade($this->owner, (int) $launch['id'], $this->owner, 'Downgrade', $jan15);
        $this->assertSame(20000, RevenueLimitService::usageSummary($this->owner, $jan15)['limit_cents']);

        // Rollover to Feb 15 -> period resets to $0, scheduled downgrade to Launch applies!
        $feb15 = (new DateTimeImmutable('2026-02-15 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $rolled = RevenueLimitService::usageSummary($this->owner, $feb15);
        $this->assertSame('Launch', $rolled['plan']['name']);
        $this->assertSame(0, $rolled['revenue_cents']);
        $this->assertSame(5000, $rolled['limit_cents']);
        // Previous period history preserved
        $this->assertSame(2, DB::table('bot_platform_revenue_periods')->where('user_id', $this->owner)->count());
    }

    public function test_unlimited_plan_and_admin_custom_limit_audit(): void
    {
        $now = (new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $unlimited = RevenueLimitService::planBySlug('unlimited');
        RevenueLimitService::upgradePlan($this->owner, (int) $unlimited['id'], 9999, 'Grant unlimited', $now);

        RevenueLimitService::recordPaid($this->storeA, 'stripe_orders', 'big_1', 145000, 'USD', $now);
        $summary = RevenueLimitService::usageSummary($this->owner, $now);
        $this->assertTrue($summary['is_unlimited']);
        $this->assertNull($summary['percent']);
        $this->assertNull($summary['progress_bar']);
        $this->assertTrue($summary['can_accept_payments']);

        // Admin sets custom limit override -> audited
        RevenueLimitService::setCustomLimit($this->owner, 300000, false, 9999, 'VIP limit', $now);
        $this->assertSame(300000, RevenueLimitService::usageSummary($this->owner, $now)['limit_cents']);
        $this->assertSame(1, DB::table('bot_platform_plan_changes')->where('user_id', $this->owner)->where('action', 'admin_limit')->count());
    }

    public function test_late_charged_payment_is_always_recorded_and_reconciliation_repairs_drift(): void
    {
        $now = (new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $sub = RevenueLimitService::ensureSubscription($this->owner, $now);

        // Even though $75 exceeds Launch $50, already-charged webhook MUST be recorded!
        RevenueLimitService::recordPaid($this->storeA, 'stripe_orders', 'late_1', 7500, 'USD', $now);
        $summary = RevenueLimitService::usageSummary($this->owner, $now);
        $this->assertSame(7500, $summary['revenue_cents']);
        $this->assertFalse($summary['can_accept_payments']);

        // Simulate cache drift and verify reconcilePeriod repairs it
        $period = RevenueLimitService::ensurePeriodRow($sub, $now);
        DB::table('bot_platform_revenue_periods')->where('id', $period['id'])->update(['revenue_usd_cents' => 1234]);
        $rep = RevenueLimitService::reconcilePeriod((int) $period['id'], repair: true);
        $this->assertTrue($rep['drift']);
        $this->assertSame(7500, (int) DB::table('bot_platform_revenue_periods')->where('id', $period['id'])->value('revenue_usd_cents'));
    }

    public function test_subscription_screen_ui_via_telegram_webhook(): void
    {
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => config('bot.webhook_secret')];
        RevenueLimitService::recordPaid($this->storeA, 'stripe_orders', 'ui_1', 2500, 'USD');

        $this->postJson('/api/bot/telegram', [
            'update_id' => 1001,
            'callback_query' => [
                'id' => 'cb-1001',
                'data' => 'acc_subscription',
                'from' => ['id' => $this->owner],
                'message' => ['message_id' => 1, 'chat' => ['id' => $this->owner, 'type' => 'private']],
            ],
        ], $headers)->assertNoContent();

        $text = implode("\n", $this->sentMessagesTo($this->owner));
        $this->assertStringContainsString('Launch', $text);
        $this->assertStringContainsString('$25.00 / $50.00', $text);
        $this->assertStringContainsString('50.0%', $text);
    }
}
