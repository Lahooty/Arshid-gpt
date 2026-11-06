<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Application\Account\CurrentAccount;

final class OtpGatewayController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $gateways = DB::table('identity_otp_gateways')
            ->where('tenant_id', $tenantId)
            ->orderBy('created_at')
            ->get();

        return response()->json([
            'gateways' => $gateways->map(fn (object $gateway): array => $this->present($gateway)),
        ]);
    }

    public function store(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $validated = $this->validateGateway($request, true);
        $this->assertChannelEnabled(
            (bool) $validated['sms_enabled'],
            (bool) $validated['voice_enabled'],
            (bool) ($validated['email_enabled'] ?? false),
        );
        $tenantId = $this->tenantId($request, $accounts);
        $id = (string) Str::uuid();
        $now = now();

        DB::table('identity_otp_gateways')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'name' => $validated['name'],
            'driver_key' => $validated['driver_key'],
            'protocol' => $validated['protocol'],
            'endpoint' => $validated['endpoint'] ?? null,
            'port' => $validated['port'] ?? null,
            'username' => $validated['username'] ?? null,
            'credentials_ciphertext' => $this->encryptCredentials($validated['credentials'] ?? null),
            'sender_id' => $validated['sender_id'] ?? null,
            'supported_country_codes' => json_encode(array_values(array_unique($validated['supported_country_codes'])), JSON_THROW_ON_ERROR),
            'sms_enabled' => $validated['sms_enabled'],
            'voice_enabled' => $validated['voice_enabled'],
            'sms_template' => $validated['sms_template'] ?? null,
            'voice_template' => $validated['voice_template'] ?? null,
            'email_enabled' => $validated['email_enabled'] ?? false,
            'email_driver' => $validated['email_driver'] ?? null,
            'email_host' => $validated['email_host'] ?? null,
            'email_port' => $validated['email_port'] ?? null,
            'email_username' => $validated['email_username'] ?? null,
            'email_credentials_ciphertext' => $this->encryptCredentials($validated['email_credentials'] ?? null),
            'email_encryption' => $validated['email_encryption'] ?? null,
            'email_from_address' => $validated['email_from_address'] ?? null,
            'email_from_name' => $validated['email_from_name'] ?? null,
            'email_subject' => $validated['email_subject'] ?? null,
            'email_template' => $validated['email_template'] ?? null,
            'status' => 'draft',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit($tenantId, $request, 'identity.otp_gateway.created', $id);

        return response()->json([
            'gateway' => $this->present(DB::table('identity_otp_gateways')->where('id', $id)->first()),
        ], 201);
    }

    public function update(Request $request, string $gatewayId, CurrentAccount $accounts): JsonResponse
    {
        $validated = $this->validateGateway($request, false);
        $tenantId = $this->tenantId($request, $accounts);
        $gateway = DB::table('identity_otp_gateways')
            ->where('tenant_id', $tenantId)
            ->where('id', $gatewayId)
            ->first();
        abort_if($gateway === null, 404);

        $smsEnabled = (bool) ($validated['sms_enabled'] ?? $gateway->sms_enabled);
        $voiceEnabled = (bool) ($validated['voice_enabled'] ?? $gateway->voice_enabled);
        $emailEnabled = (bool) ($validated['email_enabled'] ?? $gateway->email_enabled);
        $this->assertChannelEnabled($smsEnabled, $voiceEnabled, $emailEnabled);

        $updates = [
            'name' => $validated['name'] ?? $gateway->name,
            'driver_key' => $validated['driver_key'] ?? $gateway->driver_key,
            'protocol' => $validated['protocol'] ?? $gateway->protocol,
            'endpoint' => $validated['endpoint'] ?? $gateway->endpoint,
            'port' => $validated['port'] ?? $gateway->port,
            'username' => $validated['username'] ?? $gateway->username,
            'sender_id' => $validated['sender_id'] ?? $gateway->sender_id,
            'supported_country_codes' => isset($validated['supported_country_codes'])
                ? json_encode(array_values(array_unique($validated['supported_country_codes'])), JSON_THROW_ON_ERROR)
                : $gateway->supported_country_codes,
            'sms_enabled' => $smsEnabled,
            'voice_enabled' => $voiceEnabled,
            'sms_template' => $validated['sms_template'] ?? $gateway->sms_template,
            'voice_template' => $validated['voice_template'] ?? $gateway->voice_template,
            'email_enabled' => $emailEnabled,
            'email_driver' => $validated['email_driver'] ?? $gateway->email_driver,
            'email_host' => $validated['email_host'] ?? $gateway->email_host,
            'email_port' => $validated['email_port'] ?? $gateway->email_port,
            'email_username' => $validated['email_username'] ?? $gateway->email_username,
            'email_encryption' => $validated['email_encryption'] ?? $gateway->email_encryption,
            'email_from_address' => $validated['email_from_address'] ?? $gateway->email_from_address,
            'email_from_name' => $validated['email_from_name'] ?? $gateway->email_from_name,
            'email_subject' => $validated['email_subject'] ?? $gateway->email_subject,
            'email_template' => $validated['email_template'] ?? $gateway->email_template,
            'status' => 'draft',
            'last_tested_at' => null,
            'updated_at' => now(),
        ];
        if (array_key_exists('credentials', $validated)) {
            $updates['credentials_ciphertext'] = $this->encryptCredentials($validated['credentials']);
        }
        if (array_key_exists('email_credentials', $validated)) {
            $updates['email_credentials_ciphertext'] = $this->encryptCredentials($validated['email_credentials']);
        }

        DB::table('identity_otp_gateways')->where('id', $gatewayId)->update($updates);
        $this->audit($tenantId, $request, 'identity.otp_gateway.updated', $gatewayId);

        return response()->json([
            'gateway' => $this->present(DB::table('identity_otp_gateways')->where('id', $gatewayId)->first()),
        ]);
    }

    /** @return array<string, mixed> */
    private function validateGateway(Request $request, bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$presence, 'string', 'min:2', 'max:120'],
            'driver_key' => [$presence, 'string', 'regex:/^[a-z][a-z0-9_.-]{1,79}$/'],
            'protocol' => [$presence, 'in:rest,http,smpp'],
            'endpoint' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'port' => ['sometimes', 'nullable', 'integer', 'between:1,65535'],
            'username' => ['sometimes', 'nullable', 'string', 'max:190'],
            'credentials' => ['sometimes', 'array', 'max:30'],
            'credentials.*' => ['nullable', 'string', 'max:4096'],
            'sender_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'supported_country_codes' => [$presence, 'array', 'min:1', 'max:250'],
            'supported_country_codes.*' => ['required', 'string', 'regex:/^[A-Z]{2}$/'],
            'sms_enabled' => [$presence, 'boolean'],
            'voice_enabled' => [$presence, 'boolean'],
            'sms_template' => ['sometimes', 'nullable', 'string', 'max:160'],
            'voice_template' => ['sometimes', 'nullable', 'string', 'max:160'],
            'email_enabled' => ['sometimes', 'boolean'],
            'email_driver' => ['sometimes', 'nullable', 'in:smtp'],
            'email_host' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email_port' => ['sometimes', 'nullable', 'integer', 'between:1,65535'],
            'email_username' => ['sometimes', 'nullable', 'string', 'max:190'],
            'email_credentials' => ['sometimes', 'array', 'max:10'],
            'email_credentials.*' => ['nullable', 'string', 'max:4096'],
            'email_encryption' => ['sometimes', 'nullable', 'in:tls,ssl,starttls'],
            'email_from_address' => ['sometimes', 'nullable', 'email:rfc', 'max:190'],
            'email_from_name' => ['sometimes', 'nullable', 'string', 'max:190'],
            'email_subject' => ['sometimes', 'nullable', 'string', 'max:190'],
            'email_template' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ]);
    }

    private function assertChannelEnabled(bool $smsEnabled, bool $voiceEnabled, bool $emailEnabled): void
    {
        if (! $smsEnabled && ! $voiceEnabled && ! $emailEnabled) {
            throw ValidationException::withMessages([
                'channels' => ['At least one OTP delivery channel must be enabled.'],
            ]);
        }
    }

    /** @param array<string, string|null>|null $credentials */
    private function encryptCredentials(?array $credentials): ?string
    {
        if ($credentials === null || $credentials === []) {
            return null;
        }

        return Crypt::encryptString(json_encode($credentials, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function present(object $gateway): array
    {
        return [
            'id' => $gateway->id,
            'name' => $gateway->name,
            'driver_key' => $gateway->driver_key,
            'protocol' => $gateway->protocol,
            'endpoint' => $gateway->endpoint,
            'port' => $gateway->port,
            'username' => $gateway->username,
            'credentials_configured' => $gateway->credentials_ciphertext !== null,
            'sender_id' => $gateway->sender_id,
            'supported_country_codes' => json_decode((string) $gateway->supported_country_codes, true),
            'channels' => [
                'sms' => (bool) $gateway->sms_enabled,
                'voice' => (bool) $gateway->voice_enabled,
                'email' => (bool) $gateway->email_enabled,
            ],
            'sms_template' => $gateway->sms_template,
            'voice_template' => $gateway->voice_template,
            'email' => [
                'driver' => $gateway->email_driver,
                'host' => $gateway->email_host,
                'port' => $gateway->email_port,
                'username' => $gateway->email_username,
                'credentials_configured' => $gateway->email_credentials_ciphertext !== null,
                'encryption' => $gateway->email_encryption,
                'from_address' => $gateway->email_from_address,
                'from_name' => $gateway->email_from_name,
                'subject' => $gateway->email_subject,
                'template' => $gateway->email_template,
            ],
            'status' => $gateway->status,
            'last_tested_at' => $gateway->last_tested_at,
        ];
    }

    private function tenantId(Request $request, CurrentAccount $accounts): string
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return (string) $account->tenant_id;
    }

    private function audit(string $tenantId, Request $request, string $event, string $gatewayId): void
    {
        DB::table('identity_activity_logs')->insert([
            'tenant_id' => $tenantId,
            'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
            'target_user_id' => null,
            'event_key' => $event,
            'metadata' => json_encode(['gateway_id' => $gatewayId], JSON_THROW_ON_ERROR),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
            'created_at' => now(),
        ]);
    }
}
