<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Application\Person\PersistPerson;
use Modules\Identity\Application\Person\RegisterPersonEmailIdentity;
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Identity\Domain\Authorization\RoleClass;
use Modules\Identity\Domain\Person\Person;
use Modules\Identity\Domain\Person\PersonIdentityStatus;
use Modules\Settings\Domain\Site\SiteCountryCode;

final class BootstrapOwner
{
    public function __construct(
        private readonly SidGenerator $sidGenerator,
        private readonly PersistPerson $persistPerson,
        private readonly RegisterPersonEmailIdentity $registerEmailIdentity,
    ) {}

    public function execute(
        string $name,
        string $email,
        string $password,
        SiteCountryCode $countryCode,
        ?string $username = null,
    ): User {
        return DB::transaction(function () use ($name, $email, $password, $countryCode, $username): User {
            abort_if(DB::table('identity_site_owner')->exists(), 409, 'This installation already has an Owner.');

            $tenantId = (string) Str::uuid();
            $person = Person::create($countryCode);
            $this->persistPerson->execute($person);
            $createdAt = now();
            $username = $this->uniqueUsername($username ?: $name);
            $groupCode = GroupCode::OWNER;

            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'person_id' => $person->id,
                'status' => 'active',
                'username' => $username,
            ]);
            $this->registerEmailIdentity->execute($person, $email, PersonIdentityStatus::UNVERIFIED);

            $user->forceFill([
                'group_code' => $groupCode->value,
                'sid' => $this->sidGenerator->generateUnique($username, $groupCode, $createdAt),
                'password_changed_at' => $createdAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->save();

            DB::table('tenant_settings')->updateOrInsert(
                ['id' => 1],
                [
                'country_code' => $countryCode->value,
                'timezone' => 'UTC',
                'calendar_system' => 'gregorian',
                'locale' => 'en',
                'week_starts_on' => 1,
                'use_24_hour_clock' => true,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
                ],
            );

            DB::table('accounts')->insert([
                'tenant_id' => $tenantId,
                'owner_user_id' => $user->id,
                'name' => $name,
                'status' => 'active',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            DB::table('identity_site_owner')->insert([
                'user_id' => $user->id,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $membershipId = DB::table('identity_memberships')->insertGetId([
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $roleId = DB::table('identity_roles')->insertGetId([
                'tenant_id' => $tenantId,
                'name' => 'System Owner',
                'code' => 'system_owner',
                'role_class' => RoleClass::OWNER->value,
                'level' => 1000,
                'is_system' => true,
                'grants_all_permissions' => true,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            DB::table('identity_user_roles')->insert([
                'user_id' => $user->id,
                'role_id' => $roleId,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $groupId = DB::table('identity_groups')->insertGetId([
                'tenant_id' => $tenantId,
                'name' => 'System Owners',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            DB::table('identity_group_roles')->insert([
                'group_id' => $groupId,
                'role_id' => $roleId,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            DB::table('identity_user_groups')->insert([
                'membership_id' => $membershipId,
                'user_id' => $user->id,
                'group_id' => $groupId,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            return $user->refresh();
        });
    }

    private function uniqueUsername(string $value): string
    {
        $base = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($value)) ?? '');
        if ($base === '') {
            $base = 'user';
        }
        $username = substr($base, 0, 64);

        while (User::query()->where('username', $username)->exists()) {
            $suffix = Str::lower(Str::random(6));
            $username = substr($base, 0, 58).$suffix;
        }

        return $username;
    }
}
