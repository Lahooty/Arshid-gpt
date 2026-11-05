<?php

declare(strict_types=1);

namespace Modules\Content\Integration\Events;

use App\Infrastructure\EventBus\MandatoryAggregateIntegrationEvent;
use DateTimeImmutable;

final readonly class ContentPagePublished implements MandatoryAggregateIntegrationEvent
{
    public function __construct(
        private int $pageId,
        private string $title,
        private string $slug,
        private DateTimeImmutable $publishedAt,
    ) {}

    public function aggregateType(): string
    {
        return 'content.page';
    }

    public function aggregateId(): string
    {
        return (string) $this->pageId;
    }

    public function eventType(): string
    {
        return 'content.page.published';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'page_id' => $this->pageId,
            'title' => $this->title,
            'slug' => $this->slug,
        ];
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function deduplicationKey(): ?string
    {
        return null;
    }

    public function correlationId(): ?string
    {
        return null;
    }

    public function causationId(): ?string
    {
        return null;
    }
}
