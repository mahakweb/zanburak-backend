<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

class PasswordResetLinkTest extends TestCase
{
    public function test_reset_link_requires_email_token_and_password(): void
    {
        $response = $this->postJson('/api/auth/password/reset-link', []);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['email', 'token', 'password']);
    }

    public function test_otp_reset_still_rejects_link_payload(): void
    {
        $response = $this->postJson('/api/auth/password/reset', [
            'email' => 'person@example.com',
            'token' => 'plain-token',
            'password' => 'Secret1!',
            'password_confirmation' => 'Secret1!',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['identifier', 'code']);
    }
}
