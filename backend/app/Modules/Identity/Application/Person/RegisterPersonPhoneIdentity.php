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
    public function execute(
        Person $person,
        string $phone,
        string $region,
        PersonIdentityStatus $status = PersonIdentityStatus::UNVERIFIED,
    ): void {
        $normalizedRegion = strtoupper(trim($region));

        try {
            $normalizedPhone = PersonIdentityKey::normalizePhone($phone, $normalizedRegion);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'phone' => 'شماره تلفن یا کد کشور معتبر نیست.',
            ]);
        }

        $identityKey = PersonIdentityKey::from(PersonIdentityType::PHONE, $normalizedPhone);

        DB::transaction(function () use ($person, $normalizedPhone, $normalizedRegion, $identityKey, $status): void {
            $existing = DB::table('person_login_identities')
                ->where('identity_key', $identityKey->value)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((string) $existing->person_id !== $person->id) {
                    throw ValidationException::withMessages([
                        'phone' => 'این شماره تلفن قبلاً به هویت دیگری متصل شده است.',
                    ]);
                }

                $wasVerified = $existing->status === PersonIdentityStatus::VERIFIED->value;
                $nextStatus = $wasVerified || $status === PersonIdentityStatus::VERIFIED
                    ? PersonIdentityStatus::VERIFIED
                    : $status;

                DB::table('person_login_identities')->where('id', $existing->id)->update([
                    'status' => $nextStatus->value,
                    'country_code' => $normalizedRegion,
                    'verified_at' => $nextStatus === PersonIdentityStatus::VERIFIED
                        ? ($existing->verified_at ?? now())
                        : null,
                    'revoked_at' => null,
                    'updated_at' => now(),
                ]);

                if (! $wasVerified && $nextStatus === PersonIdentityStatus::VERIFIED) {
                    $this->audit($person, (string) $existing->id, 'identity_verified', $nextStatus, $normalizedRegion);
                }

                return;
            }

            $identityId = (string) Str::uuid();
            $verifiedAt = $status === PersonIdentityStatus::VERIFIED ? now() : null;

            DB::table('person_login_identities')->insert([
                'id' => $identityId,
                'person_id' => $person->id,
                'identity_type' => PersonIdentityType::PHONE->value,
                'provider' => null,
                'identity_key' => $identityKey->value,
                'identifier_ciphertext' => Crypt::encryptString($normalizedPhone),
                'country_code' => $normalizedRegion,
                'status' => $status->value,
                'verified_at' => $verifiedAt,
                'revoked_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit($person, $identityId, 'identity_created', $status, $normalizedRegion);
            if ($status === PersonIdentityStatus::VERIFIED) {
                $this->audit($person, $identityId, 'identity_verified', $status, $normalizedRegion);
            }
        });
    }

    private function audit(
        Person $person,
        string $identityId,
        string $action,
        PersonIdentityStatus $status,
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
                'status' => $status->value,
                'country_code' => $region,
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
