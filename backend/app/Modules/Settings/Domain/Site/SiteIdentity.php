<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

use InvalidArgumentException;

final readonly class SiteIdentity
{
    public function __construct(
        public string $name,
        public string $title,
        public ?string $tagline = null,
        public ?string $description = null,
        public ?string $logoUrl = null,
        public ?string $faviconUrl = null,
        public ?string $contactEmail = null,
        public ?string $contactPhone = null,
        public ?string $address = null,
        public string $status = 'active',
        public ?string $maintenanceMessage = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Site name is required.');
        }

        if (trim($title) === '') {
            throw new InvalidArgumentException('Site title is required.');
        }

        if (! in_array($status, ['active', 'maintenance'], true)) {
            throw new InvalidArgumentException('Invalid site status.');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'tagline' => $this->tagline,
            'description' => $this->description,
            'logo_url' => $this->logoUrl,
            'favicon_url' => $this->faviconUrl,
            'contact_email' => $this->contactEmail,
            'contact_phone' => $this->contactPhone,
            'address' => $this->address,
            'status' => $this->status,
            'maintenance_message' => $this->maintenanceMessage,
        ];
    }
}
