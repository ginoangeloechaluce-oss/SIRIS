<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InactiveAccountAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_inactive_user_cannot_access_general_authenticated_api_routes(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'is_active' => false,
        ])->save();

        $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/catalog')
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'This account is inactive.'
            );

        $this->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/user')
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'This account is inactive.'
            );
    }

    public function test_inactive_custodian_cannot_access_custodian_api_routes(): void
    {
        $custodian = User::factory()->create();

        $custodian->forceFill([
            'role' => 'inventory_custodian',
            'is_active' => false,
        ])->save();

        $this->actingAs($custodian, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/inventory-items')
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'This account is inactive.'
            );
    }
}
