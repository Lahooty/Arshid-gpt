<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use InvalidArgumentException;
use Modules\Content\Domain\Page\ContentPageLifecyclePolicy;
use PHPUnit\Framework\TestCase;

final class ContentPageLifecyclePolicyTest extends TestCase
{
    private ContentPageLifecyclePolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new ContentPageLifecyclePolicy;
    }

    public function test_draft_and_published_pages_can_be_saved(): void
    {
        self::assertTrue($this->policy->canSave(null, 'draft'));
        self::assertTrue($this->policy->canSave(null, 'published'));
        self::assertTrue($this->policy->canSave('draft', 'draft'));
        self::assertTrue($this->policy->canSave('published', 'published'));
        self::assertTrue($this->policy->canSave('published', 'draft'));
    }

    public function test_waiting_pages_cannot_be_saved_and_rejected_pages_can_only_reopen_as_draft(): void
    {
        self::assertFalse($this->policy->canSave('waiting', 'waiting'));
        self::assertFalse($this->policy->canSave('waiting', 'draft'));
        self::assertFalse($this->policy->canSave('rejected', 'rejected'));
        self::assertFalse($this->policy->canSave('rejected', 'published'));
        self::assertTrue($this->policy->canSave('rejected', 'draft'));
    }

    public function test_unknown_current_or_target_statuses_are_rejected(): void
    {
        self::assertFalse($this->policy->canSave('unknown', 'draft'));
        self::assertFalse($this->policy->canSave('draft', 'unknown'));
        self::assertFalse($this->policy->canSave(null, 'waiting'));
        self::assertFalse($this->policy->canSave('published', 'waiting'));
    }

    public function test_only_draft_can_be_submitted(): void
    {
        self::assertTrue($this->policy->canSubmit('draft'));
        self::assertFalse($this->policy->canSubmit('waiting'));
        self::assertFalse($this->policy->canSubmit('published'));
        self::assertFalse($this->policy->canSubmit('rejected'));
        self::assertFalse($this->policy->canSubmit('unknown'));
    }

    public function test_only_waiting_content_can_be_reviewed(): void
    {
        self::assertTrue($this->policy->canReview('waiting'));
        self::assertFalse($this->policy->canReview('draft'));
        self::assertFalse($this->policy->canReview('published'));
        self::assertFalse($this->policy->canReview('rejected'));
        self::assertFalse($this->policy->canReview('unknown'));
    }

    public function test_review_decision_and_rejection_reason_are_validated(): void
    {
        self::assertTrue($this->policy->isValidReviewDecision('approve'));
        self::assertTrue($this->policy->isValidReviewDecision('reject'));
        self::assertFalse($this->policy->isValidReviewDecision('publish'));
        self::assertTrue($this->policy->hasRejectionReason(' Please revise '));
        self::assertFalse($this->policy->hasRejectionReason(null));
        self::assertFalse($this->policy->hasRejectionReason('   '));
        self::assertSame('published', $this->policy->statusForDecision('approve'));
        self::assertSame('rejected', $this->policy->statusForDecision('reject'));
    }

    public function test_unknown_review_decision_cannot_become_a_rejection(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->policy->statusForDecision('publish');
    }
}
