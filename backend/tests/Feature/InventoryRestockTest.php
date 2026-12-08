<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryRestockTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_restock_inventory(): void
    {
        $item = $this->createInventoryItem(
            'R001-C',
            'Bond Paper, A4',
            'Ream',
            10,
            true,
            100
        );

        $this->postJson(
            "/api/inventory-items/{$item->id}/restocks",
            [
                'quantity_received' => 5,
                'unit_cost' => 150,
            ]
        )->assertUnauthorized();

        $this->assertSame(
            10.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_requester_cannot_restock_inventory(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $item = $this->createInventoryItem(
            'R002-C',
            'Ballpen, Blue',
            'Piece',
            20,
            true,
            5
        );

        $response = $this->restockAs($requester, $item, [
            'quantity_received' => 10,
            'unit_cost' => 6,
        ]);

        $response->assertForbidden();

        $this->assertSame(
            20.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_restock_updates_quantity_average_cost_and_movement(): void
    {
        $custodian = $this->createCustodian();

        // Six reams remain from previous purchases at an average cost of 100.
        $item = $this->createInventoryItem(
            'R003-C',
            'Bond Paper, A4',
            'Ream',
            6,
            true,
            100
        );

        // Receive ten new reams at a purchase cost of 150 each.
        $response = $this->restockAs($custodian, $item, [
            'quantity_received' => 10,
            'unit_cost' => 150,
            'remarks' => 'Synthetic restock test',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath(
                'message',
                'Inventory restocked successfully.'
            )
            ->assertJsonPath(
                'data.inventory_item.stock_no',
                'R003-C'
            )
            ->assertJsonPath(
                'data.movement.movement_type',
                'restock'
            )
            ->assertJsonPath(
                'data.movement.remarks',
                'Synthetic restock test'
            );

        // New quantity: 6 + 10 = 16.
        $this->assertSame(
            16.0,
            (float) $item->fresh()->quantity_on_hand
        );

        // New average: ((6 × 100) + (10 × 150)) / 16 = 131.2500.
        $this->assertSame(
            131.25,
            (float) $item->fresh()->average_unit_cost
        );

        $this->assertDatabaseHas('inventory_movements', [
            'inventory_item_id' => $item->id,
            'performed_by_id' => $custodian->id,
            'movement_type' => 'restock',
            'quantity' => '10.00',
            'unit_cost' => '150.0000',
            'total_cost' => '1500.00',
            'remarks' => 'Synthetic restock test',
        ]);

        $movement = InventoryMovement::query()->firstOrFail();

        $this->assertNotNull($movement->occurred_at);
        $this->assertSame(
            $custodian->id,
            $movement->performed_by_id
        );

        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_restock_from_zero_stock_uses_new_purchase_cost(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'R004-C',
            'Folder, Long',
            'Piece',
            0,
            true,
            0
        );

        $this->restockAs($custodian, $item, [
            'quantity_received' => 5,
            'unit_cost' => 12.50,
        ])->assertCreated();

        $this->assertSame(
            5.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertSame(
            12.5,
            (float) $item->fresh()->average_unit_cost
        );

        $this->assertDatabaseHas('inventory_movements', [
            'inventory_item_id' => $item->id,
            'movement_type' => 'restock',
            'quantity' => '5.00',
            'unit_cost' => '12.5000',
            'total_cost' => '62.50',
        ]);
    }

    public function test_weighted_average_cost_is_rounded_to_four_decimal_places(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'R005-C',
            'Test Supply for Cost Rounding',
            'Piece',
            1,
            true,
            1.0000
        );

        $this->restockAs($custodian, $item, [
            'quantity_received' => 1,
            'unit_cost' => 1.0001,
        ])->assertCreated();

        // (1 × 1.0000 + 1 × 1.0001) / 2 = 1.00005.
        // Half-up rounding to four decimal places gives 1.0001.
        $this->assertSame(
            '1.0001',
            $item->fresh()->average_unit_cost
        );

        $this->assertSame(
            2.0,
            (float) $item->fresh()->quantity_on_hand
        );
    }

    public function test_zero_quantity_received_is_rejected(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'R006-C',
            'Envelope, Long',
            'Piece',
            10,
            true,
            2
        );

        $response = $this->restockAs($custodian, $item, [
            'quantity_received' => 0,
            'unit_cost' => 3,
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity_received']);

        $this->assertSame(
            10.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertSame(
            2.0,
            (float) $item->fresh()->average_unit_cost
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_negative_purchase_unit_cost_is_rejected(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'R007-C',
            'Test Supply',
            'Piece',
            10,
            true,
            5
        );

        $response = $this->restockAs($custodian, $item, [
            'quantity_received' => 5,
            'unit_cost' => -1,
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unit_cost']);

        $this->assertSame(
            10.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertSame(
            5.0,
            (float) $item->fresh()->average_unit_cost
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_inactive_inventory_item_cannot_be_restocked(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'R008-C',
            'Discontinued Supply',
            'Piece',
            5,
            false,
            8
        );

        $response = $this->restockAs($custodian, $item, [
            'quantity_received' => 10,
            'unit_cost' => 9,
        ]);

        $response
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'Inactive inventory items cannot be restocked.'
            );

        $this->assertSame(
            5.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertSame(
            8.0,
            (float) $item->fresh()->average_unit_cost
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_restock_rolls_back_when_movement_creation_fails(): void
    {
        $custodian = $this->createCustodian();
        $item = $this->createInventoryItem(
            'R009-C',
            'Rollback Test Supply',
            'Piece',
            10,
            true,
            5
        );

        $failOnce = true;

        InventoryMovement::creating(
            function (InventoryMovement $movement) use (&$failOnce, $item): void {
                if (
                    $failOnce
                    && (int) $movement->inventory_item_id === $item->id
                    && $movement->movement_type === 'restock'
                ) {
                    $failOnce = false;
                    throw new \RuntimeException('Simulated restock movement write failure.');
                }
            }
        );

        $response = null;
        $caughtException = null;

        try {
            $response = $this->restockAs($custodian, $item, [
                'quantity_received' => 5, 'unit_cost' => 10,
            ]);
        } catch (\Throwable $exception) {
            $caughtException = $exception;
        }

        $this->assertFalse(
            $failOnce,
            'The simulated movement-creation failure was not triggered.'
        );

        if ($caughtException !== null) {
            $this->assertSame(
                'Simulated restock movement write failure.',
                $caughtException->getMessage()
            );
        }

        if ($response !== null) {
            $response->assertServerError();
        }

        $this->assertSame(10.0, (float) $item->fresh()->quantity_on_hand);
        $this->assertSame(5.0, (float) $item->fresh()->average_unit_cost);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    private function restockAs(
        User $user,
        InventoryItem $item,
        array $payload
    ) {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->postJson(
                "/api/inventory-items/{$item->id}/restocks",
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
        string $unit,
        float $quantity,
        bool $active,
        float $averageUnitCost
    ): InventoryItem {
        $item = InventoryItem::create([
            'stock_no' => $stockNo,
            'name' => $name,
            'unit_of_measure' => $unit,
            'reorder_level' => 0,
            'is_active' => $active,
        ]);

        $item->forceFill([
            'quantity_on_hand' => number_format($quantity, 2, '.', ''),
            'average_unit_cost' => number_format(
                $averageUnitCost,
                4,
                '.',
                ''
            ),
        ])->save();

        return $item;
    }
}
