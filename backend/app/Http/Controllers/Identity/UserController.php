<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Modules\Asset\Application\Services\ResolveUserAvatar;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Identity\Application\User\ChangeUserGroup;
use Modules\Identity\Application\User\UpdateUserProfile;
use Modules\Identity\Domain\Authorization\GroupCode;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class UserController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts, ResolveUserAvatar $avatars): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'q' => ['sometimes', 'string', 'max:160'],
            'status' => ['sometimes', 'in:active,inactive,suspended,pending,revoked,deleted'],
            'group_code' => ['sometimes', 'string', 'size:4'],
            'role_id' => ['sometimes', 'integer', 'min:1'],
            'joined_from' => ['sometimes', 'date'],
            'joined_to' => ['sometimes', 'date'],
            'sort' => ['sometimes', 'in:name,joined_at,email'],
            'direction' => ['sometimes', 'in:asc,desc'],
        ]);

        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $members = DB::table('identity_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', (string) $account->tenant_id)
            ->select([
                'u.id',
                'u.name',
                'u.email',
                'u.username',
                'u.group_code',
                'u.status as identity_status',
                'u.deleted_at',
                'u.deleted_by_user_id',
                'u.avatar_asset_id',
                'm.id as membership_id',
                'm.status as membership_status',
                'm.created_at as joined_at',
            ]);

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\\\').'%';
            $members->where(static function ($query) use ($term): void {
                $query->where('u.name', 'like', $term)
                    ->orWhere('u.email', 'like', $term)
                    ->orWhere('u.username', 'like', $term);
            });
        }
        if (isset($validated['status'])) {
            if ($validated['status'] === 'deleted') {
                $members->where('u.status', 'deleted')->where('m.status', 'revoked');
            } else {
                $members->where('m.status', $validated['status']);
            }
        }
        if (isset($validated['group_code'])) {
            $members->where('u.group_code', $validated['group_code']);
        }
        if (isset($validated['joined_from'])) {
            $members->whereDate('m.created_at', '>=', $validated['joined_from']);
        }
        if (isset($validated['joined_to'])) {
            $members->whereDate('m.created_at', '<=', $validated['joined_to']);
        }
        if (isset($validated['role_id'])) {
            $members->where(static function ($query) use ($validated, $account): void {
                $query->whereExists(static function ($direct) use ($validated, $account): void {
                    $direct->selectRaw('1')->from('identity_membership_roles as mr')
                        ->join('identity_roles as r', 'r.id', '=', 'mr.role_id')
                        ->whereColumn('mr.membership_id', 'm.id')->where('mr.tenant_id', (string) $account->tenant_id)
                        ->where('r.id', $validated['role_id'])->where('r.tenant_id', (string) $account->tenant_id);
                })->orWhere(static function ($legacy) use ($validated, $account): void {
                    $legacy->whereNotExists(static function ($direct) {
                        $direct->selectRaw('1')->from('identity_membership_roles as mr')->whereColumn('mr.membership_id', 'm.id');
                    })->whereExists(static function ($q) use ($validated, $account): void {
                        $q->selectRaw('1')->from('identity_user_groups as ug')
                            ->join('identity_group_roles as gr', 'gr.group_id', '=', 'ug.group_id')
                            ->join('identity_roles as r', 'r.id', '=', 'gr.role_id')
                            ->whereColumn('ug.membership_id', 'm.id')->where('r.id', $validated['role_id'])
                            ->where('r.tenant_id', (string) $account->tenant_id);
                    });
                });
            });
        }

        $sortColumn = match ($validated['sort'] ?? 'name') {
            'joined_at' => 'm.created_at',
            'email' => 'u.email',
            default => 'u.name',
        };

        $members->orderBy($sortColumn, $validated['direction'] ?? 'asc')->orderBy('u.id');

        $results = $members->paginate((int) ($validated['per_page'] ?? 25))->withQueryString();
        $membershipIds = $results->getCollection()->pluck('membership_id')->map(static fn ($id): int => (int) $id)->all();
        $assignments = DB::table('identity_user_groups as ug')
            ->join('identity_groups as g', 'g.id', '=', 'ug.group_id')
            ->join('identity_group_roles as gr', 'gr.group_id', '=', 'g.id')
            ->join('identity_roles as r', 'r.id', '=', 'gr.role_id')
            ->whereIn('ug.membership_id', $membershipIds)
            ->where('g.tenant_id', (string) $account->tenant_id)
            ->where('r.tenant_id', (string) $account->tenant_id)
            ->orderBy('g.name')
            ->orderBy('r.name')
            ->get([
                'ug.membership_id',
                'g.id as group_id',
                'g.name as group_name',
                'r.id as role_id',
                'r.name as role_name',
                'r.role_class',
                'r.is_system',
            ])
            ->groupBy('membership_id');

        $directAssignments = DB::table('identity_membership_roles as mr')
            ->join('identity_roles as r', 'r.id', '=', 'mr.role_id')
            ->whereIn('mr.membership_id', $membershipIds)->where('mr.tenant_id', (string) $account->tenant_id)
            ->where('r.tenant_id', (string) $account->tenant_id)
            ->get(['mr.membership_id', 'r.id as role_id', 'r.name as role_name', 'r.role_class', 'r.is_system'])
            ->groupBy('membership_id');

        $results->through(function (object $member) use ($avatars, $account, $assignments, $directAssignments): array {
            $membershipAssignments = $assignments->get((int) $member->membership_id, collect());
            $direct = $directAssignments->get((int) $member->membership_id, collect());
            $roleSource = $direct->isNotEmpty() ? $direct : $membershipAssignments;
            $memberRoles = $roleSource->unique('role_id')->map(static fn (object $assignment): array => [
                'id' => (int) $assignment->role_id,
                'name' => (string) $assignment->role_name,
                'role_class' => (string) $assignment->role_class,
                'is_system' => (bool) $assignment->is_system,
            ])->values()->all();
            $memberGroups = $membershipAssignments->unique('group_id')->map(static fn (object $assignment): array => [
                'id' => (int) $assignment->group_id,
                'name' => (string) $assignment->group_name,
            ])->values()->all();

            $member->roles = $memberRoles;
            $member->groups = $memberGroups;
            $member->role_id = count($memberRoles) === 1 ? $memberRoles[0]['id'] : null;
            $member->role_name = $memberRoles === []
                ? null
                : implode('، ', array_column($memberRoles, 'name'));

            $avatarAssetId = $member->avatar_asset_id === null ? null : (int) $member->avatar_asset_id;
            unset($member->avatar_asset_id, $member->membership_id);
            $member->avatar = $avatars->payload($avatarAssetId, (string) $account->tenant_id, (int) $member->id);
            if ($member->avatar !== null) {
                $member->avatar['url'] = route('identity.users.avatar', ['userId' => (int) $member->id]);
            }

            return (array) $member;
        });

        return response()->json($results);
    }

    public function memberProfile(Request $request, string $username, CurrentAccount $accounts, ResolveUserAvatar $avatars, AuthorizationService $authorization): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $member = DB::table('identity_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', (string) $account->tenant_id)
            ->where('u.username', $username)
            ->first([
                'u.id',
                'm.id as membership_id',
                'u.username',
                'u.name',
                'u.email',
                'u.status as identity_status',
                'u.deleted_at',
                'u.deleted_by_user_id',
                'u.group_code',
                'u.email_verified_at',
                'u.person_id',
                'u.last_login_at',
                'u.password_changed_at',
                'u.created_at',
                'u.updated_at',
                'm.status as membership_status',
                'm.created_at as joined_at',
                'u.avatar_asset_id',
            ]);

        abort_if($member === null, 404, 'Member not found in this account.');
        $canViewSensitive = $authorization->allows(
            (string) $account->tenant_id,
            (int) $request->user()->getAuthIdentifier(),
            'identity.members.sensitive.view',
        );

        $person = ! $canViewSensitive || $member->person_id === null ? null : DB::table('persons')
            ->where('id', (string) $member->person_id)
            ->first(['date_of_birth', 'gender']);

        $phoneIdentity = ! $canViewSensitive || $member->person_id === null ? null : DB::table('person_login_identities')
            ->where('person_id', (string) $member->person_id)
            ->where('identity_type', 'phone')
            ->whereNull('revoked_at')
            ->orderByDesc('verified_at')
            ->orderByDesc('created_at')
            ->first(['identifier_ciphertext', 'status', 'verified_at']);

        $phone = null;
        if ($phoneIdentity !== null) {
            try {
                $phone = Crypt::decryptString((string) $phoneIdentity->identifier_ciphertext);
            } catch (Throwable) {
                $phone = null;
            }
        }

        $nationalDocument = ! $canViewSensitive || $member->person_id === null ? null : DB::table('person_identity_documents')
            ->where('person_id', (string) $member->person_id)
            ->whereIn('document_type', ['national_id', 'national_identity', 'national-code', 'national_code'])
            ->whereNull('revoked_at')
            ->orderByDesc('verified_at')
            ->orderByDesc('created_at')
            ->first(['document_number_ciphertext', 'status', 'verified_at']);

        $nationalId = null;
        if ($nationalDocument !== null) {
            try {
                $nationalId = Crypt::decryptString((string) $nationalDocument->document_number_ciphertext);
            } catch (Throwable) {
                $nationalId = null;
            }
        }

        $passwordChangedAt = $member->password_changed_at === null
            ? null
            : Carbon::parse((string) $member->password_changed_at);
        $passwordAgeDays = $passwordChangedAt === null
            ? null
            : max(0, (int) $passwordChangedAt->diffInDays(now()));
        $passwordSecurityState = $passwordAgeDays === null || $passwordAgeDays > 95
            ? 'red'
            : ($passwordAgeDays > 45 ? 'yellow' : 'green');

        $directRole = DB::table('identity_membership_roles as mr')
            ->join('identity_roles as r', 'r.id', '=', 'mr.role_id')
            ->where('mr.membership_id', (int) $member->membership_id)
            ->where('mr.tenant_id', (string) $account->tenant_id)
            ->where('r.tenant_id', (string) $account->tenant_id)
            ->first(['r.id', 'r.name', 'r.role_class']);
        $roles = $directRole !== null
            ? collect([$directRole])
            : DB::table('identity_user_groups as ug')
                ->join('identity_group_roles as gr', 'gr.group_id', '=', 'ug.group_id')
                ->join('identity_roles as r', 'r.id', '=', 'gr.role_id')
                ->where('ug.membership_id', (int) $member->membership_id)
                ->where('r.tenant_id', (string) $account->tenant_id)
                ->orderBy('r.name')->get(['r.id', 'r.name', 'r.role_class']);

        $activity = DB::table('identity_activity_logs as l')
            ->leftJoin('users as actor', 'actor.id', '=', 'l.actor_user_id')
            ->where('l.tenant_id', (string) $account->tenant_id)
            ->where('l.target_user_id', (int) $member->id)
            ->orderByDesc('l.created_at')
            ->limit(10)
            ->get([
                'l.id',
                'l.event_key',
                'l.metadata',
                'l.created_at',
                'actor.name as actor_name',
            ])
            ->map(static fn (object $event): array => [
                'id' => (int) $event->id,
                'event_key' => (string) $event->event_key,
                'metadata' => $event->metadata,
                'created_at' => $event->created_at,
                'actor_name' => $event->actor_name,
            ])
            ->values();

        $avatar = $avatars->payload(
            $member->avatar_asset_id === null ? null : (int) $member->avatar_asset_id,
            (string) $account->tenant_id,
            (int) $member->id,
        );
        if ($avatar !== null) {
            $avatar['url'] = route('identity.users.avatar', ['userId' => (int) $member->id]);
        }

        return response()->json([
            'user' => [
                'username' => (string) $member->username,
                'name' => (string) $member->name,
                'email' => (string) $member->email,
                'identity_status' => (string) $member->identity_status,
                'membership_status' => (string) $member->membership_status,
                'deleted_at' => $member->deleted_at,
                'deleted_by_user_id' => $member->deleted_by_user_id === null ? null : (int) $member->deleted_by_user_id,
                'group_code' => $member->group_code,
                'email_verified' => $member->email_verified_at !== null,
                'email_verified_at' => $member->email_verified_at,
                'sensitive_data_access' => $canViewSensitive,
                'phone' => $phone === null ? null : $this->maskIdentifier($phone, 3, 4),
                'phone_verified' => $phoneIdentity !== null && $phoneIdentity->status === 'verified',
                'phone_verified_at' => $phoneIdentity?->verified_at,
                'date_of_birth' => $person?->date_of_birth,
                'gender' => $person?->gender,
                'national_id_masked' => $nationalId === null ? null : $this->maskIdentifier($nationalId, 2, 2),
                'national_id_status' => $nationalDocument?->status,
                'national_id_verified_at' => $nationalDocument?->verified_at,
                'last_login_at' => $member->last_login_at,
                'password_changed_at' => $member->password_changed_at,
                'password_age_days' => $passwordAgeDays,
                'password_security_state' => $passwordSecurityState,
                'joined_at' => $member->joined_at,
                'created_at' => $member->created_at,
                'updated_at' => $member->updated_at,
                'roles' => $roles,
                'avatar' => $avatar,
                'activity' => $activity,
            ],
        ]);
    }

    private function maskIdentifier(string $value, int $visibleStart, int $visibleEnd): string
    {
        $digits = preg_replace('/\\D+/', '', $value) ?? '';
        if ($digits === '') {
            return '••••';
        }

        $length = strlen($digits);
        if ($length <= $visibleStart + $visibleEnd) {
            return str_repeat('•', max(4, $length));
        }

        $masked = substr($digits, 0, $visibleStart)
            .str_repeat('•', max(3, $length - $visibleStart - $visibleEnd))
            .substr($digits, -$visibleEnd);

        return str_starts_with($value, '+') ? '+'.$masked : $masked;
    }

    public function show(Request $request, CurrentAccount $accounts, ResolveUserAvatar $avatars): JsonResponse
    {
        $user = $request->user();
        $account = $accounts->forUser((int) $user->getAuthIdentifier());
        $group = GroupCode::tryFrom((string) $user->getAttribute('group_code'));

        return response()->json([
            'user' => $user->makeHidden('avatar_asset_id'),
            'avatar' => $account === null ? null : $avatars->payload($user->avatar_asset_id === null ? null : (int) $user->avatar_asset_id, (string) $account->tenant_id, (int) $user->getAuthIdentifier()),
            'workspace' => $group === null ? null : [
                'key' => $group->workspaceKey(),
                'group_code' => $group->value,
            ],
        ]);
    }

    public function profileAvatar(Request $request, CurrentAccount $accounts, ResolveUserAvatar $avatars): StreamedResponse
    {
        return $this->streamAvatar($request, (int) $request->user()->getAuthIdentifier(), $accounts, $avatars, false);
    }

    public function directoryAvatar(Request $request, int $userId, CurrentAccount $accounts, ResolveUserAvatar $avatars): StreamedResponse
    {
        return $this->streamAvatar($request, $userId, $accounts, $avatars, true);
    }

    private function streamAvatar(Request $request, int $userId, CurrentAccount $accounts, ResolveUserAvatar $avatars, bool $requireMembership): StreamedResponse
    {
        $viewer = $request->user();
        $account = $accounts->forUser((int) $viewer->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        if ($requireMembership) {
            $member = DB::table('identity_memberships')
                ->where('tenant_id', (string) $account->tenant_id)
                ->where('user_id', $userId)
                ->exists();
            abort_unless($member, 404);
        }

        $target = DB::table('users')->where('id', $userId)->first(['avatar_asset_id']);
        abort_if($target === null || $target->avatar_asset_id === null, 404);
        $asset = $avatars->assertReferenced((int) $target->avatar_asset_id, (string) $account->tenant_id);

        $derivative = DB::table('user_media_derivatives')
            ->where('tenant_id', (string) $account->tenant_id)
            ->where('owner_user_id', (int) $asset->owner_user_id)
            ->where('asset_id', (int) $asset->id)
            ->where('variant', 'webp')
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

    public function passwordPolicy(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        $configuredLength = $account === null ? null : DB::table('identity_settings')
            ->where('tenant_id', (string) $account->tenant_id)
            ->where('key', 'password_min_length')
            ->value('value');
        $minimumLength = max(8, min(128, (int) (json_decode((string) $configuredLength, true) ?? 8)));

        return response()->json([
            'min_length' => $minimumLength,
            'requires_letter' => true,
            'requires_number' => true,
            'requires_symbol' => true,
        ]);
    }

    public function changePassword(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        $configuredLength = $account === null ? null : DB::table('identity_settings')
            ->where('tenant_id', (string) $account->tenant_id)
            ->where('key', 'password_min_length')
            ->value('value');
        $minimumLength = max(8, min(128, (int) (json_decode((string) $configuredLength, true) ?? 8)));

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => [
                'required',
                'string',
                'confirmed',
                Password::min($minimumLength)->letters()->numbers()->symbols(),
            ],
        ]);

        $user = $request->user();
        abort_unless(Hash::check($validated['current_password'], (string) $user->getAuthPassword()), 422, 'رمز فعلی صحیح نیست.');

        $user->forceFill(['password' => $validated['password'], 'password_changed_at' => now()])->save();
        if ($account !== null && DB::getSchemaBuilder()->hasTable('identity_activity_logs')) {
            DB::table('identity_activity_logs')->insert([
                'tenant_id' => (string) $account->tenant_id,
                'actor_user_id' => (int) $user->getAuthIdentifier(),
                'target_user_id' => (int) $user->getAuthIdentifier(),
                'event_key' => 'identity.auth.password_changed',
                'metadata' => json_encode([], JSON_THROW_ON_ERROR),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => now(),
            ]);
        }

        return response()->json(['status' => 'password_updated']);
    }

    public function changeGroup(Request $request, int $userId, ChangeUserGroup $changeGroup): JsonResponse
    {
        $validated = $request->validate([
            'group_code' => ['required', 'string', 'size:4'],
        ]);

        $group = GroupCode::tryFrom($validated['group_code']);

        if ($group === null) {
            return response()->json([
                'message' => 'The selected group code is invalid.',
            ], 422);
        }

        $user = $changeGroup->execute($request->user(), $userId, $group);
        $currentGroup = GroupCode::tryFrom((string) $user->getAttribute('group_code'));

        return response()->json([
            'user' => $user,
            'workspace' => $currentGroup === null ? null : [
                'key' => $currentGroup->workspaceKey(),
                'group_code' => $currentGroup->value,
            ],
        ]);
    }

    public function update(Request $request, UpdateUserProfile $profile, CurrentAccount $accounts, ResolveUserAvatar $avatars): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'avatar_asset_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $account = $accounts->forUser((int) $user->getAuthIdentifier());
        $avatarProvided = array_key_exists('avatar_asset_id', $validated);
        abort_if($avatarProvided && $validated['avatar_asset_id'] !== null && $account === null, 403, 'Account access denied.');
        $beforeName = (string) $user->name;
        $beforeAvatarAssetId = $user->avatar_asset_id === null ? null : (int) $user->avatar_asset_id;
        $updated = $profile->execute(
            $user,
            $validated['name'],
            $avatarProvided ? ($validated['avatar_asset_id'] === null ? null : (int) $validated['avatar_asset_id']) : null,
            $avatarProvided,
            (string) ($account->tenant_id ?? ''),
            $avatars,
        );

        $changedFields = [];
        if ($beforeName !== (string) $updated->name) {
            $changedFields[] = 'name';
        }
        $afterAvatarAssetId = $updated->avatar_asset_id === null ? null : (int) $updated->avatar_asset_id;
        if ($avatarProvided && $beforeAvatarAssetId !== $afterAvatarAssetId) {
            $changedFields[] = 'avatar';
        }

        if ($changedFields !== [] && $account !== null && DB::getSchemaBuilder()->hasTable('identity_activity_logs')) {
            $metadata = ['changed_fields' => $changedFields];
            if (in_array('avatar', $changedFields, true)) {
                $metadata['avatar_asset_id_before'] = $beforeAvatarAssetId;
                $metadata['avatar_asset_id_after'] = $afterAvatarAssetId;
            }

            DB::table('identity_activity_logs')->insert([
                'tenant_id' => (string) $account->tenant_id,
                'actor_user_id' => (int) $user->getAuthIdentifier(),
                'target_user_id' => (int) $user->getAuthIdentifier(),
                'event_key' => 'identity.profile.updated',
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => now(),
            ]);
        }

        return response()->json([
            'user' => $updated->makeHidden('avatar_asset_id'),
            'avatar' => $account === null ? null : $avatars->payload($updated->avatar_asset_id === null ? null : (int) $updated->avatar_asset_id, (string) $account->tenant_id, (int) $updated->getAuthIdentifier()),
        ]);
    }
}
