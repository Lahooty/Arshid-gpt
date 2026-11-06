<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Application\Person\RegisterPersonPhoneIdentity;
use Modules\Identity\Domain\Person\Person;
use Modules\Identity\Domain\Person\PersonIdentityStatus;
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
        self::assertSame('+989121234567', Crypt::decryptString($identity->identifier_ciphertext));
        self::assertNotSame('+989121234567', $identity->identifier_ciphertext);
        $this->assertDatabaseHas('person_identity_audits', [
            'person_id' => $person->id,
            'subject_id' => $identity->id,
            'action' => 'identity_created',
        ]);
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

    public function test_existing_verified_phone_cannot_be_downgraded_by_re_registration(): void
    {
        $person = $this->createPerson();
        $service = app(RegisterPersonPhoneIdentity::class);

        $service->execute($person, '+989121234567', 'IR', PersonIdentityStatus::VERIFIED);
        $service->execute($person, '۰۹۱۲۱۲۳۴۵۶۷', 'IR', PersonIdentityStatus::UNVERIFIED);

        $identity = DB::table('person_login_identities')->where('person_id', $person->id)->first();

        self::assertSame('verified', $identity->status);
        self::assertNotNull($identity->verified_at);
        self::assertSame(1, DB::table('person_login_identities')->where('person_id', $person->id)->count());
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
