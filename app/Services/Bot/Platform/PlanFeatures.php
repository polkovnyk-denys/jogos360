<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

/**
 * Single source of truth for seller feature gating by platform subscription plan.
 *
 * Plan hierarchy:
 *   free (1) < creator (2) < scale (3) < unlimited (4)
 */
final class PlanFeatures
{
    public const PLAN_FREE = 'free';

    public const PLAN_CREATOR = 'creator';

    public const PLAN_SCALE = 'scale';

    public const PLAN_UNLIMITED = 'unlimited';

    /** @var array<string, int> */
    private const PLAN_RANKS = [
        self::PLAN_FREE => 1,
        self::PLAN_CREATOR => 2,
        self::PLAN_SCALE => 3,
        self::PLAN_UNLIMITED => 4,
    ];

    /** @var array<string, string> */
    private const PLAN_NAMES = [
        self::PLAN_FREE => 'Free',
        self::PLAN_CREATOR => 'Creator',
        self::PLAN_SCALE => 'Scale',
        self::PLAN_UNLIMITED => 'Unlimited',
    ];

    /**
     * Map of seller feature keys to the minimum required plan slug.
     *
     * @var array<string, string>
     */
    public const FEATURES = [
        // Available on all plans (Free+)
        'trial' => self::PLAN_FREE,
        'accesses' => self::PLAN_FREE,
        'launches' => self::PLAN_FREE,
        'utm' => self::PLAN_FREE,
        'reminders' => self::PLAN_FREE,
        'api' => self::PLAN_FREE,
        'referral' => self::PLAN_FREE,
        'statistics' => self::PLAN_FREE,

        // Creator+
        'user_auth' => self::PLAN_CREATOR,
        'broadcast' => self::PLAN_CREATOR,

        // Scale+
        'push_notifications' => self::PLAN_SCALE,
        'permissions' => self::PLAN_SCALE,

        // Unlimited only
        'promo_codes' => self::PLAN_UNLIMITED,
        'recurring_payments' => self::PLAN_UNLIMITED,
        'delete_visitors' => self::PLAN_UNLIMITED,
    ];

    public static function requiredPlan(string $feature): string
    {
        return self::FEATURES[$feature] ?? self::PLAN_FREE;
    }

    public static function planDisplayName(string $slug): string
    {
        $normalized = strtolower(trim($slug));

        return self::PLAN_NAMES[$normalized] ?? ucfirst($normalized !== '' ? $normalized : self::PLAN_FREE);
    }

    public static function planRank(string $slug): int
    {
        $normalized = strtolower(trim($slug));

        return self::PLAN_RANKS[$normalized] ?? self::PLAN_RANKS[self::PLAN_FREE];
    }

    public static function allowsPlan(string $planSlug, string $feature): bool
    {
        $required = self::requiredPlan($feature);

        return self::planRank($planSlug) >= self::planRank($required);
    }

    public static function planSlugForUser(int $userId): string
    {
        if ($userId <= 0) {
            return self::PLAN_FREE;
        }

        $sub = RevenueLimitService::ensureSubscription($userId);
        $plan = RevenueLimitService::planById((int) ($sub['plan_id'] ?? 0));

        return strtolower(trim((string) ($plan['slug'] ?? self::PLAN_FREE)));
    }

    public static function allowsUser(int $userId, string $feature): bool
    {
        $required = self::requiredPlan($feature);
        if ($required === self::PLAN_FREE) {
            return true;
        }

        return self::allowsPlan(self::planSlugForUser($userId), $feature);
    }

    public static function allowsStore(int $storeId, string $feature): bool
    {
        $required = self::requiredPlan($feature);
        if ($required === self::PLAN_FREE) {
            return true;
        }

        $ownerId = RevenueLimitService::ownerForStore($storeId);
        if ($ownerId === null || $ownerId <= 0) {
            return true;
        }

        return self::allowsUser($ownerId, $feature);
    }

    /**
     * @return array{current_slug: string, current_name: string, required_slug: string, required_name: string}
     */
    public static function denialDetails(int $userId, string $feature): array
    {
        $currentSlug = self::planSlugForUser($userId);
        $requiredSlug = self::requiredPlan($feature);

        return [
            'current_slug' => $currentSlug,
            'current_name' => self::planDisplayName($currentSlug),
            'required_slug' => $requiredSlug,
            'required_name' => self::planDisplayName($requiredSlug),
        ];
    }

    /** @return list<string> */
    public static function featuresForPlan(string $planSlug): array
    {
        $list = [];
        foreach (self::FEATURES as $feature => $minPlan) {
            if (self::allowsPlan($planSlug, $feature)) {
                $list[] = $feature;
            }
        }

        return $list;
    }
}
