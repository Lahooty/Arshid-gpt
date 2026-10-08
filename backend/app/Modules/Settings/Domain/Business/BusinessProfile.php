<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Business;

use InvalidArgumentException;

final readonly class BusinessProfile
{
    public function __construct(
        public string $entityType,
        public string $name,
        public ?string $registrationNumber = null,
        public ?string $nationalId = null,
        public ?string $contactName = null,
        public string $address = '',
        public string $phone = '',
        public ?string $landline = null,
        public ?string $email = null,
        public ?int $employeeCount = null,
    ) {
        if (! in_array($entityType, ['individual', 'organization'], true)) {
            throw new InvalidArgumentException('Business entity type must be individual or organization.');
        }

        if (trim($name) === '') {
            throw new InvalidArgumentException('Business name is required.');
        }

        if (trim($address) === '' || trim($phone) === '') {
            throw new InvalidArgumentException('Business address and phone are required.');
        }

        if ($employeeCount !== null && $employeeCount < 0) {
            throw new InvalidArgumentException('Employee count cannot be negative.');
        }
    }

    /** @return array<string, string|int|null> */
    public function toArray(): array
    {
        return [
            'entity_type' => $this->entityType,
            'name' => $this->name,
            'registration_number' => $this->registrationNumber,
            'national_id' => $this->nationalId,
            'contact_name' => $this->contactName,
            'address' => $this->address,
            'phone' => $this->phone,
            'landline' => $this->landline,
            'email' => $this->email,
            'employee_count' => $this->employeeCount,
        ];
    }
}
