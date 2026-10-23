<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Support\LikeableMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LikeableAndCorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_likeable_map_rejects_arbitrary_classes(): void
    {
        $this->assertNull(LikeableMap::resolve('User'));
        $this->assertNull(LikeableMap::resolve('App\\Models\\User'));
        $this->assertNull(LikeableMap::resolve('../../etc/passwd'));
        $this->assertSame(\App\Models\Article::class, LikeableMap::resolve('Article'));
        $this->assertSame(\App\Models\Answer::class, LikeableMap::resolve('App\\Models\\Answer'));
    }

    public function test_toggle_like_rejects_user_type(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/toggleLike', [
                'likeable_type' => 'User',
                'likeable_id' => $user->id,
            ])
            ->assertStatus(400);
    }

    public function test_cors_does_not_reflect_unknown_origin(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/user');

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_cors_allows_https_production_origin(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'https://zanburak.ir',
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/user');

        $this->assertSame('https://zanburak.ir', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_http_zanburak_origin_is_rejected_in_production_pattern(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'http://zanburak.ir',
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/user');

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_security_headers_are_present(): void
    {
        $response = $this->getJson('/api/user');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_fortify_web_login_is_not_registered(): void
    {
        $this->get('/login')->assertNotFound();
    }

    public function test_auth_otp_is_rate_limited(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/send-otp', [
                'identifier' => 'rate-limit@example.com',
            ]);
        }

        $this->postJson('/api/auth/send-otp', [
            'identifier' => 'rate-limit@example.com',
        ])->assertStatus(429);
    }
}
