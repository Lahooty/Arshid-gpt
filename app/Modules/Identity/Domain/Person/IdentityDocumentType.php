<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Person;

enum IdentityDocumentType: string
{
    case NATIONAL_ID = 'national_id';
    case PASSPORT = 'passport';
    case RESIDENCE_PERMIT = 'residence_permit';
    case DRIVER_LICENSE = 'driver_license';
    case BIRTH_CERTIFICATE = 'birth_certificate';
    case TAX_ID = 'tax_id';
    case OTHER = 'other';
}
