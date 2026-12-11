<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Tests\TestCase;

final class GuestHoneypotTest extends TestCase
{
    public function test_filled_honeypot_rejects_guest_login_before_authentication(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'human@example.test',
            'password' => 'not-a-real-password',
            'website_url' => 'https://spam.example.test',
        ])->assertUnprocessable()
            ->assertExactJson(['message' => 'Request rejected.']);
    }

    public function test_empty_or_absent_honeypot_does_not_block_humans(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'human@example.test',
            'password' => 'not-a-real-password',
            'website_url' => '',
        ])->assertUnprocessable()
            ->assertJsonMissing(['message' => 'Request rejected.']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'human@example.test',
            'password' => 'not-a-real-password',
        ])->assertUnprocessable()
            ->assertJsonMissing(['message' => 'Request rejected.']);
    }

    public function test_non_scalar_honeypot_payload_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'website_url' => ['bot' => 'payload'],
        ])->assertUnprocessable()
            ->assertExactJson(['message' => 'Request rejected.']);
    }
}
