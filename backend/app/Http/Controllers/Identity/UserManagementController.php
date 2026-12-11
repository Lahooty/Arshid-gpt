<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Asset\Application\Services\ResolveUserAvatar;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Person\PersistPerson;
use Modules\Identity\Application\Person\RegisterPersonEmailIdentity;
use Modules\Identity\Application\User\DeleteMember;
use Modules\Identity\Application\User\ReplaceUserRole;
use Modules\Identity\Application\User\SidGenerator;
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Identity\Domain\Authorization\OwnerOnlyPermission;
use Modules\Identity\Domain\Person\Person;
use Modules\Identity\Domain\Person\PersonIdentityStatus;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class UserManagementController extends Controller
{
    public function avatarOptions(Request $request, int $userId, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $actorId = (int) $request->user()->getAuthIdentifier();
        abort_unless(DB::table('users')->where('id', $userId)->whereIn('status', ['active', 'suspended'])->whereNull('deleted_at')->exists(), 404);
        $filters = $request->validate(['q' => ['sometimes', 'string', 'max:160'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = UserMediaAsset::query()->where('tenant_id', $tenantId)
            ->whereIn('owner_user_id', array_values(array_unique([$actorId, $userId])))
            ->where('mime_type', 'like', 'image/%')->where('processing_status', 'ready');
        if (isset($filters['q']) && trim($filters['q']) !== '') $query->where('original_name', 'like', '%'.addcslashes(trim($filters['q']), '%_\\').'%');
        $assets = $query->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 30));
        $assets->through(static fn (UserMediaAsset $asset): array => [
            'id' => (int) $asset->id, 'owner_user_id' => (int) $asset->owner_user_id,
            'original_name' => $asset->original_name, 'mime_type' => $asset->mime_type,
            'width' => $asset->width, 'height' => $asset->height, 'created_at' => $asset->created_at,
            'preview_url' => route('identity.users.avatar-options.preview', ['userId' => $userId, 'assetId' => $asset->id]),
        ]);
        return response()->json(['assets' => $assets]);
    }

    public function avatarOptionPreview(Request $request, int $userId, int $assetId, CurrentAccount $accounts): StreamedResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $actorId = (int) $request->user()->getAuthIdentifier();
        abort_unless(DB::table('users')->where('id', $userId)->whereIn('status', ['active', 'suspended'])->whereNull('deleted_at')->exists(), 404);
        $asset = UserMediaAsset::query()->where('tenant_id', $tenantId)
            ->whereIn('owner_user_id', array_values(array_unique([$actorId, $userId])))
            ->where('mime_type', 'like', 'image/%')->where('processing_status', 'ready')->findOrFail($assetId);
        $derivative = DB::table('user_media_derivatives')->where('tenant_id', $tenantId)
            ->where('owner_user_id', (int) $asset->owner_user_id)->where('asset_id', (int) $asset->id)
            ->where('variant', 'thumbnail')->where('status', 'ready')->orderByDesc('created_at')->first();
        $path = $derivative === null ? (string) $asset->original_path : (string) $derivative->storage_path;
        $disk = Storage::disk('media_private');
        abort_unless($disk->exists($path), 404);
        return response()->stream(static function () use ($disk, $path): void {
            $stream = $disk->readStream($path);
            if (is_resource($stream)) { fpassthru($stream); fclose($stream); }
        }, 200, [
            'Content-Type' => $derivative === null ? (string) $asset->mime_type : 'image/webp',
            'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Cache-Control' => 'private, max-age=60',
        ]);
    }

    public function updateMemberProfile(Request $request, int $userId, CurrentAccount $accounts, ResolveUserAvatar $avatars): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:160'], 'avatar_asset_id' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        $tenantId = $this->tenantId($request, $accounts);
        $avatarProvided = array_key_exists('avatar_asset_id', $validated);
        $actorId = (int) $request->user()->getAuthIdentifier();
        $member = DB::transaction(function () use ($request, $userId, $tenantId, $validated, $avatarProvided, $avatars, $actorId): array {
            abort_if(DB::table('identity_site_owner')->where('user_id', $userId)->exists(), 403, 'The installation Owner profile is protected.');
            $target = User::query()->whereKey($userId)->lockForUpdate()->first();
            abort_if($target === null, 404, 'User not found.');
            abort_unless(in_array($target->status, ['active', 'suspended'], true) && $target->deleted_at === null, 409, 'This user is not active in this installation.');
            $beforeName = (string) $target->name;
            $beforeAvatarAssetId = $target->avatar_asset_id === null ? null : (int) $target->avatar_asset_id;
            $nextAvatarAssetId = $beforeAvatarAssetId;
            $avatarAssetOwnerId = null;
            if ($avatarProvided) {
                $nextAvatarAssetId = $validated['avatar_asset_id'] === null ? null : (int) $validated['avatar_asset_id'];
                if ($nextAvatarAssetId !== null) {
                    $avatarAsset = $avatars->assertSelectableForTarget($nextAvatarAssetId, $tenantId, $actorId, $userId, true);
                    $avatarAssetOwnerId = (int) $avatarAsset->owner_user_id;
                }
            }
            $changedFields = [];
            if ($beforeName !== trim($validated['name'])) $changedFields[] = 'name';
            if ($avatarProvided && $beforeAvatarAssetId !== $nextAvatarAssetId) $changedFields[] = 'avatar';
            if ($changedFields !== []) {
                $target->forceFill(['name' => trim($validated['name']), 'avatar_asset_id' => $nextAvatarAssetId])->save();
                $metadata = ['changed_fields' => $changedFields, 'before' => ['name' => $beforeName], 'after' => ['name' => trim($validated['name'])]];
                if (in_array('avatar', $changedFields, true)) {
                    $metadata['before']['avatar_asset_id'] = $beforeAvatarAssetId;
                    $metadata['after']['avatar_asset_id'] = $nextAvatarAssetId;
                }
                $this->log($request, $tenantId, 'identity.user.profile_updated', $userId, $metadata);
                if (in_array('avatar', $changedFields, true)) {
                    $this->log($request, $tenantId, 'identity.user.avatar_assigned', $userId, [
                        'asset_id_before' => $beforeAvatarAssetId, 'asset_id_after' => $nextAvatarAssetId,
                        'asset_owner_user_id' => $avatarAssetOwnerId, 'operation_actor_user_id' => $actorId, 'target_user_id' => $userId,
                    ]);
                    if ($nextAvatarAssetId !== null && $avatarAssetOwnerId !== null) $this->notifyAvatarUsage($tenantId, $actorId, $userId, $avatarAssetOwnerId, $nextAvatarAssetId);
                }
            }
            return ['id' => $userId, 'name' => (string) $target->fresh()->name, 'avatar_asset_id' => $nextAvatarAssetId, 'changed_fields' => $changedFields];
        });
        $avatarPayload = $avatars->payload($member['avatar_asset_id'], $tenantId, $userId);
        if ($avatarPayload !== null) $avatarPayload['url'] = route('identity.users.avatar', ['userId' => $userId]);
        return response()->json(['member' => ['id' => $member['id'], 'name' => $member['name'], 'avatar' => $avatarPayload, 'changed_fields' => $member['changed_fields']]]);
    }

    public function replaceMemberRole(Request $request, int $userId, ReplaceUserRole $replaceRole): JsonResponse
    {
        $validated = $request->validate(['role_id' => ['required', 'integer', 'min:1']]);
        $result = $replaceRole->execute(
            (int) $request->user()->getAuthIdentifier(),
            $userId,
            (int) $validated['role_id'],
            $request->ip(),
            $request->userAgent(),
        );

        return response()->json(['member' => $result]);
    }

    public function changeMemberStatus(Request $request, int $userId): JsonResponse
    {
        $validated = $request->validate(['status' => ['required', 'in:active,suspended']]);
        $actorId = (int) $request->user()->getAuthIdentifier();

        $result = DB::transaction(function () use ($userId, $actorId, $validated, $request): array {
            abort_if(DB::table('identity_site_owner')->where('user_id', $userId)->exists(), 403, 'The installation Owner cannot be suspended or restored.');
            abort_if($actorId === $userId, 422, 'You cannot change your own account status.');
            $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            abort_if($user === null || $user->deleted_at !== null || $user->status === 'deleted', 404, 'User not found.');
            if ($validated['status'] === 'suspended') abort_if($user->status !== 'active', 409, 'Only an active user can be suspended.');
            else abort_if($user->status !== 'suspended', 409, 'Only a suspended user can be restored.');

            $now = now();
            DB::table('users')->where('id', $userId)->update([
                'status' => $validated['status'],
                'remember_token' => $validated['status'] === 'suspended' ? null : $user->remember_token,
                'updated_at' => $now,
            ]);
            if ($validated['status'] === 'suspended') {
                DB::table('sessions')->where('user_id', $userId)->delete();
                if (DB::getSchemaBuilder()->hasTable('personal_access_tokens')) {
                    DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $userId)->delete();
                }
            }
            DB::table('identity_activity_logs')->insert([
                'tenant_id' => 'primary',
                'actor_user_id' => $actorId,
                'target_user_id' => $userId,
                'event_key' => $validated['status'] === 'suspended' ? 'identity.user.suspended' : 'identity.user.restored',
                'metadata' => json_encode(['previous_status' => $user->status, 'new_status' => $validated['status']], JSON_THROW_ON_ERROR),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => $now,
            ]);
            return ['user_id' => $userId, 'status' => $validated['status']];
        });
        return response()->json(['user' => $result]);
    }

    public function deletionPreview(Request $request, int $userId, CurrentAccount $accounts): JsonResponse
    {
        $installation = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($installation === null, 403, 'Installation access denied.');
        $installationKey = (string) $installation->tenant_id;
        $actorUserId = (int) $request->user()->getAuthIdentifier();
        $ownerId = (int) (DB::table('identity_site_owner')->where('site_key', 'primary')->value('user_id') ?? 0);
        abort_if($ownerId === $userId, 403, 'The installation Owner cannot be deactivated.');
        abort_if($actorUserId === $userId, 422, 'You cannot deactivate your own account.');
        $user = DB::table('users')->where('id', $userId)->first();
        abort_if($user === null, 404, 'User not found.');
        abort_if($user->status === 'deleted' || $user->deleted_at !== null, 409, 'This user has already been deactivated.');
        abort_unless(in_array($user->status, ['active', 'suspended'], true), 409, 'This user is not eligible for deactivation.');
        $isActiveSuperAdmin = DB::table('identity_super_admins')->where('user_id', $userId)->where('status', 'active')->exists();
        abort_if($isActiveSuperAdmin && $ownerId !== $actorUserId, 403, 'Only the installation Owner can deactivate an active Super Admin.');
        $contentCount = DB::table('content_pages')->where('tenant_id', $installationKey)->where(static function ($query) use ($userId): void {
            $query->where('current_owner_user_id', $userId)->orWhere(static function ($fallback) use ($userId): void {
                $fallback->whereNull('current_owner_user_id')->where('author_user_id', $userId);
            });
        })->count();
        $commentCount = DB::table('content_comments')->where('tenant_id', $installationKey)->where('author_user_id', $userId)->whereNull('deleted_at')->count();
        $phrase = Str::upper(Str::random(10));
        $expiresAt = now()->addMinutes(10);
        $token = Crypt::encryptString(json_encode([
            'installation_key' => $installationKey, 'actor_user_id' => $actorUserId, 'target_user_id' => $userId,
            'phrase_hash' => hash('sha256', $phrase), 'content_count' => $contentCount, 'comment_count' => $commentCount,
            'expires_at' => $expiresAt->timestamp, 'nonce' => Str::random(32),
        ], JSON_THROW_ON_ERROR));
        return response()->json(['challenge' => [
            'token' => $token, 'phrase' => $phrase, 'expires_at' => $expiresAt->toISOString(),
            'impacts' => [
                'content_pages_to_transfer' => $contentCount, 'comments_to_anonymize' => $commentCount,
                'personal_gallery_transferred' => false, 'identity_and_activity_history_preserved' => true,
            ],
        ]]);
    }

    public function deleteMember(Request $request, int $userId, CurrentAccount $accounts, DeleteMember $deleteMember): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'max:12000'],
            'challenge_phrase' => ['required', 'string', 'max:100'],
            'confirm_impacts' => ['required', 'accepted'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        try {
            $challenge = json_decode(Crypt::decryptString($validated['challenge_token']), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException $exception) {
            abort(422, 'The deactivation confirmation has expired or is invalid.');
        }
        $installation = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($installation === null, 403, 'Installation access denied.');
        $installationKey = (string) $installation->tenant_id;
        $actorUserId = (int) $request->user()->getAuthIdentifier();
        abort_unless(is_array($challenge)
            && ($challenge['installation_key'] ?? null) === $installationKey
            && (int) ($challenge['actor_user_id'] ?? 0) === $actorUserId
            && (int) ($challenge['target_user_id'] ?? 0) === $userId
            && (int) ($challenge['expires_at'] ?? 0) >= now()->timestamp
            && isset($challenge['phrase_hash'])
            && hash_equals((string) $challenge['phrase_hash'], hash('sha256', $validated['challenge_phrase']))
            && isset($challenge['content_count'], $challenge['comment_count']), 422, 'The deactivation confirmation is invalid or has expired.');
        $result = $deleteMember->execute(
            $installationKey, $actorUserId, $userId, (int) $challenge['content_count'], (int) $challenge['comment_count'],
            isset($validated['reason']) ? trim((string) $validated['reason']) : null, $request->ip(), $request->userAgent(),
        );
        return response()->json(['user' => $result]);
    }

    public function store(Request $request, SidGenerator $sidGenerator, PersistPerson $persistPerson, RegisterPersonEmailIdentity $registerEmailIdentity): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'email' => ['required', 'email:rfc', 'max:254', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'role_id' => ['sometimes', 'integer', 'min:1'],
            'group_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $created = DB::transaction(function () use ($validated, $request, $sidGenerator, $persistPerson, $registerEmailIdentity): User {
            $settings = DB::table('site_settings')->where('id', 1)->first();
            abort_if($settings === null, 409, 'Installation settings are not configured.');
            $countryCode = SiteCountryCode::tryFrom((string) $settings->country_code);
            abort_if($countryCode === null, 409, 'Installation country configuration is invalid.');
            $person = Person::create($countryCode);
            $persistPerson->execute($person);
            $email = mb_strtolower(trim($validated['email']));
            $base = mb_strtolower(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii(strstr($email, '@', true) ?: $validated['name'])) ?? '');
            $base = $base !== '' ? substr($base, 0, 56) : 'user';
            $username = $base;
            while (User::query()->where('username', $username)->exists()) $username = substr($base, 0, 56).mb_strtolower(Str::random(6));
            $user = User::query()->create([
                'name' => trim($validated['name']), 'email' => $email, 'password' => $validated['password'],
                'person_id' => $person->id, 'status' => 'active', 'username' => $username,
            ]);
            $registerEmailIdentity->execute($person, $email, PersonIdentityStatus::UNVERIFIED);
            $user->forceFill([
                'group_code' => GroupCode::SITE_MEMBER->value,
                'sid' => $sidGenerator->generateUnique($username, GroupCode::SITE_MEMBER, $user->created_at),
                'password_changed_at' => now(),
            ])->save();
            if (isset($validated['role_id'])) {
                $role = DB::table('identity_roles')->where('id', (int) $validated['role_id'])->first();
                abort_if($role === null || $role->role_class === 'owner' || (bool) $role->grants_all_permissions, 422, 'The selected role cannot be assigned.');
                DB::table('identity_user_roles')->insert(['user_id' => $user->id, 'role_id' => $role->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            if (isset($validated['group_id'])) {
                abort_unless(DB::table('identity_groups')->where('id', (int) $validated['group_id'])->exists(), 422, 'The selected group does not exist.');
                DB::table('identity_user_groups')->insert(['user_id' => $user->id, 'group_id' => (int) $validated['group_id'], 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('identity_activity_logs')->insert([
                'tenant_id' => 'primary', 'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
                'target_user_id' => (int) $user->id, 'event_key' => 'identity.user.created',
                'metadata' => json_encode(['role_id' => $validated['role_id'] ?? null, 'group_id' => $validated['group_id'] ?? null, 'email_verified' => false], JSON_THROW_ON_ERROR),
                'ip_address' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 512), 'created_at' => now(),
            ]);
            return $user->refresh();
        });
        return response()->json(['user' => $created->makeHidden('sid', 'avatar_asset_id')], 201);
    }

    public function roles(Request $request): JsonResponse
    {
        $roles = DB::table('identity_roles')->orderBy('name')->get();
        $items = $roles->map(static function (object $role): array {
            $permissions = DB::table('identity_role_permissions as rp')
                ->join('identity_permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('rp.role_id', $role->id)->orderBy('p.key')->get(['p.key', 'rp.effect']);

            return [
                'id' => $role->id,
                'name' => $role->name,
                'role_class' => $role->role_class,
                'is_system' => (bool) $role->is_system,
                'permissions' => $permissions,
            ];
        });

        return response()->json(['data' => $items]);
    }

    public function createRole(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'permissions' => ['sometimes', 'array', 'max:250'],
            'permissions.*.key' => ['required', 'string', 'max:201'],
            'permissions.*.effect' => ['required', 'in:allow,deny'],
        ]);
        /** @var list<array{key: string, effect: 'allow'|'deny'}> $permissions */
        $permissions = $validated['permissions'] ?? [];
        $permissionRows = collect($permissions);
        $keys = $permissionRows->pluck('key')->unique()->values();
        $knownKeys = DB::table('identity_permissions')->whereIn('key', $keys)->pluck('key');

        if ($knownKeys->count() !== $keys->count()) {

            return response()->json(['message' => 'یک یا چند مجوز ناشناخته است.'], 422);
        }
        if ($keys->contains(static function (string $key): bool {
            return OwnerOnlyPermission::contains($key)
                || str_starts_with($key, 'identity.super-admin.')
                || str_starts_with($key, 'identity.permissions.owner-only.')
                || str_starts_with($key, 'identity.owner-only.');
        })) {

            return response()->json(['message' => 'اختیارات مالک و مدیر ارشد از نقش عمومی قابل واگذاری نیست.'], 422);
        }

        $roleId = DB::transaction(function () use ($validated, $permissionRows): int {
            $roleId = (int) DB::table('identity_roles')->insertGetId([
                'name' => trim($validated['name']),
                'code' => 'custom_'.Str::lower(Str::random(16)),
                'role_class' => 'custom',
                'level' => 0,
                'is_system' => false,
                'grants_all_permissions' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($permissionRows as $permission) {
                $permissionId = DB::table('identity_permissions')->where('key', $permission['key'])->value('id');
                DB::table('identity_role_permissions')->insert([
                    'role_id' => $roleId, 'permission_id' => $permissionId, 'effect' => $permission['effect'],
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $roleId;
        });

        $this->log($request, null, 'identity.role.created', null, ['role_id' => $roleId]);

        return response()->json([
            'id' => $roleId,
            'name' => trim($validated['name']),
        ], 201);
    }

    public function updateRole(Request $request, int $roleId): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
            'permissions' => ['sometimes', 'array', 'max:250'],
            'permissions.*.key' => ['required', 'string', 'max:201'],
            'permissions.*.effect' => ['required', 'in:allow,deny'],
        ]);
        $role = DB::table('identity_roles')->where('id', $roleId)->first();
        abort_if($role === null, 404, 'Role not found.');
        abort_if($role->role_class === 'owner' || (bool) $role->is_system, 403, 'System roles cannot be edited.');

        /** @var list<array{key: string, effect: 'allow'|'deny'}> $permissions */
        $permissions = $validated['permissions'] ?? [];
        $permissionRows = collect($permissions);
        $keys = $permissionRows->pluck('key')->unique()->values();
        $knownKeys = DB::table('identity_permissions')->whereIn('key', $keys)->pluck('key');
        if ($knownKeys->count() !== $keys->count()) {

            return response()->json(['message' => 'یک یا چند مجوز ناشناخته است.'], 422);
        }
        if ($keys->contains(static function (string $key): bool {
            return OwnerOnlyPermission::contains($key)
                || str_starts_with($key, 'identity.super-admin.')
                || str_starts_with($key, 'identity.permissions.owner-only.')
                || str_starts_with($key, 'identity.owner-only.');
        })) {

            return response()->json(['message' => 'اختیارات مالک و مدیر ارشد از نقش عمومی قابل واگذاری نیست.'], 422);
        }

        DB::transaction(function () use ($roleId, $validated, $permissionRows): void {
            if (isset($validated['name'])) {
                DB::table('identity_roles')->where('id', $roleId)->update(['name' => trim($validated['name']), 'updated_at' => now()]);
            }
            if (array_key_exists('permissions', $validated)) {
                DB::table('identity_role_permissions')->where('role_id', $roleId)->delete();
                foreach ($permissionRows as $permission) {
                    $permissionId = DB::table('identity_permissions')->where('key', $permission['key'])->value('id');
                    DB::table('identity_role_permissions')->insert([
                        'role_id' => $roleId, 'permission_id' => $permissionId, 'effect' => $permission['effect'],
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
        $this->log($request, null, 'identity.role.updated', null, ['role_id' => $roleId]);

        return response()->json([
            'id' => $roleId,
            'name' => $validated['name'] ?? $role->name,
        ]);
    }

    public function groups(Request $request): JsonResponse
    {
        $this->assertSiteOwner($request);
        $groups = DB::table('identity_groups')->orderBy('name')->get();

        return response()->json(['data' => $groups->map(static function (object $group): array {
            $roles = DB::table('identity_group_roles as gr')
                ->join('identity_roles as r', 'r.id', '=', 'gr.role_id')
                ->where('gr.group_id', $group->id)
                ->orderBy('r.name')->get(['r.id', 'r.name']);
            $members = DB::table('identity_user_groups as ug')
                ->join('users as u', 'u.id', '=', 'ug.user_id')
                ->where('ug.group_id', $group->id)
                ->orderBy('u.name')->get(['u.id', 'u.name', 'u.email']);

            return ['id' => $group->id, 'name' => $group->name, 'roles' => $roles, 'members' => $members];
        })]);
    }

    public function createGroup(Request $request): JsonResponse
    {
        $this->assertSiteOwner($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'role_ids' => ['sometimes', 'array', 'max:100'],
            'role_ids.*' => ['integer', 'distinct'],
        ]);
        $name = trim($validated['name']);
        $roleIds = array_values(array_unique(array_map('intval', $validated['role_ids'] ?? [])));
        $validCount = DB::table('identity_roles')->whereIn('id', $roleIds)
            ->where('role_class', '!=', 'owner')->where('is_system', false)->count();
        if ($validCount !== count($roleIds)) {
            return response()->json(['message' => 'نقش نامعتبر یا سیستمی انتخاب شده است.'], 422);
        }

        $groupId = DB::transaction(function () use ($name, $roleIds): int {
            if (DB::table('identity_groups')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                abort(409, 'A group with this name already exists.');
            }
            $now = now();
            $groupId = (int) DB::table('identity_groups')->insertGetId([
                'name' => $name, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($roleIds as $roleId) {
                DB::table('identity_group_roles')->insert([
                    'group_id' => $groupId, 'role_id' => $roleId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            return $groupId;
        });
        $this->log($request, null, 'identity.group.created', null, ['group_id' => $groupId]);

        return response()->json(['id' => $groupId, 'name' => $name], 201);
    }

    public function assignGroupMember(Request $request, int $groupId): JsonResponse
    {
        $this->assertSiteOwner($request);
        $validated = $request->validate(['user_id' => ['required', 'integer', 'min:1']]);
        abort_if(! DB::table('identity_groups')->where('id', $groupId)->exists(), 404, 'Group not found.');
        $user = DB::table('users')->where('id', (int) $validated['user_id'])->where('status', 'active')->first();
        abort_if($user === null, 404, 'Active user not found.');

        DB::table('identity_user_groups')->insertOrIgnore([
            'user_id' => (int) $user->id, 'group_id' => $groupId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($request, null, 'identity.group.member_assigned', (int) $user->id, ['group_id' => $groupId]);

        return response()->json(['status' => 'assigned']);
    }

    public function removeGroupMember(Request $request, int $groupId, int $userId): JsonResponse
    {
        $this->assertSiteOwner($request);
        abort_if(! DB::table('identity_groups')->where('id', $groupId)->exists(), 404, 'Group not found.');
        $deleted = DB::table('identity_user_groups')->where('user_id', $userId)->where('group_id', $groupId)->delete();
        abort_if($deleted === 0, 404, 'User is not assigned to this group.');
        $this->log($request, null, 'identity.group.member_removed', $userId, ['group_id' => $groupId]);

        return response()->json(['status' => 'removed']);
    }

    private function assertSiteOwner(Request $request): void
    {
        abort_unless(
            DB::table('identity_site_owner')->where('user_id', (int) $request->user()->getAuthIdentifier())->exists(),
            403,
            'Only the site Owner may manage groups.',
        );
    }

    public function activity(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $validated = $request->validate([
            'event_key' => ['sometimes', 'string', 'max:120'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('identity_activity_logs as l')
            ->leftJoin('users as actor', 'actor.id', '=', 'l.actor_user_id')
            ->leftJoin('users as target', 'target.id', '=', 'l.target_user_id')
            ->where(static function ($scope) use ($tenantId): void {
                $scope->where('l.tenant_id', $tenantId)->orWhereNull('l.tenant_id');
            })
            ->select(['l.id', 'l.actor_user_id', 'l.target_user_id', 'l.event_key', 'l.metadata', 'l.ip_address', 'l.created_at', 'actor.name as actor_name', 'target.name as target_name']);

        if (isset($validated['event_key'])) {
            $query->where('l.event_key', $validated['event_key']);
        }
        if (isset($validated['user_id'])) {
            $query->where(static function ($sub) use ($validated): void {
                $sub->where('l.actor_user_id', $validated['user_id'])
                    ->orWhere('l.target_user_id', $validated['user_id']);
            });
        }
        if (isset($validated['from'])) {
            $query->where('l.created_at', '>=', $validated['from']);
        }
        if (isset($validated['to'])) {
            $query->where('l.created_at', '<=', $validated['to']);
        }

        $direction = $validated['direction'] ?? 'desc';

        return response()->json($query
            ->orderBy('l.created_at', $direction)
            ->orderBy('l.id', $direction)
            ->paginate((int) ($validated['per_page'] ?? 25)));
    }

    public function settings(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $rows = DB::table('identity_settings')->where('tenant_id', $tenantId)->orderBy('key')->get(['key', 'value', 'updated_at']);

        return response()->json(['settings' => $rows->map(static fn (object $row): array => [
            'key' => $row->key, 'value' => json_decode((string) $row->value, true), 'updated_at' => $row->updated_at,
        ])]);
    }

    public function updateSettings(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate([
            'settings' => ['required', 'array', 'min:1', 'max:30'],
            'settings.require_email_verification' => ['sometimes', 'boolean'],
            'settings.require_mobile_verification' => ['sometimes', 'boolean'],
            'settings.password_min_length' => ['sometimes', 'integer', 'min:8', 'max:128'],
            'settings.allow_self_deletion' => ['sometimes', 'boolean'],
        ]);
        $tenantId = $this->tenantId($request, $accounts);
        $allowed = ['require_email_verification', 'require_mobile_verification', 'password_min_length', 'allow_self_deletion'];
        $settings = array_intersect_key($validated['settings'], array_flip($allowed));

        DB::transaction(function () use ($settings, $tenantId, $request): void {
            foreach ($settings as $key => $value) {
                DB::table('identity_settings')->updateOrInsert(
                    ['tenant_id' => $tenantId, 'key' => $key],
                    ['value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_by' => (int) $request->user()->getAuthIdentifier(), 'updated_at' => now(), 'created_at' => now()],
                );
            }
        });

        $this->log($request, $tenantId, 'identity.settings.updated', null, ['keys' => array_keys($settings)]);

        return $this->settings($request, $accounts);
    }

    private function tenantId(Request $request, CurrentAccount $accounts): string
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return (string) $account->tenant_id;
    }

    private function notifyAvatarUsage(
        string $tenantId,
        int $actorId,
        int $targetUserId,
        int $assetOwnerUserId,
        int $assetId,
    ): void {
        $asset = UserMediaAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $assetOwnerUserId)
            ->find($assetId);
        if ($asset === null) {
            return;
        }

        $actorName = (string) DB::table('users')->where('id', $actorId)->value('name');
        $targetName = (string) DB::table('users')->where('id', $targetUserId)->value('name');
        $assetOwnerName = (string) DB::table('users')->where('id', $assetOwnerUserId)->value('name');
        $data = [
            'event' => 'identity.member.avatar_used',
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'asset_owner_user_id' => $assetOwnerUserId,
            'asset_owner_name' => $assetOwnerName,
            'operation_actor_user_id' => $actorId,
            'operation_actor_name' => $actorName,
            'target_user_id' => $targetUserId,
            'target_user_name' => $targetName,
            'asset_original_name' => (string) $asset->original_name,
        ];

        foreach (array_values(array_unique([$assetOwnerUserId, $targetUserId])) as $recipientId) {
            $data['message'] = $recipientId === $assetOwnerUserId
                ? sprintf('تصویر متعلق به شما توسط %s برای آواتار %s استفاده شد.', $actorName, $targetName)
                : sprintf('تصویر متعلق به %s توسط %s برای آواتار شما ثبت شد.', $assetOwnerName, $actorName);

            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => 'identity.member.avatar_used',
                'notifiable_type' => User::class,
                'notifiable_id' => $recipientId,
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** @param array<string, mixed> $metadata */
    private function log(Request $request, ?string $tenantId, string $eventKey, ?int $targetUserId, array $metadata): void
    {
        DB::table('identity_activity_logs')->insert([
            'tenant_id' => $tenantId, 'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
            'target_user_id' => $targetUserId, 'event_key' => $eventKey,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512), 'created_at' => now(),
        ]);
    }
}
