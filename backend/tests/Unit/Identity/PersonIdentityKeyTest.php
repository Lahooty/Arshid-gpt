<?php

declare(strict_types=1);

use Modules\Identity\Domain\Person\PersonIdentityKey;
use Modules\Identity\Domain\Person\PersonIdentityType;

it('creates the same key for equivalent emails', function (): void {
    expect(PersonIdentityKey::from(PersonIdentityType::EMAIL, ' AMIR@Example.COM ')->value)
        ->toBe(PersonIdentityKey::from(PersonIdentityType::EMAIL, 'amir@example.com')->value);
});

it('normalizes phone identities to e164 before hashing', function (): void {
    expect(PersonIdentityKey::from(PersonIdentityType::PHONE, '+98 912-123-4567')->value)
        ->toBe(PersonIdentityKey::from(PersonIdentityType::PHONE, '+989121234567')->value);
});

it('requires a provider for external identities', function (): void {
    expect(fn (): PersonIdentityKey => PersonIdentityKey::from(PersonIdentityType::GOOGLE, 'subject'))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects non-e164 phone identities', function (): void {
    expect(fn (): PersonIdentityKey => PersonIdentityKey::from(PersonIdentityType::PHONE, '09121234567'))
        ->toThrow(InvalidArgumentException::class);
});
