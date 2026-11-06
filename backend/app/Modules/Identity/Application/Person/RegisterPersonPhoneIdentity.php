<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Person;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Identity\Domain\Person\Person;
use Modules\Identity\Domain\Person\PersonIdentityKey;
use Modules\Identity\Domain\Person\PersonIdentityStatus;
use Modules\Identity\Domain\Person\PersonIdentityType;

final class RegisterPersonPhoneIdentity
{
    public function execute(Person $person, string $phone, string $region): void
    {
        $normalizedRegion = strtoupper(trim($region));

        try {
            $normalizedPhone = PersonIdentityKey::normalizePhone($phone, $normalizedRegion);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'phone' => 'شماره تلفن یا کد کشور معتبر نیست.',
            ]);
        }

        $identityKey = PersonIdentityKey::from(PersonIdentityType::PHONE, $normalizedPhone);

        DB::transaction(function () use ($person, $normalizedPhone, $normalizedRegion, $identityKey): void {
            $identityId = (string) Str::uuid();
            $now = now();

            // The unique identity_key index is the concurrency boundary. INSERT IGNORE/ON CONFLICT
            // lets a concurrent registration win without leaving a failed transaction behind.
            $inserted = DB::table('person_login_identities')->insertOrIgnore([
                'id' => $identityId,
                'person_id' => $person->id,
                'identity_type' => PersonIdentityType::PHONE->value,
                'provider' => null,
                'identity_key' => $identityKey->value,
                'identifier_ciphertext' => Crypt::encryptString($normalizedPhone),
                'country_code' => $normalizedRegion,
                'status' => PersonIdentityStatus::UNVERIFIED->value,
                'verified_at' => null,
                'revoked_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 1) {
                $this->audit($person, $identityId, 'identity_created', $normalizedRegion);

                return;
            }

            $existing = DB::table('person_login_identities')
                ->where('identity_key', $identityKey->value)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                throw new \RuntimeException('Phone identity insert conflicted but the existing identity could not be loaded.');
            }

            if ((string) $existing->person_id !== $person->id) {
                throw ValidationException::withMessages([
                    'phone' => 'این شماره تلفن قبلاً به هویت دیگری متصل شده است.',
                ]);
            }

            if ($existing->status === PersonIdentityStatus::REVOKED->value || $existing->revoked_at !== null) {
                throw ValidationException::withMessages([
                    'phone' => 'این هویت تلفنی لغو شده و برای اتصال مجدد به فرایند بازیابی امن نیاز دارد.',
                ]);
            }

            // Re-registration is idempotent. It must never verify, downgrade, or revive an identity.
            DB::table('person_login_identities')->where('id', $existing->id)->update([
                'country_code' => $normalizedRegion,
                'updated_at' => $now,
            ]);
        });
    }

    private function audit(
        Person $person,
        string $identityId,
        string $action,
        string $region,
    ): void {
        DB::table('person_identity_audits')->insert([
            'id' => (string) Str::uuid(),
            'person_id' => $person->id,
            'subject_type' => 'login_identity',
            'subject_id' => $identityId,
            'action' => $action,
            'actor_type' => 'person',
            'actor_id' => $person->id,
            'metadata' => json_encode([
                'identity_type' => PersonIdentityType::PHONE->value,
                'status' => PersonIdentityStatus::UNVERIFIED->value,
                'country_code' => $region,
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
