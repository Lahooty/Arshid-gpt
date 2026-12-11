<?php

declare(strict_types=1);

namespace Modules\Content\Integration\Events;

use App\Infrastructure\EventBus\MandatoryAggregateIntegrationEvent;
use DateTimeImmutable;

final readonly class ContentPageUnpublished implements MandatoryAggregateIntegrationEvent
{
    public function __construct(
        private int $pageId,
        private DateTimeImmutable $occurredAt,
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
        return 'content.page.unpublished';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return ['page_id' => $this->pageId];
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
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
