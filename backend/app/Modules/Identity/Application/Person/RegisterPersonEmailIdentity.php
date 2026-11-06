<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Person;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Domain\Person\Person;
use Modules\Identity\Domain\Person\PersonIdentityKey;
use Modules\Identity\Domain\Person\PersonIdentityStatus;
use Modules\Identity\Domain\Person\PersonIdentityType;

final class RegisterPersonEmailIdentity
{
    public function execute(Person $person, string $email, PersonIdentityStatus $status): void
    {
        $normalizedEmail = mb_strtolower(trim($email));
        if (filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['email' => 'نشانی ایمیل معتبر نیست.']);
        }

        $identityKey = PersonIdentityKey::from(PersonIdentityType::EMAIL, $normalizedEmail);
        $existing = DB::table('person_login_identities')
            ->where('identity_key', $identityKey->value)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            if ((string) $existing->person_id !== $person->id) {
                throw ValidationException::withMessages(['email' => 'این ایمیل قبلاً به هویت دیگری متصل شده است.']);
            }

            $wasVerified = $existing->status === PersonIdentityStatus::VERIFIED->value;
            $nextStatus = $wasVerified || $status === PersonIdentityStatus::VERIFIED
                ? PersonIdentityStatus::VERIFIED
                : $status;

            DB::table('person_login_identities')->where('id', $existing->id)->update([
                'status' => $nextStatus->value,
                'verified_at' => $nextStatus === PersonIdentityStatus::VERIFIED ? ($existing->verified_at ?? now()) : null,
                'revoked_at' => null,
                'updated_at' => now(),
            ]);

            if (! $wasVerified && $nextStatus === PersonIdentityStatus::VERIFIED) {
                $this->audit($person, (string) $existing->id, 'identity_verified', $nextStatus);
            }

            return;
        }

        $identityId = (string) Str::uuid();
        $verifiedAt = $status === PersonIdentityStatus::VERIFIED ? now() : null;

        DB::table('person_login_identities')->insert([
            'id' => $identityId,
            'person_id' => $person->id,
            'identity_type' => PersonIdentityType::EMAIL->value,
            'provider' => null,
            'identity_key' => $identityKey->value,
            'identifier_ciphertext' => Crypt::encryptString($normalizedEmail),
            'country_code' => $person->countryCode->value,
            'status' => $status->value,
            'verified_at' => $verifiedAt,
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit($person, $identityId, 'identity_created', $status);
        if ($status === PersonIdentityStatus::VERIFIED) {
            $this->audit($person, $identityId, 'identity_verified', $status);
        }
    }

    private function audit(Person $person, string $identityId, string $action, PersonIdentityStatus $status): void
    {
        DB::table('person_identity_audits')->insert([
            'id' => (string) Str::uuid(),
            'person_id' => $person->id,
            'subject_type' => 'login_identity',
            'subject_id' => $identityId,
            'action' => $action,
            'actor_type' => 'person',
            'actor_id' => $person->id,
            'metadata' => json_encode([
                'identity_type' => PersonIdentityType::EMAIL->value,
                'status' => $status->value,
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
