<?php

declare(strict_types=1);

namespace Tests\Feature\Automation;

use App\Models\User;
use Modules\Automation\Infrastructure\Consumers\CaptureCampaignTrigger;
use App\Infrastructure\EventBus\IntegrationEventPublished;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class AutomationCampaignApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_and_activate_a_versioned_multichannel_campaign(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Automation Owner', 'automation-owner@example.test', 'password', SiteCountryCode::AZ);
        $response = $this->actingAs($owner)->postJson('/api/v1/automation/campaigns', [
            'name' => 'Customer birthday', 'trigger_type' => 'calendar',
            'trigger_config' => ['field' => 'birthday', 'recurrence' => 'yearly', 'time' => '09:00'],
            'audience_config' => ['segment' => 'customers_with_birthday'], 'channels' => ['sms', 'email'],
            'template_snapshot' => ['subject' => 'Happy birthday', 'body' => 'Happy birthday {{name}}'], 'timezone' => 'Asia/Tehran',
        ])->assertCreated()->assertJsonPath('campaign.status', 'draft')->assertJsonPath('campaign.version', 1);
        $campaignId = (string) $response->json('campaign.id');
        $this->actingAs($owner)->postJson('/api/v1/automation/campaigns/'.$campaignId.'/activate')->assertOk()->assertJsonPath('campaign.status', 'active');
        $this->assertDatabaseHas('automation_campaigns', [
            'id' => $campaignId,
            'tenant_id' => DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id'),
            'status' => 'active',
        ]);
    }

    public function test_campaigns_are_tenant_scoped(): void
    {
        $first = app(BootstrapOwner::class)->execute('First Owner', 'automation-first@example.test', 'password', SiteCountryCode::AZ);
        $second = app(BootstrapOwner::class)->execute('Second Owner', 'automation-second@example.test', 'password', SiteCountryCode::AZ);
        $this->actingAs($first)->postJson('/api/v1/automation/campaigns', $this->campaignPayload())->assertCreated();
        $this->actingAs($second)->getJson('/api/v1/automation/campaigns')->assertOk()->assertJsonCount(0, 'campaigns');
    }

    public function test_regular_member_cannot_manage_campaigns(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Security Owner', 'automation-security@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $memberId = DB::table('users')->insertGetId([
            'name' => 'Regular Member', 'email' => 'automation-member@example.test', 'password' => bcrypt('password'), 'status' => 'active',
        ]);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $memberId, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $member = User::query()->findOrFail($memberId);
        $this->actingAs($member)->postJson('/api/v1/automation/campaigns', $this->campaignPayload())->assertForbidden();
    }

    public function test_active_campaign_must_be_paused_before_versioned_edit(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Version Owner', 'automation-version@example.test', 'password', SiteCountryCode::AZ);
        $response = $this->actingAs($owner)->postJson('/api/v1/automation/campaigns', $this->campaignPayload())->assertCreated();
        $campaignId = (string) $response->json('campaign.id');
        $this->actingAs($owner)->postJson('/api/v1/automation/campaigns/'.$campaignId.'/activate')->assertOk();
        $this->actingAs($owner)->patchJson('/api/v1/automation/campaigns/'.$campaignId, ['name' => 'Changed'])->assertStatus(409);
        $this->actingAs($owner)->postJson('/api/v1/automation/campaigns/'.$campaignId.'/pause')->assertOk()->assertJsonPath('campaign.status', 'paused');
        $this->actingAs($owner)->patchJson('/api/v1/automation/campaigns/'.$campaignId, ['name' => 'Changed'])->assertOk()->assertJsonPath('campaign.version', 2);
    }

    public function test_matching_integration_event_creates_one_idempotent_campaign_run(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Event Owner', 'automation-event@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');

        $response = $this->actingAs($owner)->postJson('/api/v1/automation/campaigns', [
            'name' => 'Order follow-up',
            'trigger_type' => 'event',
            'trigger_config' => ['event_type' => 'order.confirmed'],
            'audience_config' => ['segment' => 'event_subject'],
            'channels' => ['email'],
            'template_snapshot' => ['subject' => 'Order confirmed', 'body' => 'Your order is confirmed.'],
            'timezone' => 'Asia/Tehran',
        ])->assertCreated();

        $campaignId = (string) $response->json('campaign.id');
        $this->actingAs($owner)->postJson('/api/v1/automation/campaigns/'.$campaignId.'/activate')->assertOk();

        $event = new IntegrationEventPublished(
            deliveryId: 'delivery-1',
            messageId: 'message-1',
            tenantId: $tenantId,
            channel: 'notification',
            eventType: 'order.confirmed',
            schemaVersion: 1,
            payload: ['order_id' => 'order-123'],
        );

        app(CaptureCampaignTrigger::class)->handle($event);
        app(\App\Modules\Automation\Infrastructure\Consumers\CaptureCampaignTrigger::class)->handle($event);

        $this->assertDatabaseCount('automation_campaign_runs', 1);
        $run = DB::table('automation_campaign_runs')->first();
        self::assertSame($campaignId, $run->campaign_id);
        self::assertSame('pending', $run->status);
        self::assertStringContainsString('message-1', $run->idempotency_key);
        self::assertStringNotContainsString('order-123', $run->execution_snapshot);
    }

    public function test_integration_event_does_not_create_runs_for_unmatched_or_inactive_campaigns(): void
    {
        $owner = app(BootstrapOwner::class)->execute('No Match Owner', 'automation-no-match@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');

        $response = $this->actingAs($owner)->postJson('/api/v1/automation/campaigns', [
            'name' => 'Birthday reminder',
            'trigger_type' => 'event',
            'trigger_config' => ['event_type' => 'customer.birthday'],
            'audience_config' => ['segment' => 'birthday_customers'],
            'channels' => ['sms'],
            'template_snapshot' => ['body' => 'Happy birthday'],
            'timezone' => 'Asia/Tehran',
        ])->assertCreated();

        $event = new IntegrationEventPublished(
            deliveryId: 'delivery-2',
            messageId: 'message-2',
            tenantId: $tenantId,
            channel: 'notification',
            eventType: 'order.confirmed',
            schemaVersion: 1,
            payload: [],
        );

        app(\App\Modules\Automation\Infrastructure\Consumers\CaptureCampaignTrigger::class)->handle($event);
        self::assertSame(0, DB::table('automation_campaign_runs')->count());

        $this->assertDatabaseHas('automation_campaigns', [
            'id' => (string) $response->json('campaign.id'),
            'status' => 'draft',
        ]);
    }

    /** @return array<string, mixed> */
    private function campaignPayload(): array
    {
        return [
            'name' => 'Inactive customer reminder', 'trigger_type' => 'relative',
            'trigger_config' => ['event' => 'last_purchase', 'after_days' => 90, 'time' => '10:00'],
            'audience_config' => ['segment' => 'customers_without_recent_purchase'], 'channels' => ['sms'],
            'template_snapshot' => ['body' => 'We miss you {{name}}'], 'timezone' => 'Asia/Tehran',
        ];
    }
}
