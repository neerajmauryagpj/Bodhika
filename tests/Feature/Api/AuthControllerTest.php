<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_mobile_user_can_login_and_receive_role_context(): void
    {
        $role = Role::create(['name' => 'student', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'student@example.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $user->assignRole($role);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'student@example.test',
            'password' => 'password123',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.role', 'student')
            ->assertJsonStructure([
                'data' => [
                    'token',
                    'user' => ['id', 'name', 'email', 'role', 'school_id'],
                ],
            ]);
    }

    public function test_invalid_credentials_are_rejected(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'missing@example.test',
            'password' => 'password123',
        ])->assertUnprocessable();
    }

    public function test_inactive_user_cannot_login(): void
    {
        Role::create(['name' => 'parent', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'inactive@example.test',
            'password' => bcrypt('password123'),
            'status' => 'inactive',
        ]);
        $user->assignRole('parent');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'inactive@example.test',
            'password' => 'password123',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_super_admin_is_not_enabled_for_mobile_login(): void
    {
        Role::create(['name' => 'super-admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'super@example.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $user->assignRole('super-admin');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'super@example.test',
            'password' => 'password123',
        ])
            ->assertForbidden();
    }

    public function test_current_user_requires_sanctum_token(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_current_user_and_logout_work_with_token(): void
    {
        Role::create(['name' => 'teacher', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'school_id' => null,
            'status' => 'active',
        ]);
        $user->assignRole('teacher');
        Sanctum::actingAs($user, ['mobile:*']);

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.user.role', 'teacher');

        $this->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logout successful');
    }
}
