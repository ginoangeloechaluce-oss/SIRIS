<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_list_user_accounts(): void
    {
        $this->getJson('/api/admin/users')
            ->assertUnauthorized();
    }

    public function test_requester_cannot_manage_user_accounts(): void
    {
        $requester = $this->userWithRole('requester');

        $this->asUser($requester)
            ->getJson('/api/admin/users')
            ->assertForbidden();
    }

    public function test_inventory_custodian_cannot_manage_user_accounts(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $this->asUser($custodian)
            ->getJson('/api/admin/users')
            ->assertForbidden();
    }

    public function test_admin_can_list_and_filter_user_accounts(): void
    {
        $admin = $this->userWithRole('system_admin');
        $requester = $this->userWithRole('requester');

        $this->asUser($admin)
            ->getJson('/api/admin/users?role=requester&is_active=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $requester->id)
            ->assertJsonPath('data.0.role', 'requester')
            ->assertJsonPath('data.0.is_active', true)
            ->assertJsonMissingPath('data.0.password')
            ->assertJsonMissingPath('data.0.remember_token')
            ->assertJsonPath('meta.total', 1);
    }

    public function test_admin_can_create_account_with_role_and_hashed_password(): void
    {
        $admin = $this->userWithRole('system_admin');

        $payload = $this->validCreationPayload();

        // A client must not be able to create an inactive account directly.
        $payload['is_active'] = false;

        $response = $this->asUser($admin)
            ->postJson('/api/admin/users', $payload);

        $response
            ->assertCreated()
            ->assertJsonPath(
                'message',
                'User account created successfully.'
            )
            ->assertJsonPath('data.name', 'Test Requester')
            ->assertJsonPath('data.email', 'requester@example.test')
            ->assertJsonPath('data.role', 'requester')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token');

        $user = User::where(
            'email',
            'requester@example.test'
        )->firstOrFail();

        $this->assertSame('requester', $user->role);
        $this->assertTrue($user->is_active);
        $this->assertTrue(
            Hash::check('VeryStrongPassword123!', $user->password)
        );
    }

    public function test_create_rejects_duplicate_email(): void
    {
        $admin = $this->userWithRole('system_admin');
        $existingUser = $this->userWithRole('requester');

        $payload = $this->validCreationPayload();
        $payload['email'] = $existingUser->email;

        $this->asUser($admin)
            ->postJson('/api/admin/users', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_create_rejects_invalid_role_and_weak_or_unconfirmed_password(): void
    {
        $admin = $this->userWithRole('system_admin');

        $payload = $this->validCreationPayload();
        $payload['role'] = 'superuser';
        $payload['password'] = 'short';
        $payload['password_confirmation'] = 'different';

        $this->asUser($admin)
            ->postJson('/api/admin/users', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role', 'password']);
    }

    public function test_admin_can_update_profile_and_assign_role(): void
    {
        $admin = $this->userWithRole('system_admin');
        $user = $this->userWithRole('requester');

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$user->id}", [
                'name' => 'Updated Name',
                'email' => 'updated@example.test',
                'role' => 'inventory_custodian',
            ])
            ->assertOk()
            ->assertJsonPath(
                'message',
                'User account updated successfully.'
            )
            ->assertJsonPath('data.name', 'Updated Name')
            ->assertJsonPath('data.email', 'updated@example.test')
            ->assertJsonPath('data.role', 'inventory_custodian')
            ->assertJsonPath('data.is_active', true);

        $user->refresh();

        $this->assertSame('Updated Name', $user->name);
        $this->assertSame('updated@example.test', $user->email);
        $this->assertSame('inventory_custodian', $user->role);
    }

    public function test_update_rejects_duplicate_email(): void
    {
        $admin = $this->userWithRole('system_admin');
        $first = $this->userWithRole('requester');
        $second = $this->userWithRole('requester');

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$second->id}", [
                'email' => $first->email,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_update_rejects_empty_payload(): void
    {
        $admin = $this->userWithRole('system_admin');
        $user = $this->userWithRole('requester');

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$user->id}", [])
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'At least one editable field must be provided.'
            );
    }

    public function test_admin_cannot_remove_the_last_active_admin_role(): void
    {
        $admin = $this->userWithRole('system_admin');

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$admin->id}", [
                'role' => 'requester',
            ])
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'Cannot remove the last active System Administrator.'
            );

        $this->assertSame(
            'system_admin',
            $admin->refresh()->role
        );
    }

    public function test_admin_cannot_change_own_role_when_another_admin_exists(): void
    {
        $admin = $this->userWithRole('system_admin');
        $this->userWithRole('system_admin');

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$admin->id}", [
                'role' => 'requester',
            ])
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'You cannot change your own System Administrator role.'
            );

        $this->assertSame(
            'system_admin',
            $admin->refresh()->role
        );
    }

    public function test_admin_can_deactivate_and_reactivate_another_user(): void
    {
        $admin = $this->userWithRole('system_admin');
        $user = $this->userWithRole('requester');

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$user->id}/status", [
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath(
                'message',
                'User account deactivated successfully.'
            )
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse($user->refresh()->is_active);

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$user->id}/status", [
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath(
                'message',
                'User account activated successfully.'
            )
            ->assertJsonPath('data.is_active', true);

        $this->assertTrue($user->refresh()->is_active);
    }

    public function test_admin_cannot_deactivate_own_account_when_another_admin_exists(): void
    {
        $admin = $this->userWithRole('system_admin');
        $this->userWithRole('system_admin');

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$admin->id}/status", [
                'is_active' => false,
            ])
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'You cannot deactivate your own account.'
            );

        $this->assertTrue($admin->refresh()->is_active);
    }

    public function test_admin_cannot_deactivate_the_last_active_admin(): void
    {
        $admin = $this->userWithRole('system_admin');

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$admin->id}/status", [
                'is_active' => false,
            ])
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'Cannot deactivate the last active System Administrator.'
            );

        $this->assertTrue($admin->refresh()->is_active);
    }

    public function test_status_update_rejects_invalid_boolean(): void
    {
        $admin = $this->userWithRole('system_admin');
        $user = $this->userWithRole('requester');

        $this->asUser($admin)
            ->patchJson("/api/admin/users/{$user->id}/status", [
                'is_active' => 'maybe',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);
    }

    public function test_account_management_returns_not_found_for_missing_user(): void
    {
        $admin = $this->userWithRole('system_admin');

        $this->asUser($admin)
            ->patchJson('/api/admin/users/999999', [
                'name' => 'Missing User',
            ])
            ->assertNotFound();

        $this->asUser($admin)
            ->patchJson('/api/admin/users/999999/status', [
                'is_active' => false,
            ])
            ->assertNotFound();
    }

    private function validCreationPayload(): array
    {
        return [
            'name' => 'Test Requester',
            'email' => 'requester@example.test',
            'password' => 'VeryStrongPassword123!',
            'password_confirmation' => 'VeryStrongPassword123!',
            'role' => 'requester',
        ];
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();

        $user->forceFill([
            'role' => $role,
            'is_active' => true,
        ])->save();

        return $user->refresh();
    }

    private function asUser(User $user)
    {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080');
    }
}
