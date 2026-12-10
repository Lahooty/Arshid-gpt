<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Asset\Application\Services\ResolveUserAvatar;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Person\PersistPerson;
use Modules\Identity\Application\Person\RegisterPersonEmailIdentity;
use Modules\Identity\Application\User\DeleteMember;
use Modules\Identity\Application\User\ReplaceMembershipRole;
use Modules\Identity\Application\User\SidGenerator;
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Identity\Domain\Authorization\OwnerOnlyPermission;
use Modules\Identity\Domain\Person\Person;
use Modules\Identity\Domain\Person\PersonIdentityStatus;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class UserManagementController extends Controller
{
    public function invitations(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);

        return response()->json(DB::table('identity_invitations')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('created_at')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 25)))));
    }

    public function createInvitation(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'email:rfc', 'max:254']]);
        $tenantId = $this->tenantId($request, $accounts);
        $email = mb_strtolower(trim($validated['email']));

        $alreadyMember = DB::table('identity_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenantId)
            ->whereRaw('LOWER(u.email) = ?', [$email])
            ->exists();

        if ($alreadyMember) {

            return response()->json(['message' => 'این ایمیل از قبل عضو این سایت است.'], 422);
        }

        $configuredExpiry = DB::table('identity_settings')->where('tenant_id', $tenantId)->where('key', 'invitation_expiry_days')->value('value');
        $expiryDays = min(30, max(1, (int) (json_decode((string) $configuredExpiry, true) ?? 7)));
        $rawToken = Str::random(64);
        $id = DB::table('identity_invitations')->insertGetId([
            'tenant_id' => $tenantId,
            'email' => $email,
            'token_hash' => hash('sha256', $rawToken),
            'invited_by' => (int) $request->user()->getAuthIdentifier(),
            'status' => 'pending',
            'expires_at' => now()->addDays($expiryDays),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->log($request, $tenantId, 'identity.invitation.created', null, ['invitation_id' => $id, 'email' => $email]);

        return response()->json([
            'invitation' => DB::table('identity_invitations')->where('id', $id)->first(),
            'token' => $rawToken,
            'delivery' => 'copy_link',
            'message' => 'دعوت‌نامه ساخته شد؛ ارسال ایمیل خودکار هنوز به سرویس ایمیل متصل نشده است.',
        ], 201);
    }

    public function revokeInvitation(Request $request, int $invitationId, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $updated = DB::table('identity_invitations')
            ->where('id', $invitationId)->where('tenant_id', $tenantId)
            ->where('status', 'pending')
            ->update(['status' => 'revoked', 'revoked_at' => now(), 'updated_at' => now()]);

        abort_if($updated === 0, 404, 'دعوت‌نامه فعال پیدا نشد.');
        $this->log($request, $tenantId, 'identity.invitation.revoked', null, ['invitation_id' => $invitationId]);

        return response()->json(['status' => 'revoked']);
    }

    public function acceptInvitation(Request $request, SidGenerator $sidGenerator, PersistPerson $persistPerson, RegisterPersonEmailIdentity $registerEmailIdentity): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'name' => ['nullable', 'string', 'max:160'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        $tokenHash = hash('sha256', $validated['token']);
        $acceptedUser = DB::transaction(function () use ($validated, $tokenHash, $sidGenerator, $persistPerson, $registerEmailIdentity): User {
            $invitation = DB::table('identity_invitations')->where('token_hash', $tokenHash)->lockForUpdate()->first();
            abort_if($invitation === null, 404, 'Invitation not found.');
            abort_if($invitation->status !== 'pending', 409, 'Invitation is no longer pending.');
            abort_if(now()->greaterThanOrEqualTo($invitation->expires_at), 410, 'Invitation has expired.');
            $account = DB::table('accounts')->where('tenant_id', (string) $invitation->tenant_id)->where('status', 'active')->first();
            abort_if($account === null, 409, 'The invited account is not active.');

            $email = mb_strtolower(trim((string) $invitation->email));
            $existing = User::query()->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
            if ($existing !== null) {
                abort_if($existing->status !== 'active', 403, 'This identity is not active.');
                abort_unless(Hash::check($validated['password'], (string) $existing->getAuthPassword()), 422, 'The existing account password is invalid.');
                abort_if(DB::table('identity_memberships')->where('user_id', $existing->id)->exists(), 409, 'This identity already belongs to an account.');
                $user = $existing;
                $personId = $user->getAttribute('person_id');
                $personRow = is_string($personId) && $personId !== ''
                    ? DB::table('persons')->where('id', $personId)->first()
                    : null;
                if ($personRow !== null) {
                    $personCountry = SiteCountryCode::tryFrom((string) $personRow->country_code);
                    abort_if($personCountry === null, 409, 'Existing person country configuration is invalid.');
                    $person = new Person((string) $personRow->id, $personCountry);
                } else {
                    $tenantSettings = DB::table('tenant_settings')->where('tenant_id', (string) $invitation->tenant_id)->first();
                    abort_if($tenantSettings === null, 409, 'Account identity settings are unavailable.');
                    $personCountry = SiteCountryCode::tryFrom((string) $tenantSettings->country_code);
                    abort_if($personCountry === null, 409, 'Account country configuration is invalid.');
                    $person = is_string($personId) && $personId !== ''
                        ? new Person($personId, $personCountry)
                        : Person::create($personCountry);
                    $persistPerson->execute($person);
                    if ($personId === null || $personId === '') {
                        $user->forceFill(['person_id' => $person->id])->save();
                    }
                }
                $registerEmailIdentity->execute($person, $email, PersonIdentityStatus::VERIFIED);
                if ($user->email_verified_at === null) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }
            } else {
                $name = trim((string) ($validated['name'] ?? ''));
                abort_if($name === '', 422, 'Name is required for a new identity.');
                $tenantSettings = DB::table('tenant_settings')->where('tenant_id', (string) $invitation->tenant_id)->first();
                abort_if($tenantSettings === null, 409, 'Account identity settings are unavailable.');
                $countryCode = SiteCountryCode::tryFrom((string) $tenantSettings->country_code);
                abort_if($countryCode === null, 409, 'Account country configuration is invalid.');

                $person = Person::create($countryCode);
                $persistPerson->execute($person);
                $usernameBase = mb_strtolower(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii(strstr($email, '@', true) ?: $name)) ?? '');
                $usernameBase = $usernameBase !== '' ? substr($usernameBase, 0, 56) : 'user';
                $username = $usernameBase;
                while (User::query()->where('username', $username)->exists()) {
                    $username = substr($usernameBase, 0, 56).mb_strtolower(Str::random(6));
                }

                $user = User::query()->create([
                    'name' => $name,
                    'email' => $email,
                    'password' => $validated['password'],
                    'person_id' => $person->id,
                    'status' => 'active',
                    'username' => $username,
                ]);
                $registerEmailIdentity->execute($person, $email, PersonIdentityStatus::VERIFIED);
                $user->forceFill([
                    'email_verified_at' => now(),
                    'password_changed_at' => now(),
                    'group_code' => GroupCode::SITE_MEMBER->value,
                    'sid' => $sidGenerator->generateUnique($username, GroupCode::SITE_MEMBER, $user->created_at),
                ])->save();
            }

            DB::table('identity_memberships')->insert([
                'tenant_id' => (string) $invitation->tenant_id,
                'user_id' => (int) $user->getAuthIdentifier(),
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('identity_invitations')->where('id', $invitation->id)->update([
                'status' => 'accepted',
                'accepted_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('identity_activity_logs')->insert([
                'tenant_id' => (string) $invitation->tenant_id,
                'actor_user_id' => (int) $user->getAuthIdentifier(),
                'target_user_id' => (int) $user->getAuthIdentifier(),
                'event_key' => 'identity.invitation.accepted',
                'metadata' => json_encode(['invitation_id' => (int) $invitation->id], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return $user->refresh();
        });

        Auth::login($acceptedUser);
        $request->session()->regenerate();

        return response()->json(['status' => 'accepted', 'user' => $acceptedUser]);
    }

    public function avatarOptions(Request $request, int $userId, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $actorId = (int) $request->user()->getAuthIdentifier();
        $membershipStatus = DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $userId)->value('status');
        abort_unless(in_array($membershipStatus, ['active', 'suspended'], true), 404);

        $filters = $request->validate([
            'q' => ['sometimes', 'string', 'max:160'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = UserMediaAsset::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('owner_user_id', array_values(array_unique([$actorId, $userId])))
            ->where('mime_type', 'like', 'image/%')
            ->where('processing_status', 'ready');

        if (isset($filters['q']) && trim($filters['q']) !== '') {
            $query->where('original_name', 'like', '%'.addcslashes(trim($filters['q']), '%_\\\\').'%');
        }

        $assets = $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 30));

        $assets->through(static fn (UserMediaAsset $asset): array => [
            'id' => (int) $asset->id,
            'owner_user_id' => (int) $asset->owner_user_id,
            'original_name' => $asset->original_name,
            'mime_type' => $asset->mime_type,
            'width' => $asset->width,
            'height' => $asset->height,
            'created_at' => $asset->created_at,
            'preview_url' => route('identity.users.avatar-options.preview', ['userId' => $userId, 'assetId' => $asset->id]),
        ]);

        return response()->json(['assets' => $assets]);
    }

    public function avatarOptionPreview(
        Request $request,
        int $userId,
        int $assetId,
        CurrentAccount $accounts,
    ): StreamedResponse {
        $tenantId = $this->tenantId($request, $accounts);
        $actorId = (int) $request->user()->getAuthIdentifier();
        $membershipStatus = DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $userId)->value('status');
        abort_unless(in_array($membershipStatus, ['active', 'suspended'], true), 404);

        $asset = UserMediaAsset::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('owner_user_id', array_values(array_unique([$actorId, $userId])))
            ->where('mime_type', 'like', 'image/%')
            ->where('processing_status', 'ready')
            ->findOrFail($assetId);

        $derivative = DB::table('user_media_derivatives')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', (int) $asset->owner_user_id)
            ->where('asset_id', (int) $asset->id)
            ->where('variant', 'thumbnail')
            ->where('status', 'ready')
            ->orderByDesc('created_at')
            ->first();

        $path = $derivative === null ? (string) $asset->original_path : (string) $derivative->storage_path;
        $disk = Storage::disk('media_private');
        abort_unless($disk->exists($path), 404);

        return response()->stream(
            static function () use ($disk, $path): void {
                $stream = $disk->readStream($path);
                if (is_resource($stream)) {
                    fpassthru($stream);
                    fclose($stream);
                }
            },
            200,
            [
                'Content-Type' => $derivative === null ? (string) $asset->mime_type : 'image/webp',
                'X-Content-Type-Options' => 'nosniff',
                'X-Robots-Tag' => 'noindex, nofollow, noarchive',
                'Cache-Control' => 'private, max-age=60',
            ],
        );
    }

    public function updateMemberProfile(Request $request, int $userId, CurrentAccount $accounts, ResolveUserAvatar $avatars): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'avatar_asset_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $tenantId = $this->tenantId($request, $accounts);
        $avatarProvided = array_key_exists('avatar_asset_id', $validated);
        $actorId = (int) $request->user()->getAuthIdentifier();

        $member = DB::transaction(function () use ($request, $userId, $tenantId, $validated, $avatarProvided, $avatars, $actorId): array {
            $account = DB::table('accounts')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            abort_if($account === null, 404, 'Account not found.');
            abort_if((int) $account->owner_user_id === $userId, 403, 'The account owner profile is protected.');

            $membership = DB::table('identity_memberships')->where('tenant_id', $tenantId)
                ->where('user_id', $userId)->lockForUpdate()->first();
            abort_if($membership === null, 404, 'Membership not found in this account.');
            abort_unless(in_array($membership->status, ['active', 'suspended'], true), 409, 'This membership is no longer active in this site.');

            $target = User::query()->whereKey($userId)->lockForUpdate()->first();
            abort_if($target === null, 404, 'User not found.');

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
            if ($beforeName !== trim($validated['name'])) {
                $changedFields[] = 'name';
            }
            if ($avatarProvided && $beforeAvatarAssetId !== $nextAvatarAssetId) {
                $changedFields[] = 'avatar';
            }

            if ($changedFields !== []) {
                $target->forceFill([
                    'name' => trim($validated['name']),
                    'avatar_asset_id' => $nextAvatarAssetId,
                ])->save();

                $metadata = [
                    'changed_fields' => $changedFields,
                    'before' => ['name' => $beforeName],
                    'after' => ['name' => trim($validated['name'])],
                ];
                if (in_array('avatar', $changedFields, true)) {
                    $metadata['before']['avatar_asset_id'] = $beforeAvatarAssetId;
                    $metadata['after']['avatar_asset_id'] = $nextAvatarAssetId;
                }

                $this->log($request, $tenantId, 'identity.member.profile_updated', $userId, $metadata);

                if (in_array('avatar', $changedFields, true)) {
                    $this->log($request, $tenantId, 'identity.member.avatar_assigned', $userId, [
                        'asset_id_before' => $beforeAvatarAssetId,
                        'asset_id_after' => $nextAvatarAssetId,
                        'asset_owner_user_id' => $avatarAssetOwnerId,
                        'operation_actor_user_id' => $actorId,
                        'target_user_id' => $userId,
                    ]);

                    if ($nextAvatarAssetId !== null && $avatarAssetOwnerId !== null) {
                        $this->notifyAvatarUsage($tenantId, $actorId, $userId, $avatarAssetOwnerId, $nextAvatarAssetId);
                    }
                }
            }

            return [
                'id' => $userId,
                'name' => (string) $target->fresh()->name,
                'avatar_asset_id' => $nextAvatarAssetId,
                'changed_fields' => $changedFields,
            ];
        });

        $avatarPayload = $avatars->payload($member['avatar_asset_id'], $tenantId, $userId);
        if ($avatarPayload !== null) {
            $avatarPayload['url'] = route('identity.users.avatar', ['userId' => $userId]);
        }

        return response()->json([
            'member' => [
                'id' => $member['id'],
                'name' => $member['name'],
                'avatar' => $avatarPayload,
                'changed_fields' => $member['changed_fields'],
            ],
        ]);
    }

    public function replaceMemberRole(Request $request, int $userId, CurrentAccount $accounts, ReplaceMembershipRole $replaceRole): JsonResponse
    {
        $validated = $request->validate(['role_id' => ['required', 'integer', 'min:1']]);
        $result = $replaceRole->execute(
            $this->tenantId($request, $accounts),
            (int) $request->user()->getAuthIdentifier(),
            $userId,
            (int) $validated['role_id'],
            $request->ip(),
            $request->userAgent(),
        );

        return response()->json(['member' => $result]);
    }

    public function changeMemberStatus(Request $request, int $userId, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:active,suspended'],
        ]);
        $tenantId = $this->tenantId($request, $accounts);
        $actorId = (int) $request->user()->getAuthIdentifier();

        $result = DB::transaction(function () use ($tenantId, $userId, $actorId, $validated): array {
            $account = DB::table('accounts')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            abort_if($account === null, 404, 'Account not found.');
            abort_if((int) $account->owner_user_id === $userId, 403, 'The account owner cannot be suspended or restored through member management.');
            abort_if($actorId === $userId, 422, 'You cannot change your own membership status.');

            $membership = DB::table('identity_memberships')->where('tenant_id', $tenantId)
                ->where('user_id', $userId)->lockForUpdate()->first();
            abort_if($membership === null, 404, 'Membership not found in this account.');

            $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            abort_if($user === null, 404, 'Identity not found.');

            if ($validated['status'] === 'suspended') {
                abort_if($membership->status !== 'active' || $user->status !== 'active', 409, 'Only an active member can be suspended.');
            } else {
                abort_if($membership->status !== 'suspended' || $user->status !== 'suspended', 409, 'Only a consistently suspended member can be restored.');
            }

            DB::table('identity_memberships')->where('id', $membership->id)->update([
                'status' => $validated['status'], 'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $userId)->update([
                'status' => $validated['status'], 'updated_at' => now(),
            ]);

            DB::table('identity_activity_logs')->insert([
                'tenant_id' => $tenantId,
                'actor_user_id' => $actorId,
                'target_user_id' => $userId,
                'event_key' => $validated['status'] === 'suspended' ? 'identity.member.suspended' : 'identity.member.restored',
                'metadata' => json_encode([
                    'previous_identity_status' => $user->status,
                    'previous_membership_status' => $membership->status,
                    'new_status' => $validated['status'],
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return ['user_id' => $userId, 'identity_status' => $validated['status'], 'membership_status' => $validated['status']];
        });

        return response()->json(['member' => $result]);
    }

    public function deletionPreview(Request $request, int $userId, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $actorUserId = (int) $request->user()->getAuthIdentifier();
        $account = DB::table('accounts')->where('tenant_id', $tenantId)->first();
        abort_if($account === null, 404, 'Account not found.');
        abort_if((int) $account->owner_user_id === $userId, 403, 'The account Owner cannot be deleted.');
        abort_if($actorUserId === $userId, 422, 'You cannot delete your own account through member management.');

        $membership = DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $userId)->first();
        abort_if($membership === null, 404, 'Member not found in this account.');
        $user = DB::table('users')->where('id', $userId)->first();
        abort_if($user === null, 404, 'Identity not found.');
        abort_if($user->status === 'deleted' || $user->deleted_at !== null, 409, 'This identity has already been deleted.');
        abort_unless(in_array($user->status, ['active', 'suspended'], true), 409, 'This identity is not eligible for deletion.');
        abort_unless(in_array($membership->status, ['active', 'suspended'], true), 409, 'This membership is not eligible for deletion.');

        $isActiveSuperAdmin = DB::table('identity_super_admins')
            ->where('tenant_id', $tenantId)->where('user_id', $userId)->where('status', 'active')->exists();
        abort_if($isActiveSuperAdmin && (int) $account->owner_user_id !== $actorUserId, 403, 'Only the account Owner can delete an active Super Admin.');

        $contentCount = DB::table('content_pages')->where('tenant_id', $tenantId)
            ->where(static function ($query) use ($userId): void {
                $query->where('current_owner_user_id', $userId)
                    ->orWhere(static function ($fallback) use ($userId): void {
                        $fallback->whereNull('current_owner_user_id')->where('author_user_id', $userId);
                    });
            })->count();
        $commentCount = DB::table('content_comments')
            ->where('tenant_id', $tenantId)->where('author_user_id', $userId)->whereNull('deleted_at')->count();

        $phrase = Str::upper(Str::random(10));
        $expiresAt = now()->addMinutes(10);
        $token = Crypt::encryptString(json_encode([
            'tenant_id' => $tenantId,
            'actor_user_id' => $actorUserId,
            'target_user_id' => $userId,
            'phrase_hash' => hash('sha256', $phrase),
            'content_count' => $contentCount,
            'comment_count' => $commentCount,
            'expires_at' => $expiresAt->timestamp,
            'nonce' => Str::random(32),
        ], JSON_THROW_ON_ERROR));

        return response()->json([
            'challenge' => [
                'token' => $token,
                'phrase' => $phrase,
                'expires_at' => $expiresAt->toISOString(),
                'impacts' => [
                    'content_pages_to_transfer' => $contentCount,
                    'comments_to_anonymize' => $commentCount,
                    'personal_gallery_transferred' => false,
                    'identity_and_activity_history_preserved' => true,
                ],
            ],
        ]);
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
            abort(422, 'The deletion confirmation has expired or is invalid.');
        }

        $tenantId = $this->tenantId($request, $accounts);
        $actorUserId = (int) $request->user()->getAuthIdentifier();
        abort_unless(is_array($challenge)
            && ($challenge['tenant_id'] ?? null) === $tenantId
            && (int) ($challenge['actor_user_id'] ?? 0) === $actorUserId
            && (int) ($challenge['target_user_id'] ?? 0) === $userId
            && (int) ($challenge['expires_at'] ?? 0) >= now()->timestamp
            && isset($challenge['phrase_hash'])
            && hash_equals((string) $challenge['phrase_hash'], hash('sha256', $validated['challenge_phrase']))
            && isset($challenge['content_count'], $challenge['comment_count']), 422, 'The deletion confirmation is invalid or has expired.');

        $result = $deleteMember->execute(
            $tenantId,
            $actorUserId,
            $userId,
            (int) $challenge['content_count'],
            (int) $challenge['comment_count'],
            isset($validated['reason']) ? trim((string) $validated['reason']) : null,
            $request->ip(),
            $request->userAgent(),
        );

        return response()->json(['member' => $result]);
    }

    public function roles(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $roles = DB::table('identity_roles')->where('tenant_id', $tenantId)->orderBy('name')->get();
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

    public function createRole(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'permissions' => ['sometimes', 'array', 'max:250'],
            'permissions.*.key' => ['required', 'string', 'max:201'],
            'permissions.*.effect' => ['required', 'in:allow,deny'],
        ]);
        $tenantId = $this->tenantId($request, $accounts);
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

        $roleId = DB::transaction(function () use ($tenantId, $validated, $permissionRows): int {
            $roleId = (int) DB::table('identity_roles')->insertGetId([
                'tenant_id' => $tenantId,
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

        $this->log($request, $tenantId, 'identity.role.created', null, ['role_id' => $roleId]);

        return response()->json([
            'id' => $roleId,
            'name' => trim($validated['name']),
        ], 201);
    }

    public function updateRole(Request $request, int $roleId, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
            'permissions' => ['sometimes', 'array', 'max:250'],
            'permissions.*.key' => ['required', 'string', 'max:201'],
            'permissions.*.effect' => ['required', 'in:allow,deny'],
        ]);
        $tenantId = $this->tenantId($request, $accounts);
        $role = DB::table('identity_roles')->where('tenant_id', $tenantId)->where('id', $roleId)->first();
        abort_if($role === null, 404, 'Role not found in this account.');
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
        $this->log($request, $tenantId, 'identity.role.updated', null, ['role_id' => $roleId]);

        return response()->json([
            'id' => $roleId,
            'name' => $validated['name'] ?? $role->name,
        ]);
    }

    public function groups(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $groups = DB::table('identity_groups')->where('tenant_id', $tenantId)->orderBy('name')->get();

        return response()->json(['data' => $groups->map(static function (object $group) use ($tenantId): array {
            $roles = DB::table('identity_group_roles as gr')
                ->join('identity_roles as r', 'r.id', '=', 'gr.role_id')
                ->where('gr.group_id', $group->id)
                ->where('r.tenant_id', $tenantId)
                ->orderBy('r.name')->get(['r.id', 'r.name']);
            $members = DB::table('identity_user_groups as ug')
                ->join('identity_memberships as m', 'm.id', '=', 'ug.membership_id')
                ->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('ug.group_id', $group->id)
                ->where('m.tenant_id', $tenantId)
                ->orderBy('u.name')->get(['u.id', 'u.name', 'u.email']);

            return ['id' => $group->id, 'name' => $group->name, 'roles' => $roles, 'members' => $members];
        })]);
    }

    public function createGroup(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'role_ids' => ['sometimes', 'array', 'max:100'],
            'role_ids.*' => ['integer', 'distinct'],
        ]);
        $tenantId = $this->tenantId($request, $accounts);
        $roleIds = array_values(array_unique($validated['role_ids'] ?? []));
        $validCount = DB::table('identity_roles')->where('tenant_id', $tenantId)->whereIn('id', $roleIds)
            ->where('role_class', '!=', 'owner')->where('is_system', false)->count();

        if ($validCount !== count($roleIds)) {

            return response()->json(['message' => 'نقش نامعتبر یا متعلق به سایت دیگری انتخاب شده است.'], 422);
        }

        $groupId = DB::transaction(function () use ($tenantId, $validated, $roleIds): int {
            $groupId = (int) DB::table('identity_groups')->insertGetId([
                'tenant_id' => $tenantId, 'name' => trim($validated['name']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($roleIds as $roleId) {
                DB::table('identity_group_roles')->insert([
                    'group_id' => $groupId, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $groupId;
        });

        $this->log($request, $tenantId, 'identity.group.created', null, ['group_id' => $groupId]);

        return response()->json(['id' => $groupId, 'name' => trim($validated['name'])], 201);
    }

    public function assignGroupMember(Request $request, int $groupId, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate(['user_id' => ['required', 'integer', 'min:1']]);
        $tenantId = $this->tenantId($request, $accounts);
        $group = DB::table('identity_groups')->where('tenant_id', $tenantId)->where('id', $groupId)->first();
        abort_if($group === null, 404, 'Group not found in this account.');
        $membership = DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $validated['user_id'])->first();
        abort_if($membership === null, 422, 'User is not a member of this account.');

        DB::table('identity_user_groups')->insertOrIgnore([
            'membership_id' => $membership->id, 'group_id' => $groupId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($request, $tenantId, 'identity.group.member_assigned', (int) $validated['user_id'], ['group_id' => $groupId]);

        return response()->json(['status' => 'assigned']);
    }

    public function removeGroupMember(Request $request, int $groupId, int $userId, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $group = DB::table('identity_groups')->where('tenant_id', $tenantId)->where('id', $groupId)->first();
        abort_if($group === null, 404, 'Group not found in this account.');
        $membership = DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $userId)->first();
        abort_if($membership === null, 404, 'Membership not found in this account.');
        $deleted = DB::table('identity_user_groups')->where('membership_id', $membership->id)->where('group_id', $groupId)->delete();
        abort_if($deleted === 0, 404, 'User is not assigned to this group.');
        $this->log($request, $tenantId, 'identity.group.member_removed', $userId, ['group_id' => $groupId]);

        return response()->json(['status' => 'removed']);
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
            ->where('l.tenant_id', $tenantId)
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
            'settings.registration_enabled' => ['sometimes', 'boolean'],
            'settings.require_email_verification' => ['sometimes', 'boolean'],
            'settings.require_mobile_verification' => ['sometimes', 'boolean'],
            'settings.password_min_length' => ['sometimes', 'integer', 'min:8', 'max:128'],
            'settings.allow_self_deletion' => ['sometimes', 'boolean'],
            'settings.invitation_expiry_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
        ]);
        $tenantId = $this->tenantId($request, $accounts);
        $allowed = ['registration_enabled', 'require_email_verification', 'require_mobile_verification', 'password_min_length', 'allow_self_deletion', 'invitation_expiry_days'];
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
    private function log(Request $request, string $tenantId, string $eventKey, ?int $targetUserId, array $metadata): void
    {
        DB::table('identity_activity_logs')->insert([
            'tenant_id' => $tenantId, 'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
            'target_user_id' => $targetUserId, 'event_key' => $eventKey,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512), 'created_at' => now(),
        ]);
    }
}
