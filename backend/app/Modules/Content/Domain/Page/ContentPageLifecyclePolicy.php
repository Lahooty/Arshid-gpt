<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Page;

use InvalidArgumentException;

final class ContentPageLifecyclePolicy
{
    private const SAVE_TARGET_STATUSES = ['draft', 'published'];

    private const KNOWN_STATUSES = ['draft', 'waiting', 'published', 'rejected'];

    public function canSave(?string $currentStatus, string $targetStatus): bool
    {
        if (! in_array($targetStatus, self::SAVE_TARGET_STATUSES, true)) {
            return false;
        }

        if ($currentStatus === null) {
            return true;
        }

        if (! in_array($currentStatus, self::KNOWN_STATUSES, true) || $currentStatus === 'waiting') {
            return false;
        }

        return $currentStatus !== 'rejected' || $targetStatus === 'draft';
    }

    public function canSubmit(string $currentStatus): bool
    {
        return $currentStatus === 'draft';
    }

    public function canReview(string $currentStatus): bool
    {
        return $currentStatus === 'waiting';
    }

    public function isValidReviewDecision(string $decision): bool
    {
        return in_array($decision, ['approve', 'reject'], true);
    }

    public function hasRejectionReason(?string $note): bool
    {
        return trim((string) $note) !== '';
    }

    public function statusForDecision(string $decision): string
    {
        return match ($decision) {
            'approve' => 'published',
            'reject' => 'rejected',
            default => throw new InvalidArgumentException('Invalid content review decision.'),
        };
    }
}
