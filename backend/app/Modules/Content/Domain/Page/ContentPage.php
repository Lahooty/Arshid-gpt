<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Page;

use InvalidArgumentException;

final readonly class ContentPage
{
    /** @param list<mixed> $blocks */
    public function __construct(
        public ?int $id,
        public string $tenantId,
        public string $title,
        public string $slug,
        public array $blocks,
        public string $status,
        public ?int $authorUserId = null,
        public ?int $currentOwnerUserId = null,
        public ?string $reviewNote = null,
        public ?int $reviewedByUserId = null,
        public ?string $reviewedAt = null,
        public ?string $submittedAt = null,
    ) {
        if (trim($title) === '' || trim($tenantId) === '') {
            throw new InvalidArgumentException('A page requires a tenant and a title.');
        }
        if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            throw new InvalidArgumentException('Page slugs must be lowercase URL-safe segments.');
        }
        if (! in_array($status, ['draft', 'waiting', 'published', 'rejected'], true)) {
            throw new InvalidArgumentException('Page status must be draft, waiting, published, or rejected.');
        }
        foreach ($blocks as $block) {
            if (! is_array($block) || ! isset($block['type'], $block['data']) || ! is_string($block['type']) || ! is_array($block['data'])) {
                throw new InvalidArgumentException('Page content must be structured blocks.');
            }
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'slug' => $this->slug, 'blocks' => $this->blocks, 'status' => $this->status, 'author_user_id' => $this->authorUserId, 'current_owner_user_id' => $this->currentOwnerUserId, 'review_note' => $this->reviewNote, 'reviewed_by_user_id' => $this->reviewedByUserId, 'reviewed_at' => $this->reviewedAt, 'submitted_at' => $this->submittedAt];
    }
}
