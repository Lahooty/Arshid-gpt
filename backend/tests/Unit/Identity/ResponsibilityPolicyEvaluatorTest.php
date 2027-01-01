<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use Illuminate\Support\Carbon;
use Modules\Identity\Domain\Authorization\ResponsibilityPolicyEvaluator;
use PHPUnit\Framework\TestCase;

final class ResponsibilityPolicyEvaluatorTest extends TestCase
{
    public function test_assigned_scope_fails_closed_without_persisted_assignment_context(): void
    {
        $evaluator = new ResponsibilityPolicyEvaluator;

        self::assertFalse($evaluator->allows(['mode' => 'assigned'], [], 42, []));
        self::assertFalse($evaluator->allows(['mode' => 'assigned'], [], 42, ['assigned_user_id' => 7]));
        self::assertTrue($evaluator->allows(['mode' => 'assigned'], [], 42, ['assigned_user_id' => 42]));
    }

    public function test_allowlist_scope_fails_closed_when_context_field_is_missing_or_not_allowed(): void
    {
        $evaluator = new ResponsibilityPolicyEvaluator;
        $scope = ['mode' => 'allowlist', 'field' => 'category_id', 'values' => [10, 20]];

        self::assertFalse($evaluator->allows($scope, [], 42, []));
        self::assertFalse($evaluator->allows($scope, [], 42, ['category_id' => 30]));
        self::assertTrue($evaluator->allows($scope, [], 42, ['category_id' => 10]));
        self::assertFalse($evaluator->allows($scope, [], 42, ['category_id' => '10']));
    }

    public function test_numeric_limits_allow_the_boundary_and_deny_values_above_it(): void
    {
        $evaluator = new ResponsibilityPolicyEvaluator;
        $constraints = [
            'max_amount' => 100,
            'max_quantity' => 5,
            'max_discount_percent' => 10,
        ];

        self::assertTrue($evaluator->allows(null, $constraints, 42, [
            'amount' => 100,
            'quantity' => 5,
            'discount_percent' => 10,
        ]));

        self::assertFalse($evaluator->allows(null, $constraints, 42, [
            'amount' => 100.01,
            'quantity' => 5,
            'discount_percent' => 10,
        ]));

        self::assertFalse($evaluator->allows(null, $constraints, 42, [
            'amount' => 100,
            'quantity' => 5,
            'discount_percent' => 10.01,
        ]));
    }

    public function test_missing_or_malformed_constrained_values_fail_closed(): void
    {
        $evaluator = new ResponsibilityPolicyEvaluator;

        self::assertFalse($evaluator->allows(null, ['max_amount' => 100], 42, []));
        self::assertFalse($evaluator->allows(null, ['max_amount' => 'invalid'], 42, ['amount' => 10]));
        self::assertFalse($evaluator->allows(null, ['allowed_statuses' => ['draft']], 42, []));
        self::assertFalse($evaluator->allows(null, ['allowed_statuses' => ['draft']], 42, ['status' => 'published']));
        self::assertTrue($evaluator->allows(null, ['allowed_statuses' => ['draft']], 42, ['status' => 'draft']));
    }

    public function test_expiration_constraint_is_enforced_and_malformed_expiry_fails_closed(): void
    {
        Carbon::setTestNow('2026-10-09 12:00:00 UTC');

        try {
            $evaluator = new ResponsibilityPolicyEvaluator;

            self::assertTrue($evaluator->allows(null, ['expires_at' => '2026-10-09T12:00:01Z'], 42, [], Carbon::now()->toDateTimeImmutable()));
            self::assertFalse($evaluator->allows(null, ['expires_at' => '2026-10-09T12:00:00Z'], 42, [], Carbon::now()->toDateTimeImmutable()));
            self::assertFalse($evaluator->allows(null, ['expires_at' => 'not-a-date'], 42, [], Carbon::now()->toDateTimeImmutable()));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_unknown_scope_and_constraint_keys_fail_closed(): void
    {
        $evaluator = new ResponsibilityPolicyEvaluator;

        self::assertFalse($evaluator->allows(
            ['mode' => 'all', 'unrestricted' => true],
            [],
            42,
            [],
        ));
        self::assertFalse($evaluator->allows(
            null,
            ['max_amout' => 100],
            42,
            ['amount' => 10],
        ));
    }

    public function test_malformed_allowlist_and_negative_or_non_finite_limits_fail_closed(): void
    {
        $evaluator = new ResponsibilityPolicyEvaluator;

        self::assertFalse($evaluator->allows(
            ['mode' => 'allowlist', 'field' => 'category_id', 'values' => []],
            [],
            42,
            ['category_id' => 10],
        ));
        self::assertFalse($evaluator->allows(null, ['max_amount' => -1], 42, ['amount' => 0]));
        self::assertFalse($evaluator->allows(null, ['max_amount' => INF], 42, ['amount' => 0]));
        self::assertFalse($evaluator->allows(null, ['max_amount' => 10], 42, ['amount' => -1]));
    }

    public function test_invalid_status_policy_fails_closed(): void
    {
        $evaluator = new ResponsibilityPolicyEvaluator;

        self::assertFalse($evaluator->allows(
            null,
            ['allowed_statuses' => []],
            42,
            ['status' => 'draft'],
        ));
        self::assertFalse($evaluator->allows(
            null,
            ['allowed_statuses' => ['draft', 1]],
            42,
            ['status' => 'draft'],
        ));
    }

    public function test_unknown_scope_modes_are_denied(): void
    {
        self::assertFalse((new ResponsibilityPolicyEvaluator)->allows(
            ['mode' => 'unrestricted-client-input'],
            [],
            42,
            ['assigned_user_id' => 42],
        ));
    }
}
