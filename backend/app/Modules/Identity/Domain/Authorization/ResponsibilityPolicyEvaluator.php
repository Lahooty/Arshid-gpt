<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Authorization;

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
    public function allows(?array $scope, ?array $constraints, int $actorUserId, array $context): bool
    {
        $scope ??= ['mode' => 'all'];
        $constraints ??= [];
        $mode = $scope['mode'] ?? 'all';

        if ($mode === 'assigned' && (int) ($context['assigned_user_id'] ?? 0) !== $actorUserId) {
            return false;
        }

        if ($mode === 'allowlist') {
            $field = $scope['field'] ?? null;
            $values = $scope['values'] ?? [];
            if (! is_string($field) || ! is_array($values) || ! array_key_exists($field, $context)) {
                return false;
            }
            if (in_array($context[$field], $values, true) === false) {
                return false;
            }
        } elseif (in_array($mode, ['all', 'assigned'], true) === false) {
            return false;
        }

        if (isset($constraints['expires_at'])) {
            try {
                if (now()->greaterThanOrEqualTo((string) $constraints['expires_at'])) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        foreach (['max_amount' => 'amount', 'max_quantity' => 'quantity', 'max_discount_percent' => 'discount_percent'] as $limit => $field) {
            if (isset($constraints[$limit])) {
                if (! is_numeric($constraints[$limit]) || ! isset($context[$field]) || ! is_numeric($context[$field])
                    || (float) $context[$field] > (float) $constraints[$limit]) {
                    return false;
                }
            }
        }

        if (isset($constraints['allowed_statuses'])) {
            if (! is_array($constraints['allowed_statuses'])
                || ! isset($context['status'])
                || in_array($context['status'], $constraints['allowed_statuses'], true) === false) {
                return false;
            }
        }

        return true;
    }
}
