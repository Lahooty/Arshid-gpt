<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Authorization;

use DateTimeImmutable;
use DateTimeZone;

final class ResponsibilityPolicyEvaluator
{
    /**
     * Scope schema:
     * - {"mode":"all"}
     * - {"mode":"assigned"} requires context.assigned_user_id to match the actor.
     * - {"mode":"allowlist","field":"category_id","values":[1,2]} restricts a context field.
     *
     * Constraints may include max_amount, max_quantity, max_discount_percent,
     * allowed_statuses, and expires_at (ISO-8601).
     *
     * @param array<string, mixed>|null $scope
     * @param array<string, mixed>|null $constraints
     * @param array<string, mixed> $context
     */
    public function allows(
        ?array $scope,
        ?array $constraints,
        int $actorUserId,
        array $context,
        ?DateTimeImmutable $now = null,
    ): bool
    {
        $scope ??= ['mode' => 'all'];
        $constraints ??= [];

        if (array_diff(array_keys($scope), ['mode', 'field', 'values']) !== []
            || array_diff(array_keys($constraints), [
                'max_amount',
                'max_quantity',
                'max_discount_percent',
                'allowed_statuses',
                'expires_at',
            ]) !== []) {
            return false;
        }

        $mode = $scope['mode'] ?? 'all';

        if ($mode === 'assigned' && (int) ($context['assigned_user_id'] ?? 0) !== $actorUserId) {
            return false;
        }

        if ($mode === 'allowlist') {
            $field = $scope['field'] ?? null;
            $values = $scope['values'] ?? [];
            if (! is_string($field) || $field === '' || ! is_array($values) || $values === []
                || ! array_key_exists($field, $context)) {
                return false;
            }
            if (in_array($context[$field], $values, true) === false) {
                return false;
            }
        } elseif ($mode !== 'all' && $mode !== 'assigned') {
            return false;
        } elseif (array_key_exists('field', $scope) || array_key_exists('values', $scope)) {
            return false;
        }

        if (array_key_exists('expires_at', $constraints)) {
            if (! is_string($constraints['expires_at']) || $constraints['expires_at'] === '') {
                return false;
            }

            try {
                $currentTime = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
                $expiresAt = new DateTimeImmutable($constraints['expires_at']);
                if ($currentTime >= $expiresAt) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        foreach (['max_amount' => 'amount', 'max_quantity' => 'quantity', 'max_discount_percent' => 'discount_percent'] as $limit => $field) {
            if (array_key_exists($limit, $constraints)) {
                if (! is_numeric($constraints[$limit]) || ! is_finite((float) $constraints[$limit])
                    || (float) $constraints[$limit] < 0 || ! isset($context[$field])
                    || ! is_numeric($context[$field]) || ! is_finite((float) $context[$field])
                    || (float) $context[$field] < 0 || (float) $context[$field] > (float) $constraints[$limit]) {
                    return false;
                }
            }
        }

        if (array_key_exists('allowed_statuses', $constraints)) {
            if (! is_array($constraints['allowed_statuses']) || $constraints['allowed_statuses'] === []
                || array_filter($constraints['allowed_statuses'], static fn (mixed $status): bool => ! is_string($status) || $status === '') !== []
                || ! isset($context['status']) || ! is_string($context['status'])
                || in_array($context['status'], $constraints['allowed_statuses'], true) === false) {
                return false;
            }
        }

        return true;
    }
}
