<?php

declare(strict_types=1);

namespace Tests\Feature\Automation;

use App\Infrastructure\EventBus\IntegrationEventPublished;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Automation\Infrastructure\Consumers\CaptureCampaignTrigger;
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
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('automation_campaign_audit_events', [
            'campaign_id' => $campaignId,
            'event_key' => 'automation.campaign.activated',
        ]);
    }

    public function test_active_super_admin_can_manage_installation_campaigns(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Campaign Owner', 'automation-super-owner@example.test', 'password', SiteCountryCode::AZ);
        $superAdmin = User::factory()->create(['email' => 'automation-super@example.test', 'status' => 'active']);
        DB::table('identity_super_admins')->insert([
            'user_id' => $superAdmin->id,
            'assigned_by_user_id' => $owner->id,
            'status' => 'active',
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->postJson('/api/v1/automation/campaigns', $this->campaignPayload())->assertCreated();
        $this->actingAs($superAdmin)->getJson('/api/v1/automation/campaigns')
            ->assertOk()
            ->assertJsonCount(1, 'campaigns');
    }

    public function test_regular_user_cannot_manage_campaigns(): void
    {
        app(BootstrapOwner::class)->execute('Security Owner', 'automation-security@example.test', 'password', SiteCountryCode::AZ);
        $member = User::factory()->create(['email' => 'automation-member@example.test', 'status' => 'active']);

        $this->actingAs($member)->postJson('/api/v1/automation/campaigns', $this->campaignPayload())->assertForbidden();
        $this->actingAs($member)->getJson('/api/v1/automation/campaigns')->assertForbidden();
    }

    public function test_campaign_creation_rolls_back_when_audit_record_cannot_be_written(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Atomicity Owner', 'automation-atomicity@example.test', 'password', SiteCountryCode::AZ);

        DB::listen(static function (QueryExecuted $query): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'insert into')
                && str_contains(strtolower($query->sql), 'automation_campaign_audit_events')) {
                throw new \RuntimeException('Simulated audit persistence failure.');
            }
        });

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($owner)->postJson('/api/v1/automation/campaigns', $this->campaignPayload());
            self::fail('The simulated audit failure should escape the request.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated audit persistence failure.', $exception->getMessage());
        }

        $this->assertDatabaseCount('automation_campaigns', 0);
        $this->assertDatabaseCount('automation_campaign_audit_events', 0);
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
            channel: 'notification',
            eventType: 'order.confirmed',
            schemaVersion: 1,
            payload: ['order_id' => 'order-123'],
        );

        app(CaptureCampaignTrigger::class)->handle($event);
        app(CaptureCampaignTrigger::class)->handle($event);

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
            channel: 'notification',
            eventType: 'order.confirmed',
            schemaVersion: 1,
            payload: [],
        );

        app(CaptureCampaignTrigger::class)->handle($event);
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
