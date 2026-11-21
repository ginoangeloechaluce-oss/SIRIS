<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RoleAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Temporary route used only by these automated tests.
        Route::middleware([
            'auth:sanctum',
            'role:inventory_custodian',
        ])->get('/test/custodian-only', function () {
            return response()->json([
                'message' => 'Custodian access granted.',
            ]);
        });
    }

    public function test_guest_cannot_access_custodian_only_route(): void
    {
        $this->getJson('/test/custodian-only')
            ->assertUnauthorized();
    }

    public function test_requester_is_forbidden_from_custodian_only_route(): void
    {
        $requester = User::factory()->create();

        // Reload database-assigned values, including the default role.
        $requester->refresh();

        $this->actingAs($requester, 'web');

        $this->getJson('/test/custodian-only')
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'You do not have permission to perform this action.'
            );
    }

    public function test_inventory_custodian_can_access_custodian_only_route(): void
    {
        $custodian = User::factory()->create();

        // Explicitly assign the role in this trusted test setup.
        $custodian->forceFill([
            'role' => 'inventory_custodian',
        ])->save();

        $custodian->refresh();

        $this->actingAs($custodian, 'web');

        $this->getJson('/test/custodian-only')
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Custodian access granted.'
            );
    }
}
