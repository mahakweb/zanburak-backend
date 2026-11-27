<?php

namespace Tests\Feature\Panel;

use App\Models\User;
use App\Models\UserLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LoginStatisticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_access_tokens_with_sanctum_token(): void
    {
        $user = User::factory()->create();
        $tokenResult = $user->createToken('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0');
        $token = $tokenResult->accessToken;
        $token->ip = '8.8.8.8';
        $token->login_type = 'password';
        $token->save();

        $response = $this->withHeader('Authorization', 'Bearer ' . $tokenResult->plainTextToken)
            ->postJson('/api/panel/access-tokens');

        $response->assertOk()
            ->assertJsonStructure([
                'message',
                'current_token' => ['id', 'name', 'ip', 'ipInfo'],
                'access_tokens' => [
                    ['id', 'name', 'ip', 'ipInfo'],
                ],
            ]);
    }

    public function test_access_tokens_with_session_auth_lists_other_web_sessions(): void
    {
        $user = User::factory()->create();

        UserLogin::create([
            'user_id' => $user->id,
            'device' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0',
            'ip_address' => '127.0.0.1',
            'token_id' => null,
            'login_type' => 'session',
            'logged_in_at' => now()->subHours(10),
        ]);

        DB::table('sessions')->insert([
            'id' => 'other-web-session-123',
            'user_id' => $user->id,
            'ip_address' => '8.8.8.8',
            'user_agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Safari/604.1',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
            'created_at' => now(),
        ]);

        $response = $this->actingAs($user, 'web')
            ->postJson('/api/panel/access-tokens');

        $response->assertOk()
            ->assertJsonPath('access_tokens.0.id', 'session:other-web-session-123')
            ->assertJsonStructure([
                'message',
                'current_token' => ['id', 'name', 'ip', 'ipInfo'],
                'access_tokens' => [
                    ['id', 'name', 'ip', 'ipInfo' => ['countryName', 'countryCode', 'cityName', 'regionName']],
                ],
            ]);
    }

    public function test_access_tokens_with_null_and_ipv6_ip(): void
    {
        $user = User::factory()->create();
        $tokenResult = $user->createToken('TestDevice');
        $token = $tokenResult->accessToken;
        $token->ip = null;
        $token->save();

        $tokenResult2 = $user->createToken('TestDevice2');
        $token2 = $tokenResult2->accessToken;
        $token2->ip = '::1';
        $token2->save();

        $response = $this->actingAs($user, 'web')
            ->postJson('/api/panel/access-tokens');

        $response->assertOk();
    }

    public function test_terminate_session_handles_tokens_web_sessions_and_invalid_ids(): void
    {
        $user = User::factory()->create();
        $oldTokenResult = $user->createToken('OldDevice');
        $oldToken = $oldTokenResult->accessToken;
        $oldToken->ip = '8.8.8.8';
        $oldToken->created_at = now()->subHours(10);
        $oldToken->save();

        $otherToken = $user->createToken('OtherDevice')->accessToken;
        $otherToken->ip = '1.1.1.1';
        $otherToken->created_at = now()->subHours(1);
        $otherToken->save();

        DB::table('sessions')->insert([
            'id' => 'web-session-456',
            'user_id' => $user->id,
            'ip_address' => '1.1.1.1',
            'user_agent' => 'Firefox/120.0',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
            'created_at' => now(),
        ]);

        // Invalid non-numeric ID should return 404, never 500
        $this->withHeader('Authorization', 'Bearer ' . $oldTokenResult->plainTextToken)
            ->postJson('/api/panel/access-tokens/terminate', ['id' => 'not-a-valid-id'])
            ->assertStatus(404);

        // Terminate another Sanctum token
        $this->withHeader('Authorization', 'Bearer ' . $oldTokenResult->plainTextToken)
            ->postJson('/api/panel/access-tokens/terminate', ['id' => $otherToken->id])
            ->assertOk()
            ->assertJsonStructure([
                'message',
                'access_tokens' => [
                    ['id', 'name', 'ip', 'ipInfo'],
                ],
            ]);

        // Terminate a web session
        $this->withHeader('Authorization', 'Bearer ' . $oldTokenResult->plainTextToken)
            ->postJson('/api/panel/access-tokens/terminate', ['id' => 'session:web-session-456'])
            ->assertOk()
            ->assertJsonStructure([
                'message',
                'access_tokens' => [
                    ['id', 'name', 'ip', 'ipInfo'],
                ],
            ]);

        $this->assertDatabaseMissing('sessions', ['id' => 'web-session-456']);

        // Terminate all remaining other sessions/tokens
        $otherToken2 = $user->createToken('OtherDevice2')->accessToken;
        $otherToken2->ip = '1.1.1.1';
        $otherToken2->save();

        $this->withHeader('Authorization', 'Bearer ' . $oldTokenResult->plainTextToken)
            ->postJson('/api/panel/access-tokens/terminateAll')
            ->assertOk()
            ->assertJsonStructure([
                'message',
                'access_tokens' => [
                    ['id', 'name', 'ip', 'ipInfo'],
                ],
            ]);
    }
}
