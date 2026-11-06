<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class OtpGatewaySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_configure_sms_and_voice_channels_without_exposing_credentials(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Gateway Owner', 'gateway-owner@example.test', 'password', SiteCountryCode::AZ);

        $response = $this->actingAs($owner)->postJson('/api/v1/identity/otp-gateways', [
            'name' => 'Primary provider',
            'driver_key' => 'generic_rest',
            'protocol' => 'rest',
            'endpoint' => 'https://sms.example.test/api',
            'port' => 443,
            'username' => 'account-user',
            'credentials' => ['api_key' => 'secret-token'],
            'sender_id' => 'ARSHIDA',
            'supported_country_codes' => ['IR', 'DE'],
            'sms_enabled' => true,
            'voice_enabled' => true,
            'sms_template' => 'otp-sms',
            'voice_template' => 'otp-call',
        ])->assertCreated()
            ->assertJsonPath('gateway.channels.sms', true)
            ->assertJsonPath('gateway.channels.voice', true)
            ->assertJsonPath('gateway.credentials_configured', true)
            ->assertJsonMissingPath('gateway.credentials');

        $id = (string) $response->json('gateway.id');
        $stored = DB::table('identity_otp_gateways')->where('id', $id)->first();

        self::assertNotSame('secret-token', $stored->credentials_ciphertext);
        self::assertSame(['api_key' => 'secret-token'], json_decode(Crypt::decryptString($stored->credentials_ciphertext), true));
        self::assertSame('draft', $stored->status);
    }

    public function test_gateway_configuration_is_tenant_scoped(): void
    {
        $owner = app(BootstrapOwner::class)->execute('First Owner', 'gateway-first@example.test', 'password', SiteCountryCode::AZ);
        $otherOwner = app(BootstrapOwner::class)->execute('Second Owner', 'gateway-second@example.test', 'password', SiteCountryCode::AZ);

        $this->actingAs($owner)->postJson('/api/v1/identity/otp-gateways', [
            'name' => 'Tenant gateway',
            'driver_key' => 'generic_rest',
            'protocol' => 'rest',
            'supported_country_codes' => ['IR'],
            'sms_enabled' => true,
            'voice_enabled' => false,
        ])->assertCreated();

        $this->actingAs($otherOwner)->getJson('/api/v1/identity/otp-gateways')->assertOk()->assertJsonCount(0, 'gateways');
    }

    public function test_gateway_requires_at_least_one_enabled_delivery_channel(): void
    {
        $owner = app(BootstrapOwner::class)->execute('No Channel Owner', 'gateway-no-channel@example.test', 'password', SiteCountryCode::AZ);

        $this->actingAs($owner)->postJson('/api/v1/identity/otp-gateways', [
            'name' => 'Disabled gateway',
            'driver_key' => 'generic_rest',
            'protocol' => 'rest',
            'supported_country_codes' => ['IR'],
            'sms_enabled' => false,
            'voice_enabled' => false,
        ])->assertUnprocessable()
            ->assertJsonPath('error.details.fields.channels.0', 'At least one OTP delivery channel must be enabled.');
    }

    public function test_owner_can_configure_email_delivery_with_encrypted_smtp_credentials(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Email Gateway Owner', 'gateway-email@example.test', 'password', SiteCountryCode::AZ);

        $response = $this->actingAs($owner)->postJson('/api/v1/identity/otp-gateways', [
            'name' => 'Email provider',
            'driver_key' => 'generic_rest',
            'protocol' => 'rest',
            'supported_country_codes' => ['IR'],
            'sms_enabled' => false,
            'voice_enabled' => false,
            'email_enabled' => true,
            'email_driver' => 'smtp',
            'email_host' => 'smtp.example.test',
            'email_port' => 587,
            'email_username' => 'mailer@example.test',
            'email_credentials' => ['password' => 'smtp-secret'],
            'email_encryption' => 'tls',
            'email_from_address' => 'no-reply@example.test',
            'email_from_name' => 'Arshida',
            'email_subject' => 'Verification code',
            'email_template' => 'Your code is {{ code }}',
        ])->assertCreated()
            ->assertJsonPath('gateway.channels.email', true)
            ->assertJsonPath('gateway.email.credentials_configured', true)
            ->assertJsonMissing(['smtp-secret']);

        $id = (string) $response->json('gateway.id');
        $stored = DB::table('identity_otp_gateways')->where('id', $id)->first();

        self::assertNotSame('smtp-secret', $stored->email_credentials_ciphertext);
        self::assertSame(
            ['password' => 'smtp-secret'],
            json_decode(Crypt::decryptString($stored->email_credentials_ciphertext), true),
        );
        self::assertSame('draft', $stored->status);
    }
}
