<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Application\User\SidGenerator;
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Identity\Domain\Authorization\SiteTypeGroupPolicy;
use Modules\Settings\Application\Site\SiteProfileRepository;
use Modules\Settings\Domain\Site\SiteCapabilityProfile;
use Modules\Settings\Domain\Site\SiteType;
use RuntimeException;
use Throwable;

final class ReconcileSiteTypeDowngrade implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 900;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    public function __construct(public readonly int $migrationId) {}

    public function handle(SiteTypeGroupPolicy $policy, SidGenerator $sidGenerator, SiteProfileRepository $profiles): void
    {
        $migration = DB::table('identity_site_type_migrations')->where('id', $this->migrationId)->first();
        if ($migration === null || $migration->status !== 'running') {
            return;
        }
        $source = SiteType::from((string) $migration->from_type);
        $target = SiteType::from((string) $migration->target_type);
        $allowed = $policy->availableGroupCodes($target->value);
        $sourceCapabilities = array_map(
            static fn ($capability): string => $capability->value,
            $source->capabilities(),
        );
        $targetCapabilities = array_map(
            static fn ($capability): string => $capability->value,
            $target->capabilities(),
        );
        $isDowngrade = array_diff($sourceCapabilities, $targetCapabilities) !== [];
        $managers = $isDowngrade ? ['1090', '1100', '1190', '1200'] : [];
        $lastUserId = (int) $migration->last_user_id;

        while (true) {
            $ids = DB::table('identity_memberships')->where('tenant_id', $migration->tenant_id)
                ->where('user_id', '>', $lastUserId)
                ->orderBy('user_id')->limit(200)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            if ($ids === []) {
                break;
            }
            DB::transaction(function () use ($ids, $migration, $allowed, $managers, $sidGenerator): void {
                foreach (DB::table('users')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get() as $user) {
                    $old = (string) $user->group_code;
                    if (in_array($old, ['1000', '1010'], true)) {
                        continue;
                    }
                    $manager = in_array($old, $managers, true) && $old !== '1190';
                    if ($manager === false && in_array($old, $allowed, true)) {
                        continue;
                    }
                    $group = in_array($old, $managers, true) ? GroupCode::SITE_MANAGER : GroupCode::SITE_MEMBER;
                    $created = $user->created_at ? Carbon::parse($user->created_at) : now();
                    $username = (string) $user->username;
                    if (preg_match('/^[A-Za-z0-9]{1,64}$/', $username) !== 1) {
                        $username = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', $username) ?? '');
                        $username = $username !== '' ? substr($username, 0, 52) : 'user'.$user->id;
                        while (DB::table('users')->where('username', $username)->where('id', '<>', $user->id)->exists()) {
                            $username = substr($username, 0, 56).Str::lower(Str::random(6));
                        }
                    }
                    DB::table('users')->where('id', $user->id)->update([
                        'username' => $username, 'group_code' => $group->value,
                        'sid' => $sidGenerator->generateUnique($username, $group, $created, now()), 'updated_at' => now(),
                    ]);
                    $membership = DB::table('identity_memberships')->where('tenant_id', $migration->tenant_id)->where('user_id', $user->id)->first();
                    if ($membership !== null) {
                        DB::table('identity_user_groups')->where('membership_id', $membership->id)->delete();
                        DB::table('identity_membership_responsibilities')->where('membership_id', $membership->id)
                            ->whereIn('status', ['pending', 'active'])->update([
                                'status' => 'revoked', 'revoked_by_user_id' => $migration->approved_by_user_id,
                                'revoked_at' => now(), 'updated_at' => now(),
                            ]);
                    }
                    DB::table('identity_user_permission_overrides')->where('tenant_id', $migration->tenant_id)->where('user_id', $user->id)->delete();
                }
                DB::table('identity_site_type_migrations')->where('id', $this->migrationId)->update([
                    'last_user_id' => max($ids), 'processed_members' => DB::raw('processed_members + '.count($ids)), 'updated_at' => now(),
                ]);
            });

            $lastUserId = max($ids);
        }

        DB::transaction(function () use ($migration, $target, $profiles, $allowed, $managers): void {
            $row = DB::table('identity_site_type_migrations')->where('id', $this->migrationId)->lockForUpdate()->first();
            if ($row === null || $row->status !== 'running') {
                return;
            }
            $membershipCount = DB::table('identity_memberships')
                ->where('tenant_id', (string) $migration->tenant_id)
                ->count();

            if ((int) $row->processed_members !== (int) $row->total_members
                || $membershipCount !== (int) $row->total_members) {
                throw new RuntimeException('Migration verification found membership records that were not fully processed.');
            }

            $remaining = DB::table('identity_memberships')->join('users', 'users.id', '=', 'identity_memberships.user_id')
                ->where('identity_memberships.tenant_id', (string) $migration->tenant_id)
                ->whereNotIn('users.group_code', ['1000', '1010'])
                ->where(function ($query) use ($allowed, $managers): void {
                    $query->whereNotIn('users.group_code', $allowed)->orWhereIn('users.group_code', array_diff($managers, ['1190']));
                })->exists();
            if ($remaining) {
                throw new RuntimeException('Downgrade verification found incompatible group assignments.');
            }

            $profiles->save((string) $migration->tenant_id, SiteCapabilityProfile::for($target));
            DB::table('identity_site_type_migrations')->where('id', $this->migrationId)->update([
                'status' => 'completed', 'active_lock' => null, 'completed_at' => now(), 'failure_reason' => null, 'updated_at' => now(),
            ]);
        });
    }

    public function failed(Throwable $exception): void
    {
        DB::table('identity_site_type_migrations')->where('id', $this->migrationId)->where('status', 'running')->update([
            'status' => 'failed', 'failed_at' => now(), 'failure_reason' => mb_substr($exception->getMessage(), 0, 4000), 'updated_at' => now(),
        ]);
    }
}
