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

    /** @return array{user_id: int, status: string, membership_status: string, transferred_content_count: int, deleted_at: string} */
    public function execute(
        string $tenantId,
        int $actorUserId,
        int $targetUserId,
        string $confirmationPhrase,
        int $expectedTransferredContentCount,
        int $expectedAnonymizedCommentCount,
        ?string $reason,
        ?string $ipAddress,
        ?string $userAgent,
    ): array {
        return DB::transaction(function () use ($tenantId, $actorUserId, $targetUserId, $confirmationPhrase, $expectedTransferredContentCount, $expectedAnonymizedCommentCount, $reason, $ipAddress, $userAgent): array {
            $account = DB::table('accounts')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            abort_if($account === null, 404, 'Account not found.');

            abort_if((int) $account->owner_user_id === $targetUserId, 403, 'The account Owner cannot be deleted.');
            abort_if($actorUserId === $targetUserId, 422, 'You cannot delete your own account through member management.');

            $membership = DB::table('identity_memberships')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $targetUserId)
                ->lockForUpdate()
                ->first();
            abort_if($membership === null, 404, 'Member not found in this account.');

            $user = DB::table('users')->where('id', $targetUserId)->lockForUpdate()->first();
            abort_if($user === null, 404, 'Identity not found.');
            abort_if($user->status === 'deleted' || $user->deleted_at !== null, 409, 'This identity has already been deleted.');
            abort_unless(in_array($user->status, ['active', 'suspended'], true), 409, 'This identity is not eligible for deletion.');
            abort_unless(in_array($membership->status, ['active', 'suspended'], true), 409, 'This membership is not eligible for deletion.');
            $isActiveSuperAdmin = DB::table('identity_super_admins')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $targetUserId)
                ->where('status', 'active')
                ->exists();
            abort_if($isActiveSuperAdmin && (int) $account->owner_user_id !== $actorUserId, 403, 'Only the account Owner can delete an active Super Admin.');

            $contentCountBeforeDelete = DB::table('content_pages')->where('tenant_id', $tenantId)
                ->where(static function ($query) use ($targetUserId): void {
                    $query->where('current_owner_user_id', $targetUserId)
                        ->orWhere(static function ($fallback) use ($targetUserId): void {
                            $fallback->whereNull('current_owner_user_id')->where('author_user_id', $targetUserId);
                        });
                })->count();
            $commentCountBeforeDelete = DB::table('content_comments')
                ->where('tenant_id', $tenantId)->where('author_user_id', $targetUserId)
                ->orderBy('id')->lockForUpdate()->get(['id'])->count();
            abort_unless($contentCountBeforeDelete === $expectedTransferredContentCount
                && $commentCountBeforeDelete === $expectedAnonymizedCommentCount,
                409, 'Member data changed after the deletion preview. Generate a new preview before continuing.');

            $now = now();
            $transferredContentCount = $this->contentOwnership->execute(
                $tenantId,
                $targetUserId,
                (int) $account->owner_user_id,
                $actorUserId,
            );
            abort_unless($transferredContentCount === $expectedTransferredContentCount, 409, 'Content ownership changed during deletion. The operation was cancelled.');

            if ($isActiveSuperAdmin) {
                DB::table('identity_super_admins')->where('tenant_id', $tenantId)->where('user_id', $targetUserId)->where('status', 'active')->update([
                    'status' => 'revoked', 'revoked_by_user_id' => $actorUserId, 'revoked_at' => $now, 'updated_at' => $now,
                ]);
            }

            DB::table('identity_memberships')->where('id', $membership->id)->update([
                'status' => 'revoked',
                'updated_at' => $now,
            ]);

            DB::table('users')->where('id', $targetUserId)->update([
                'status' => 'deleted',
                'deleted_at' => $now,
                'deleted_by_user_id' => $actorUserId,
                'remember_token' => null,
                'updated_at' => $now,
            ]);

            DB::table('sessions')->where('user_id', $targetUserId)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();

            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $targetUserId)
                    ->delete();
            }

            DB::table('identity_activity_logs')->insert([
                'tenant_id' => $tenantId,
                'actor_user_id' => $actorUserId,
                'target_user_id' => $targetUserId,
                'event_key' => 'identity.member.deleted',
                'metadata' => json_encode([
                    'previous_identity_status' => $user->status,
                    'previous_membership_status' => $membership->status,
                    'new_identity_status' => 'deleted',
                    'new_membership_status' => 'revoked',
                    'transferred_content_count' => $transferredContentCount,
                    'anonymized_comment_count' => $commentCountBeforeDelete,
                    'confirmation_phrase_used' => true,
                    'reason' => $reason,
                    'personal_gallery_transferred' => false,
                ], JSON_THROW_ON_ERROR),
                'ip_address' => $ipAddress,
                'user_agent' => mb_substr((string) $userAgent, 0, 512),
                'created_at' => $now,
            ]);

            return [
                'user_id' => $targetUserId,
                'status' => 'deleted',
                'membership_status' => 'revoked',
                'transferred_content_count' => $transferredContentCount,
                'anonymized_comment_count' => $commentCountBeforeDelete,
                'deleted_at' => $now->toISOString(),
            ];
        });
    }
}
