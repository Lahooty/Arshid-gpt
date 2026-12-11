<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Application\Person\RegisterPersonPhoneIdentity;
use Modules\Identity\Domain\Person\Person;
use Modules\Identity\Domain\Person\PersonIdentityKey;
use Modules\Identity\Domain\Person\PersonIdentityType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class PersonPhoneIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_registers_normalized_phone_as_unverified_encrypted_identity(): void
    {
        $person = $this->createPerson();

        app(RegisterPersonPhoneIdentity::class)->execute($person, '۰۹۱۲۱۲۳۴۵۶۷', 'ir');

        $identity = DB::table('person_login_identities')->where('person_id', $person->id)->first();

        self::assertNotNull($identity);
        self::assertSame('phone', $identity->identity_type);
        self::assertSame('unverified', $identity->status);
        self::assertSame('IR', $identity->country_code);
        self::assertNull($identity->verified_at);
        self::assertNull($identity->revoked_at);
        self::assertSame('+989121234567', Crypt::decryptString($identity->identifier_ciphertext));
        self::assertNotSame('+989121234567', $identity->identifier_ciphertext);
        $audit = DB::table('person_identity_audits')
            ->where('person_id', $person->id)
            ->where('subject_id', $identity->id)
            ->where('action', 'identity_created')
            ->first();
        self::assertNotNull($audit);
        self::assertNull($audit->actor_type);
        self::assertNull($audit->actor_id);
        $metadata = json_decode($audit->metadata, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('phone', $metadata['identity_type']);
        self::assertSame('unverified', $metadata['status']);
        self::assertArrayNotHasKey('phone', $metadata);
        self::assertArrayNotHasKey('identifier', $metadata);
    }

    public function test_same_phone_cannot_be_owned_by_a_different_person(): void
    {
        $first = $this->createPerson();
        $second = $this->createPerson();
        $service = app(RegisterPersonPhoneIdentity::class);

        $service->execute($first, '+989121234567', 'IR');

        try {
            $service->execute($second, '+98 912 123 4567', 'IR');
            self::fail('A phone identity must not be assigned to two persons.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('phone', $exception->errors());
        }

        self::assertSame(1, DB::table('person_login_identities')->where('identity_type', 'phone')->count());
    }

    public function test_re_registering_the_same_phone_for_the_same_person_is_idempotent(): void
    {
        $person = $this->createPerson();
        $service = app(RegisterPersonPhoneIdentity::class);

        $service->execute($person, '+989121234567', 'IR');
        $service->execute($person, '۰۹۱۲۱۲۳۴۵۶۷', 'IR');

        self::assertSame(1, DB::table('person_login_identities')->where('person_id', $person->id)->count());
        self::assertSame(1, DB::table('person_identity_audits')
            ->where('person_id', $person->id)
            ->where('action', 'identity_created')
            ->count());
    }

    public function test_re_registration_cannot_verify_an_existing_unverified_identity(): void
    {
        $person = $this->createPerson();
        $service = app(RegisterPersonPhoneIdentity::class);

        $service->execute($person, '+989121234567', 'IR');
        $identity = DB::table('person_login_identities')->where('person_id', $person->id)->first();

        self::assertSame('unverified', $identity->status);
        self::assertNull($identity->verified_at);
    }

    public function test_re_registration_does_not_downgrade_an_existing_verified_identity(): void
    {
        $person = $this->createPerson();
        $identityId = $this->insertIdentity($person, '+989121234567', 'verified');

        app(RegisterPersonPhoneIdentity::class)->execute($person, '۰۹۱۲۱۲۳۴۵۶۷', 'IR');

        $identity = DB::table('person_login_identities')->where('id', $identityId)->first();

        self::assertSame('verified', $identity->status);
        self::assertNotNull($identity->verified_at);
        self::assertNull($identity->revoked_at);
    }

    public function test_revoked_phone_identity_cannot_be_reactivated_by_registration(): void
    {
        $person = $this->createPerson();
        $identityId = $this->insertIdentity($person, '+989121234567', 'revoked', now());

        try {
            app(RegisterPersonPhoneIdentity::class)->execute($person, '+989121234567', 'IR');
            self::fail('A revoked phone identity must not be reactivated by registration.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('phone', $exception->errors());
        }

        $identity = DB::table('person_login_identities')->where('id', $identityId)->first();
        self::assertSame('revoked', $identity->status);
        self::assertNotNull($identity->revoked_at);
    }

    public function test_invalid_phone_or_region_is_rejected_without_persisting_identity(): void
    {
        $person = $this->createPerson();

        try {
            app(RegisterPersonPhoneIdentity::class)->execute($person, '12345', 'IR');
            self::fail('Invalid phone input must be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('phone', $exception->errors());
        }

        self::assertSame(0, DB::table('person_login_identities')->where('person_id', $person->id)->count());
    }

    private function insertIdentity(Person $person, string $phone, string $status, mixed $revokedAt = null): string
    {
        $id = (string) Str::uuid();
        $now = now();

        DB::table('person_login_identities')->insert([
            'id' => $id,
            'person_id' => $person->id,
            'identity_type' => PersonIdentityType::PHONE->value,
            'provider' => null,
            'identity_key' => PersonIdentityKey::fromPhoneInput($phone)->value,
            'identifier_ciphertext' => Crypt::encryptString($phone),
            'country_code' => 'IR',
            'status' => $status,
            'verified_at' => $status === 'verified' ? $now : null,
            'revoked_at' => $revokedAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $id;
    }

    private function createPerson(): Person
    {
        $person = Person::create(SiteCountryCode::AZ);

        DB::table('persons')->insert([
            'id' => $person->id,
            'country_code' => $person->countryCode->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $person;
    }
}
