<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null']);
    }

    public function test_guest_cannot_access_admin_api(): void
    {
        $this->getJson('/api/admin/routes')->assertUnauthorized();
    }

    public function test_student_cannot_access_admin_api_or_toggle_superuser(): void
    {
        $student = User::factory()->create(['is_superuser' => false, 'is_staff' => false]);
        $target = User::factory()->create(['username' => 'targetuser']);

        $this->actingAs($student, 'sanctum')
            ->getJson('/api/admin/routes')
            ->assertForbidden();

        $this->actingAs($student, 'sanctum')
            ->postJson('/api/admin/user/'.$target->username.'/toggleSuperUser')
            ->assertForbidden();

        $this->assertFalse($target->fresh()->is_superuser);
    }

    public function test_staff_cannot_toggle_superuser(): void
    {
        $staff = User::factory()->create(['is_staff' => true, 'is_superuser' => false]);
        $target = User::factory()->create(['username' => 'stafftarget', 'is_superuser' => false]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/admin/user/'.$target->username.'/toggleSuperUser')
            ->assertForbidden();

        $this->assertFalse($target->fresh()->is_superuser);
    }

    public function test_superuser_can_toggle_another_user(): void
    {
        $admin = User::factory()->create(['is_superuser' => true, 'is_staff' => true]);
        $target = User::factory()->create(['username' => 'promoteme', 'is_superuser' => false]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/user/'.$target->username.'/toggleSuperUser')
            ->assertOk()
            ->assertJsonPath('is_superuser', true);

        $this->assertTrue($target->fresh()->is_superuser);
    }

    public function test_privileged_fields_are_not_mass_assignable(): void
    {
        $user = User::create([
            'first_name' => 'Mass',
            'last_name' => 'Assign',
            'email' => 'mass-assign@example.com',
            'username' => 'massassign'.uniqid(),
            'password' => bcrypt('password'),
            'is_superuser' => true,
            'is_staff' => true,
        ]);

        $this->assertFalse((bool) $user->fresh()->is_superuser);
        $this->assertFalse((bool) $user->fresh()->is_staff);
    }
}
