<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

final readonly class SiteTypeChangeWarning
{
    public function __construct(
        public string $code,
        public string $title,
        public string $message,
        public string $confirmationField,
        public bool $irreversible,
    ) {}

    public static function between(?SiteType $current, SiteType $target): ?self
    {
        if ($current === null || $current === $target) {
            return null;
        }

        if ($target === SiteType::COMMERCE && $current !== SiteType::COMMERCE) {
            return new self(
                code: 'commerce_activation',
                title: 'Enable online store',
                message: 'Switching to an online store includes store setup costs and increases internet usage.',
                confirmationField: 'confirm_site_type_change',
                irreversible: false,
            );
        }

        if ($current === SiteType::COMMERCE && $target !== SiteType::COMMERCE) {
            return new self(
                code: 'commerce_capabilities_disabled',
                title: 'Commerce capabilities will be disabled',
                message: 'Products, product categories, and product tags are retained by this migration. No destructive cleanup is performed; any later deletion requires a separate, explicitly approved operation.',
                confirmationField: 'confirm_site_type_change',
                irreversible: false,
            );
        }

        return null;
    }

    /** @return array{code: string, title: string, message: string, confirmation_field: string, irreversible: bool} */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'title' => $this->title,
            'message' => $this->message,
            'confirmation_field' => $this->confirmationField,
            'irreversible' => $this->irreversible,
        ];
    }
}
