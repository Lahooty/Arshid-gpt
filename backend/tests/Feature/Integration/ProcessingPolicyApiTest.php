<?php

declare(strict_types=1);

namespace Tests\\Feature\\Integration;

use App\\Infrastructure\\EventBus\\ProcessingMode;
use App\\Models\\User;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Identity\\Application\\Account\\CurrentAccount;
use Modules\\Identity\\Application\\User\\BootstrapOwner;
use Modules\\Settings\\Domain\\Site\\SiteCountryCode;
use Tests\\TestCase;

final class ProcessingPolicyApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_read_both_independent_policy_sets_and_all_seven_modes(): void
    {
        [$owner, $tenantId] = $this->owner('policy-read-owner@example.test');

        $this->actingAs($owner)->getJson('/api/v1/integrations/processing-policies')
            ->assertOk()
            ->assertJsonCount(7, 'available_modes')
            ->assertJsonPath('data.replication', [])
            ->assertJsonPath('data.notifications', []);
    }

    public function test_replication_and_notification_policy_updates_are_independent_and_audited(): void
    {
        [$owner, $tenantId] = $this->owner('policy-update-owner@example.test');

        $this->actingAs($owner)
            ->patchJson('/api/v1/integrations/processing-policies/replication', [
                'mode' => ProcessingMode::MANUAL->value,
            ])->assertOk()
            ->assertJsonPath('data.category', 'replication')
            ->assertJsonPath('data.event_type', '*')
            ->assertJsonPath('data.mode', 'manual');

        $this->patchJson('/api/v1/integrations/processing-policies/notifications', [
            'mode' => ProcessingMode::EVERY_5_MINUTES->value,
        ])->assertOk()
            ->assertJsonPath('data.category', 'notifications')
            ->assertJsonPath('data.mode', '5_minutes');

        self::assertSame('manual', DB::table('replication_policies')->where('tenant_id', $tenantId)->where('event_type', '*')->value('mode'));
        self::assertSame('5_minutes', DB::table('notification_delivery_policies')->where('tenant_id', $tenantId)->where('event_type', '*')->value('mode'));
        self::assertSame(2, DB::table('identity_activity_logs')->where('tenant_id', $tenantId)->where('event_key', 'integrations.processing_policy.updated')->count());
    }

    public function test_event_specific_policy_can_be_saved_without_overwriting_account_default(): void
    {
        [$owner, $tenantId] = $this->owner('policy-override-owner@example.test');
        DB::table('replication_policies')->insert([
            'tenant_id' => $tenantId,
            'event_type' => '*',
            'mode' => ProcessingMode::EVERY_5_MINUTES->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->patchJson('/api/v1/integrations/processing-policies/replication', [
                'event_type' => 'inventory.stock.changed',
                'mode' => ProcessingMode::REALTIME->value,
            ])->assertOk();

        self::assertSame('5_minutes', DB::table('replication_policies')->where('tenant_id', $tenantId)->where('event_type', '*')->value('mode'));
        self::assertSame('realtime', DB::table('replication_policies')->where('tenant_id', $tenantId)->where('event_type', 'inventory.stock.changed')->value('mode'));
    }

    public function test_policy_update_rejects_unknown_mode_and_invalid_event_type(): void
    {
        [$owner] = $this->owner('policy-validation-owner@example.test');

        $this->actingAs($owner)
            ->patchJson('/api/v1/integrations/processing-policies/replication', ['mode' => '20_minutes'])
            ->assertUnprocessable();

        $this->patchJson('/api/v1/integrations/processing-policies/replication', [
            'event_type' => 'Invalid Event Type',
            'mode' => ProcessingMode::MANUAL->value,
        ])->assertUnprocessable();
    }

    public function test_policy_read_and_write_are_scoped_to_authenticated_account(): void
    {
        [$owner, $tenantId] = $this->owner('policy-scope-owner@example.test');
        [, $otherTenantId] = $this->owner('policy-scope-other@example.test');

        DB::table('replication_policies')->insert([
            'tenant_id' => $otherTenantId,
            'event_type' => '*',
            'mode' => ProcessingMode::NEVER->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->getJson('/api/v1/integrations/processing-policies')
            ->assertOk()
            ->assertJsonPath('data.replication', []);

        $this->patchJson('/api/v1/integrations/processing-policies/replication', [
            'mode' => ProcessingMode::MANUAL->value,
        ])->assertOk();

        self::assertSame('never', DB::table('replication_policies')->where('tenant_id', $otherTenantId)->value('mode'));
        self::assertSame('manual', DB::table('replication_policies')->where('tenant_id', $tenantId)->value('mode'));
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Policy API Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }
}
