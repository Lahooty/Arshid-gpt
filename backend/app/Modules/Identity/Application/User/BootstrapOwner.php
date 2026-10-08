<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Domain\Authorization\RoleClass;
use Modules\Identity\Domain\Person\Person;
use Modules\Settings\Domain\Site\SiteCountryCode;

final class BootstrapOwner
{
    public function execute(
        string $name,
        string $email,
        string $password,
        SiteCountryCode $countryCode,
    ): User {
        return DB::transaction(function () use ($name, $email, $password, $countryCode): User {
            $tenantId = (string) Str::uuid();
            $person = Person::create($countryCode);

            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'person_id' => $person->id,
                'status' => 'active',
            ]);

            DB::table('tenant_settings')->insert([
                'tenant_id' => $tenantId,
                'country_code' => $countryCode->value,
                'timezone' => 'UTC',
                'calendar_system' => 'gregorian',
                'locale' => 'en',
                'week_starts_on' => 1,
                'use_24_hour_clock' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('accounts')->insert([
                'tenant_id' => $tenantId,
                'owner_user_id' => $user->id,
                'name' => $name,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $membershipId = DB::table('identity_memberships')->insertGetId([
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $roleId = DB::table('identity_roles')->insertGetId([
                'tenant_id' => $tenantId,
                'name' => 'System Owner',
                'code' => 'system_owner',
                'role_class' => RoleClass::OWNER->value,
                'level' => 1000,
                'is_system' => true,
                'grants_all_permissions' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $groupId = DB::table('identity_groups')->insertGetId([
                'tenant_id' => $tenantId,
                'name' => 'System Owners',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('identity_group_roles')->insert([
                'group_id' => $groupId,
                'role_id' => $roleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('identity_user_groups')->insert([
                'membership_id' => $membershipId,
                'group_id' => $groupId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $user->refresh();
        });
    }
}
