<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\SupplyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplyRequestSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_submit_a_supply_request(): void
    {
        $this->postJson('/api/requests', [])
            ->assertUnauthorized();

        $this->assertDatabaseCount('supply_requests', 0);
    }

    public function test_requester_can_submit_a_supply_request_without_deducting_stock(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $bondPaper = $this->createInventoryItem(
            'S001-C',
            'Bond Paper, A4',
            'Ream',
            20,
            true
        );

        $ballpen = $this->createInventoryItem(
            'S002-C',
            'Ballpen, Blue',
            'Piece',
            50,
            true
        );

        $response = $this->submitAs($requester, [
            'purpose' => 'For preparation of office documents',
            'items' => [
                [
                    'inventory_item_id' => $bondPaper->id,
                    'quantity_requested' => 3,
                    'remarks' => 'For the administrative unit',
                ],
                [
                    'inventory_item_id' => $ballpen->id,
                    'quantity_requested' => 2,
                    'remarks' => null,
                ],
            ],
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath(
                'message',
                'Supply request submitted successfully.'
            )
            ->assertJsonPath('data.purpose', 'For preparation of office documents')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.items.0.stock_no', 'S001-C')
            ->assertJsonPath('data.items.0.quantity_requested', 3)
            ->assertJsonPath('data.items.1.stock_no', 'S002-C')
            ->assertJsonPath('data.items.1.quantity_requested', 2);

        $requestId = $response->json('data.id');

        $this->assertDatabaseHas('supply_requests', [
            'id' => $requestId,
            'requester_id' => $requester->id,
            'purpose' => 'For preparation of office documents',
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('supply_request_items', 2);

        $this->assertDatabaseHas('supply_request_items', [
            'supply_request_id' => $requestId,
            'inventory_item_id' => $bondPaper->id,
            'stock_no_snapshot' => 'S001-C',
            'item_description_snapshot' => 'Bond Paper, A4',
            'unit_of_measure_snapshot' => 'Ream',
            'quantity_requested' => '3.00',
        ]);

        $this->assertDatabaseHas('request_status_histories', [
            'supply_request_id' => $requestId,
            'from_status' => null,
            'to_status' => 'pending',
            'changed_by_id' => $requester->id,
            'remarks' => 'Request submitted.',
        ]);

        // Submission records a request but does not issue supplies.
        $this->assertSame(
            20.0,
            (float) $bondPaper->fresh()->quantity_on_hand
        );

        $this->assertSame(
            50.0,
            (float) $ballpen->fresh()->quantity_on_hand
        );
    }

    public function test_inventory_custodian_cannot_submit_through_requester_endpoint(): void
    {
        $custodian = User::factory()->create();

        $custodian->forceFill([
            'role' => 'inventory_custodian',
        ])->save();

        $custodian->refresh();

        $response = $this->submitAs($custodian, [
            'purpose' => 'For office use',
            'items' => [
                [
                    'inventory_item_id' => 999,
                    'quantity_requested' => 1,
                ],
            ],
        ]);

        $response->assertForbidden();

        $this->assertDatabaseCount('supply_requests', 0);
    }

    public function test_request_with_zero_quantity_is_rejected(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $item = $this->createInventoryItem(
            'S003-C',
            'Envelope, Long',
            'Piece',
            100,
            true
        );

        $response = $this->submitAs($requester, [
            'purpose' => 'For office correspondence',
            'items' => [
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => 0,
                ],
            ],
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.quantity_requested',
            ]);

        $this->assertDatabaseCount('supply_requests', 0);
        $this->assertDatabaseCount('supply_request_items', 0);
        $this->assertDatabaseCount('request_status_histories', 0);
    }

    public function test_inactive_supply_cannot_be_requested(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $item = $this->createInventoryItem(
            'S004-C',
            'Discontinued Supply',
            'Piece',
            10,
            false
        );

        $response = $this->submitAs($requester, [
            'purpose' => 'For office use',
            'items' => [
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => 1,
                ],
            ],
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.inventory_item_id',
            ]);

        $this->assertDatabaseCount('supply_requests', 0);
        $this->assertDatabaseCount('supply_request_items', 0);
    }

    public function test_purpose_is_required(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $item = $this->createInventoryItem(
            'S005-C',
            'Folder, Manila',
            'Piece',
            20,
            true
        );

        $response = $this->submitAs($requester, [
            'items' => [
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => 1,
                ],
            ],
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['purpose']);

        $this->assertDatabaseCount('supply_requests', 0);
    }

    public function test_request_must_contain_at_least_one_item(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $response = $this->submitAs($requester, [
            'purpose' => 'For office documents',
            'items' => [],
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $this->assertDatabaseCount('supply_requests', 0);
        $this->assertDatabaseCount('supply_request_items', 0);
    }

    public function test_duplicate_inventory_items_are_rejected(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $item = $this->createInventoryItem(
            'S006-C',
            'Ballpen, Black',
            'Piece',
            20,
            true
        );

        $response = $this->submitAs($requester, [
            'purpose' => 'For office documents',
            'items' => [
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => 2,
                ],
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => 3,
                ],
            ],
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.inventory_item_id',
            ]);

        $this->assertDatabaseCount('supply_requests', 0);
        $this->assertDatabaseCount('supply_request_items', 0);
    }

    public function test_client_cannot_choose_requester_or_initial_status(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $otherUser = User::factory()->create();
        $otherUser->refresh();

        $item = $this->createInventoryItem(
            'S007-C',
            'Envelope, Long',
            'Piece',
            20,
            true
        );

        $response = $this->submitAs($requester, [
            'requester_id' => $otherUser->id,
            'status' => 'released',
            'released_by_id' => $otherUser->id,

            'purpose' => 'For office correspondence',
            'items' => [
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => 2,
                ],
            ],
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $requestId = $response->json('data.id');

        $this->assertDatabaseHas('supply_requests', [
            'id' => $requestId,
            'requester_id' => $requester->id,
            'status' => 'pending',
            'released_by_id' => null,
            'released_at' => null,
        ]);
    }

    private function submitAs(User $user, array $payload)
    {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->postJson('/api/requests', $payload);
    }

    private function createInventoryItem(
        string $stockNo,
        string $name,
        string $unit,
        float $quantity,
        bool $active
    ): InventoryItem {
        $item = InventoryItem::create([
            'stock_no' => $stockNo,
            'name' => $name,
            'unit_of_measure' => $unit,
            'reorder_level' => 0,
            'is_active' => $active,
        ]);

        $item->forceFill([
            'quantity_on_hand' => $quantity,
            'average_unit_cost' => 0,
        ])->save();

        return $item;
    }
}
