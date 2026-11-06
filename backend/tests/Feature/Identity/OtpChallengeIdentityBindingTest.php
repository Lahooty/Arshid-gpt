<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Identity\Domain\Person\Person;
use Modules\Identity\Domain\Person\PersonIdentityKey;
use Modules\Identity\Domain\Person\PersonIdentityType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class OtpChallengeIdentityBindingTest extends TestCase
{
    use RefreshDatabase;

    public function test_challenges_store_identity_reference_and_purpose_instead_of_raw_phone(): void
    {
        self::assertFalse(Schema::hasColumn('identity_otp_challenges', 'phone_e164'));
        self::assertTrue(Schema::hasColumn('identity_otp_challenges', 'identity_id'));
        self::assertTrue(Schema::hasColumn('identity_otp_challenges', 'purpose'));

        [$personId, $identityId] = $this->createPhoneIdentity();

        DB::table('identity_otp_challenges')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => 'tenant-test',
            'identity_id' => $identityId,
            'channel' => 'sms',
            'purpose' => 'phone_verification',
            'code_hash' => hash('sha256', 'test-digest'),
            'attempts' => 0,
            'max_attempts' => 5,
            'expires_at' => now()->addMinutes(5),
            'consumed_at' => null,
            'provider_reference' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        self::assertDatabaseHas('identity_otp_challenges', [
            'tenant_id' => 'tenant-test',
            'identity_id' => $identityId,
            'purpose' => 'phone_verification',
        ]);
        self::assertNotSame('', $personId);
    }

    public function test_challenge_cannot_reference_a_nonexistent_identity(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('identity_otp_challenges')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => 'tenant-test',
            'identity_id' => (string) Str::uuid(),
            'channel' => 'sms',
            'purpose' => 'phone_verification',
            'code_hash' => hash('sha256', 'test-digest'),
            'attempts' => 0,
            'max_attempts' => 5,
            'expires_at' => now()->addMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{string, string} */
    private function createPhoneIdentity(): array
    {
        $person = Person::create(SiteCountryCode::AZ);
        DB::table('persons')->insert([
            'id' => $person->id,
            'country_code' => $person->countryCode->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $phone = '+989121234567';
        $identityId = (string) Str::uuid();
        DB::table('person_login_identities')->insert([
            'id' => $identityId,
            'person_id' => $person->id,
            'identity_type' => PersonIdentityType::PHONE->value,
            'provider' => null,
            'identity_key' => PersonIdentityKey::fromPhoneInput($phone)->value,
            'identifier_ciphertext' => Crypt::encryptString($phone),
            'country_code' => 'IR',
            'status' => 'unverified',
            'verified_at' => null,
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$person->id, $identityId];
    }
}
