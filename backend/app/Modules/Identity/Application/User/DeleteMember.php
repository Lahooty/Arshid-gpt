<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Content\Application\Ownership\TransferContentOwnershipForDepartingMember;

final readonly class DeleteMember
{
    public function __construct(private TransferContentOwnershipForDepartingMember $contentOwnership) {}

    public function execute(string $installationKey, int $actorUserId, int $targetUserId, int $expectedTransferredContentCount, int $expectedAnonymizedCommentCount, ?string $reason, ?string $ipAddress, ?string $userAgent): array
    {
        return DB::transaction(function () use ($installationKey, $actorUserId, $targetUserId, $expectedTransferredContentCount, $expectedAnonymizedCommentCount, $reason, $ipAddress, $userAgent): array {
            $ownerId = (int) (DB::table('identity_site_owner')->where('site_key', 'primary')->value('user_id') ?? 0);
            abort_if($ownerId === 0, 409, 'The installation Owner is not configured.');
            abort_if($ownerId === $targetUserId, 403, 'The installation Owner cannot be deactivated.');
            abort_if($actorUserId === $targetUserId, 422, 'You cannot deactivate your own account.');
            $user = DB::table('users')->where('id', $targetUserId)->lockForUpdate()->first();
            abort_if($user === null, 404, 'User not found.');
            abort_if($user->status === 'deleted' || $user->deleted_at !== null, 409, 'This user has already been deactivated.');
            abort_unless(in_array($user->status, ['active', 'suspended'], true), 409, 'This user is not eligible for deactivation.');
            $isActiveSuperAdmin = DB::table('identity_super_admins')->where('user_id', $targetUserId)->where('status', 'active')->exists();
            abort_if($isActiveSuperAdmin && $ownerId !== $actorUserId, 403, 'Only the installation Owner can deactivate an active Super Admin.');

            $contentCount = DB::table('content_pages')->where('tenant_id', $installationKey)->where(static function ($query) use ($targetUserId): void {
                $query->where('current_owner_user_id', $targetUserId)->orWhere(static function ($fallback) use ($targetUserId): void {
                    $fallback->whereNull('current_owner_user_id')->where('author_user_id', $targetUserId);
                });
            })->count();
            $commentCount = DB::table('content_comments')->where('tenant_id', $installationKey)->where('author_user_id', $targetUserId)->whereNull('deleted_at')->count();
            abort_unless($contentCount === $expectedTransferredContentCount && $commentCount === $expectedAnonymizedCommentCount, 409, 'User data changed after the deactivation preview. Generate a new preview before continuing.');

            $now = now();
            $transferred = $this->contentOwnership->execute($installationKey, $targetUserId, $ownerId, $actorUserId);
            abort_unless($transferred === $expectedTransferredContentCount, 409, 'Content ownership changed during deactivation. The operation was cancelled.');
            if ($isActiveSuperAdmin) {
                DB::table('identity_super_admins')->where('user_id', $targetUserId)->where('status', 'active')->update([
                    'status' => 'revoked', 'revoked_by_user_id' => $actorUserId, 'revoked_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('identity_user_responsibilities')->where('user_id', $targetUserId)->whereIn('status', ['pending', 'active'])->update([
                'status' => 'revoked', 'revoked_by_user_id' => $actorUserId, 'revoked_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('identity_user_roles')->where('user_id', $targetUserId)->delete();
            DB::table('identity_user_groups')->where('user_id', $targetUserId)->delete();
            DB::table('identity_user_permission_overrides')->where('user_id', $targetUserId)->delete();

            DB::table('users')->where('id', $targetUserId)->update([
                'status' => 'deleted', 'deleted_at' => $now, 'deleted_by_user_id' => $actorUserId,
                'remember_token' => null, 'updated_at' => $now,
            ]);
            DB::table('sessions')->where('user_id', $targetUserId)->delete();
            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $targetUserId)->delete();
            }
            DB::table('identity_activity_logs')->insert([
                'tenant_id' => $installationKey, 'actor_user_id' => $actorUserId, 'target_user_id' => $targetUserId,
                'event_key' => 'identity.user.deactivated',
                'metadata' => json_encode([
                    'previous_status' => $user->status, 'new_status' => 'deleted',
                    'transferred_content_count' => $transferred, 'anonymized_comment_count' => $commentCount,
                    'confirmation_phrase_used' => true, 'reason' => $reason, 'personal_gallery_transferred' => false,
                    'roles_revoked' => true, 'groups_revoked' => true, 'responsibilities_revoked' => true,
                ], JSON_THROW_ON_ERROR),
                'ip_address' => $ipAddress, 'user_agent' => mb_substr((string) $userAgent, 0, 512), 'created_at' => $now,
            ]);
            return ['user_id' => $targetUserId, 'status' => 'deleted', 'transferred_content_count' => $transferred, 'anonymized_comment_count' => $commentCount, 'deactivated_at' => $now->toISOString()];
        });
    }
}
