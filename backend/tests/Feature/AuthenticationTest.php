<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_log_in_with_valid_credentials(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('message', 'Login successful.')
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonPath('user.role', 'requester');

        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_inactive_user_cannot_log_in_with_valid_credentials(): void
    {
    $user = User::factory()->create();

    $user->forceFill([
        'is_active' => false,
    ])->save();

    $response = $this->postJson('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response
        ->assertUnauthorized()
        ->assertJsonPath(
            'message',
            'The provided email or password is incorrect.'
        );

    $this->assertGuest('web');
    }

    public function test_login_rejects_an_incorrect_password(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'definitely-wrong-password',
        ]);

        $response
            ->assertUnauthorized()
            ->assertJsonPath(
                'message',
                'The provided email or password is incorrect.'
            );

        $this->assertGuest('web');
    }

    public function test_authenticated_user_can_log_out(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'web');

        $response = $this->postJson('/logout');

        $response
            ->assertOk()
            ->assertJsonPath('message', 'Logout successful.');

        $this->assertGuest('web');
    }

    public function test_guest_cannot_access_current_user_api(): void
    {
        $this->getJson('/api/user')
            ->assertUnauthorized();
    }

   public function test_authenticated_user_can_access_current_user_api(): void
{
    $user = User::factory()->create();

    // Reload the user, including database-assigned default values.
    $user->refresh();

    $this->actingAs($user, 'web');

    $this->withHeader('Origin', 'http://localhost:8080')
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('id', $user->id)
        ->assertJsonPath('email', $user->email)
        ->assertJsonPath('role', 'requester');
}
}
