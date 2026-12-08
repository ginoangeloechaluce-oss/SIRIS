<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryItemStatusHistory;
use App\Models\InventoryMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryItemDeactivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_deactivate_inventory_item(): void
    {
        $item = $this->createInventoryItem(
            'DA001-C',
            'Synthetic Bond Paper',
            '25.50',
            '87.1234',
            true
        );

        $this->deleteJson(
            "/api/inventory-items/{$item->id}"
        )->assertUnauthorized();

        $this->assertTrue($item->fresh()->is_active);

        $this->assertDatabaseCount(
            'inventory_item_status_histories',
            0
        );
    }

    public function test_requester_cannot_deactivate_inventory_item(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $item = $this->createInventoryItem(
            'DA002-C',
            'Synthetic Ballpen',
            '50.00',
            '5.0000',
            true
        );

        $this->deactivateAs($requester, $item)
            ->assertForbidden();

        $this->assertTrue($item->fresh()->is_active);

        $this->assertDatabaseCount(
            'inventory_item_status_histories',
            0
        );
    }

    public function test_custodian_can_deactivate_item_without_changing_stock_or_cost(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'DA003-C',
            'Synthetic Specialty Paper',
            '25.50',
            '87.1234',
            true
        );

        // Create an existing movement to prove that deactivation does
        // not add, remove, or alter records in the stock movement ledger.
        $existingMovement = new InventoryMovement();

        $existingMovement->inventoryItem()->associate($item);
        $existingMovement->performedBy()->associate($custodian);

        $existingMovement->movement_type = 'restock';
        $existingMovement->quantity = '5.00';
        $existingMovement->unit_cost = '87.1234';
        $existingMovement->total_cost = '435.62';
        $existingMovement->occurred_at = now();
        $existingMovement->remarks = 'Synthetic opening receipt.';
        $existingMovement->save();

        $movementId = $existingMovement->id;

        $response = $this->deactivateAs(
            $custodian,
            $item,
            ['remarks' => 'Discontinued by supplier.']
        );

        $response
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Inventory item deactivated successfully.'
            )
            ->assertJsonPath(
                'data.inventory_item.id',
                $item->id
            )
            ->assertJsonPath(
                'data.inventory_item.is_active',
                false
            )
            ->assertJsonPath(
                'data.inventory_item.quantity_on_hand',
                '25.50'
            )
            ->assertJsonPath(
                'data.inventory_item.average_unit_cost',
                '87.1234'
            )
            ->assertJsonPath(
                'data.status_history.from_status',
                'active'
            )
            ->assertJsonPath(
                'data.status_history.to_status',
                'inactive'
            )
            ->assertJsonPath(
                'data.status_history.remarks',
                'Discontinued by supplier.'
            )
            ->assertJsonPath(
                'data.status_history.changed_by_id',
                $custodian->id
            );

        // The item remains in the database with its stock and costing intact.
        $this->assertDatabaseHas('inventory_items', [
            'id' => $item->id,
            'is_active' => false,
            'quantity_on_hand' => '25.50',
            'average_unit_cost' => '87.1234',
        ]);

        // The administrative change is preserved in a separate history table.
        $this->assertDatabaseHas('inventory_item_status_histories', [
            'inventory_item_id' => $item->id,
            'changed_by_id' => $custodian->id,
            'from_status' => 'active',
            'to_status' => 'inactive',
            'remarks' => 'Discontinued by supplier.',
        ]);

        $history = InventoryItemStatusHistory::query()
            ->where('inventory_item_id', $item->id)
            ->firstOrFail();

        $this->assertNotNull($history->changed_at);

        // No new stock movements are created and the existing one remains.
        $this->assertDatabaseCount('inventory_movements', 1);

        $this->assertDatabaseHas('inventory_movements', [
            'id' => $movementId,
            'inventory_item_id' => $item->id,
            'movement_type' => 'restock',
            'quantity' => '5.00',
            'unit_cost' => '87.1234',
            'total_cost' => '435.62',
        ]);

        $this->assertSame(
            1,
            InventoryItemStatusHistory::query()
                ->where('inventory_item_id', $item->id)
                ->count()
        );
    }

    public function test_repeated_deactivation_does_not_create_duplicate_history(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'DA004-C',
            'Synthetic Discontinued Folder',
            '10.00',
            '3.2500',
            true
        );

        $this->deactivateAs($custodian, $item)
            ->assertOk();

        $this->deactivateAs($custodian, $item)
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'Inventory item is already inactive.'
            );

        $this->assertFalse($item->fresh()->is_active);

        // The first successful change is recorded exactly once.
        $this->assertDatabaseCount(
            'inventory_item_status_histories',
            1
        );

        $this->assertDatabaseHas('inventory_item_status_histories', [
            'inventory_item_id' => $item->id,
            'changed_by_id' => $custodian->id,
            'from_status' => 'active',
            'to_status' => 'inactive',
        ]);
    }

    public function test_nonexistent_inventory_item_returns_not_found(): void
    {
        $custodian = $this->createCustodian();

        $this->actingAs($custodian, 'web')
            ->deleteJson('/api/inventory-items/999999')
            ->assertNotFound();

        $this->assertDatabaseCount(
            'inventory_item_status_histories',
            0
        );
    }

    public function test_invalid_deactivation_remarks_are_rejected(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'DA006-C',
            'Synthetic Envelope',
            '100.00',
            '1.5000',
            true
        );

        $this->deactivateAs($custodian, $item, [
            'remarks' => str_repeat('x', 2001),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['remarks']);

        $this->assertTrue($item->fresh()->is_active);

        $this->assertDatabaseCount(
            'inventory_item_status_histories',
            0
        );
    }

    public function test_guest_cannot_activate_inventory_item(): void
    {
        $item = $this->createInventoryItem(
            'AC001-C',
            'Synthetic Bond Paper',
            '25.50',
            '87.1234',
            false
        );

        $this->postJson(
            "/api/inventory-items/{$item->id}/activate"
        )->assertUnauthorized();

        $this->assertFalse($item->fresh()->is_active);
        $this->assertDatabaseCount('inventory_item_status_histories', 0);
    }

    public function test_requester_cannot_activate_inventory_item(): void
    {
        $requester = User::factory()->create();

        $item = $this->createInventoryItem(
            'AC002-C',
            'Synthetic Ballpen',
            '50.00',
            '5.0000',
            false
        );

        $this->activateAs($requester, $item)->assertForbidden();

        $this->assertFalse($item->fresh()->is_active);
        $this->assertDatabaseCount('inventory_item_status_histories', 0);
    }

    public function test_custodian_can_activate_item_without_changing_stock_or_cost(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'AC003-C',
            'Synthetic Specialty Paper',
            '25.50',
            '87.1234',
            false
        );

        $response = $this->activateAs(
            $custodian,
            $item,
            ['remarks' => 'Returned to the active supply catalog.']
        );

        $response
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Inventory item activated successfully.'
            )
            ->assertJsonPath('data.inventory_item.id', $item->id)
            ->assertJsonPath('data.inventory_item.is_active', true)
            ->assertJsonPath('data.inventory_item.quantity_on_hand', '25.50')
            ->assertJsonPath('data.inventory_item.average_unit_cost', '87.1234')
            ->assertJsonPath('data.status_history.from_status', 'inactive')
            ->assertJsonPath('data.status_history.to_status', 'active')
            ->assertJsonPath('data.status_history.changed_by_id', $custodian->id)
            ->assertJsonPath(
                'data.status_history.remarks',
                'Returned to the active supply catalog.'
            );

        $this->assertTrue($item->fresh()->is_active);

        $this->assertDatabaseHas('inventory_items', [
            'id' => $item->id,
            'is_active' => true,
            'quantity_on_hand' => '25.50',
            'average_unit_cost' => '87.1234',
        ]);

        $this->assertDatabaseHas('inventory_item_status_histories', [
            'inventory_item_id' => $item->id,
            'changed_by_id' => $custodian->id,
            'from_status' => 'inactive',
            'to_status' => 'active',
            'remarks' => 'Returned to the active supply catalog.',
        ]);

        $this->assertDatabaseCount('inventory_item_status_histories', 1);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_repeated_activation_does_not_create_duplicate_history(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'AC004-C',
            'Synthetic Folder',
            '10.00',
            '12.5000',
            false
        );

        $this->activateAs($custodian, $item)->assertOk();

        $this->activateAs($custodian, $item)
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'Inventory item is already active.'
            );

        $this->assertTrue($item->fresh()->is_active);
        $this->assertDatabaseCount('inventory_item_status_histories', 1);

        $this->assertDatabaseHas('inventory_item_status_histories', [
            'inventory_item_id' => $item->id,
            'changed_by_id' => $custodian->id,
            'from_status' => 'inactive',
            'to_status' => 'active',
        ]);
    }

    public function test_nonexistent_inventory_item_activation_returns_not_found(): void
    {
        $custodian = $this->createCustodian();

        $this->activateAs($custodian, new InventoryItem())
            ->assertNotFound();

        $this->assertDatabaseCount('inventory_item_status_histories', 0);
    }

    public function test_invalid_activation_remarks_are_rejected(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'AC005-C',
            'Synthetic Envelope',
            '100.00',
            '1.5000',
            false
        );

        $this->activateAs($custodian, $item, [
            'remarks' => str_repeat('x', 2001),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['remarks']);

        $this->assertFalse($item->fresh()->is_active);
        $this->assertDatabaseCount('inventory_item_status_histories', 0);
    }

    private function activateAs(
        User $user,
        InventoryItem $item,
        array $payload = []
    ) {
        return $this->actingAs($user, 'web')
            ->postJson(
                "/api/inventory-items/{$item->id}/activate",
                $payload
            );
    }

    private function deactivateAs(
        User $user,
        InventoryItem $item,
        array $payload = []
    ) {
        return $this->actingAs($user, 'web')
            ->deleteJson(
                "/api/inventory-items/{$item->id}",
                $payload
            );
    }

    private function createCustodian(): User
    {
        $custodian = User::factory()->create();

        $custodian->forceFill([
            'role' => 'inventory_custodian',
        ])->save();

        return $custodian->refresh();
    }

    private function createInventoryItem(
        string $stockNo,
        string $name,
        string $quantity,
        string $averageUnitCost,
        bool $active
    ): InventoryItem {
        $item = InventoryItem::create([
            'stock_no' => $stockNo,
            'name' => $name,
            'unit_of_measure' => 'Piece',
            'reorder_level' => '0.00',
            'is_active' => $active,
        ]);

        // Assign protected inventory fields explicitly.
        $item->forceFill([
            'quantity_on_hand' => $quantity,
            'average_unit_cost' => $averageUnitCost,
        ])->save();

        return $item;
    }
}
