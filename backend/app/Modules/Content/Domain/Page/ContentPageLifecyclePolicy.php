<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Page;

final class ContentPageLifecyclePolicy
{
    public function canSave(?string $currentStatus, string $targetStatus): bool
    {
        if ($currentStatus === 'waiting') {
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
        return $decision === 'approve' ? 'published' : 'rejected';
    }
}
