<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Bot\Platform\PlanFeatures;
use PHPUnit\Framework\TestCase;

final class PlanFeaturesTest extends TestCase
{
    public function test_feature_matrix_matches_plan_columns(): void
    {
        $matrix = [
            // All plans (Free+)
            'trial' => [true, true, true, true],
            'accesses' => [true, true, true, true],
            'launches' => [true, true, true, true],
            'utm' => [true, true, true, true],
            'reminders' => [true, true, true, true],
            'api' => [true, true, true, true],
            'referral' => [true, true, true, true],
            'statistics' => [true, true, true, true],

            // Creator+
            'user_auth' => [false, true, true, true],
            'broadcast' => [false, true, true, true],

            // Scale+
            'push_notifications' => [false, false, true, true],
            'permissions' => [false, false, true, true],

            // Unlimited only
            'promo_codes' => [false, false, false, true],
            'recurring_payments' => [false, false, false, true],
            'delete_visitors' => [false, false, false, true],
        ];

        $plans = [
            PlanFeatures::PLAN_FREE,
            PlanFeatures::PLAN_CREATOR,
            PlanFeatures::PLAN_SCALE,
            PlanFeatures::PLAN_UNLIMITED,
        ];

        foreach ($matrix as $feature => $expected) {
            foreach ($plans as $index => $plan) {
                self::assertSame(
                    $expected[$index],
                    PlanFeatures::allowsPlan($plan, $feature),
                    "Feature '{$feature}' on plan '{$plan}' mismatch",
                );
            }
        }
    }

    public function test_plan_display_names_and_ranks(): void
    {
        self::assertSame('Free', PlanFeatures::planDisplayName('free'));
        self::assertSame('Creator', PlanFeatures::planDisplayName('creator'));
        self::assertSame('Scale', PlanFeatures::planDisplayName('scale'));
        self::assertSame('Unlimited', PlanFeatures::planDisplayName('unlimited'));
        self::assertLessThan(PlanFeatures::planRank('creator'), PlanFeatures::planRank('free'));
        self::assertLessThan(PlanFeatures::planRank('scale'), PlanFeatures::planRank('creator'));
        self::assertLessThan(PlanFeatures::planRank('unlimited'), PlanFeatures::planRank('scale'));
    }
}
