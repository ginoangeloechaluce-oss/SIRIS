<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryDisposalTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_dispose_inventory(): void
    {
        $item = $this->createInventoryItem(
            'D001-C',
            'Bond Paper, A4',
            'Ream',
            20,
            true,
            131.25
        );

        $this->postJson(
            "/api/inventory-items/{$item->id}/disposals",
            [
                'quantity_disposed' => 5,
                'remarks' => 'Damaged stock',
            ]
        )->assertUnauthorized();

        $this->assertSame(
            20.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_requester_cannot_dispose_inventory(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $item = $this->createInventoryItem(
            'D002-C',
            'Ballpen, Blue',
            'Piece',
            50,
            true,
            5
        );

        $response = $this->disposeAs($requester, $item, [
            'quantity_disposed' => 5,
            'remarks' => 'Damaged stock',
        ]);

        $response->assertForbidden();

        $this->assertSame(
            50.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_custodian_can_dispose_stock_and_record_its_value(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D003-C',
            'Bond Paper, A4',
            'Ream',
            20,
            true,
            131.25
        );

        $response = $this->disposeAs($custodian, $item, [
            'quantity_disposed' => 5,
            'remarks' => 'Five reams damaged by water.',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath(
                'message',
                'Inventory disposal recorded successfully.'
            )
            ->assertJsonPath(
                'data.inventory_item.quantity_on_hand',
                '15.00'
            )
            ->assertJsonPath(
                'data.movement.movement_type',
                'disposal'
            )
            ->assertJsonPath(
                'data.movement.remarks',
                'Five reams damaged by water.'
            );

        // Stock decreased from 20 to 15.
        $this->assertSame(
            15.0,
            (float) $item->fresh()->quantity_on_hand
        );

        // The weighted-average unit cost must remain unchanged.
        $this->assertSame(
            131.25,
            (float) $item->fresh()->average_unit_cost
        );

        // Five disposed reams × ₱131.25 = ₱656.25.
        $this->assertDatabaseHas('inventory_movements', [
            'inventory_item_id' => $item->id,
            'performed_by_id' => $custodian->id,
            'movement_type' => 'disposal',
            'quantity' => '5.00',
            'unit_cost' => '131.2500',
            'total_cost' => '656.25',
            'remarks' => 'Five reams damaged by water.',
        ]);

        $movement = InventoryMovement::query()->firstOrFail();

        $this->assertNotNull($movement->occurred_at);

        $this->assertSame(
            $custodian->id,
            $movement->performed_by_id
        );

        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_disposal_cannot_exceed_available_stock(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D004-C',
            'Folder, Long',
            'Piece',
            3,
            true,
            2
        );

        $response = $this->disposeAs($custodian, $item, [
            'quantity_disposed' => 5,
            'remarks' => 'Damaged stock',
        ]);

        $response
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'The disposal quantity exceeds the current stock. No inventory was changed.'
            );

        $this->assertSame(
            3.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertSame(
            2.0,
            (float) $item->fresh()->average_unit_cost
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_disposal_requires_remarks(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D005-C',
            'Envelope, Long',
            'Piece',
            10,
            true,
            3
        );

        $response = $this->disposeAs($custodian, $item, [
            'quantity_disposed' => 2,
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['remarks']);

        $this->assertSame(
            10.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_zero_disposal_quantity_is_rejected(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D006-C',
            'Folder, Manila',
            'Piece',
            10,
            true,
            4
        );

        $response = $this->disposeAs($custodian, $item, [
            'quantity_disposed' => 0,
            'remarks' => 'Testing zero quantity.',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity_disposed']);

        $this->assertSame(
            10.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_inactive_inventory_with_remaining_stock_can_be_disposed(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D007-C',
            'Discontinued Supply',
            'Piece',
            8,
            false,
            10
        );

        $response = $this->disposeAs($custodian, $item, [
            'quantity_disposed' => 3,
            'remarks' => 'Clearing obsolete inventory.',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath(
                'data.inventory_item.quantity_on_hand',
                '5.00'
            );

        $this->assertSame(
            5.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertFalse(
            $item->fresh()->is_active
        );

        $this->assertDatabaseHas('inventory_movements', [
            'inventory_item_id' => $item->id,
            'movement_type' => 'disposal',
            'quantity' => '3.00',
            'remarks' => 'Clearing obsolete inventory.',
        ]);
    }

    public function test_disposal_does_not_change_average_unit_cost(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D008-C',
            'Specialty Paper',
            'Ream',
            12.5,
            true,
            87.1234
        );

        $this->disposeAs($custodian, $item, [
            'quantity_disposed' => 2.5,
            'remarks' => 'Synthetic valuation test.',
        ])->assertCreated();

        // A disposal reduces quantity, not the recorded average unit cost.
        $this->assertSame(
            10.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertSame(
            '87.1234',
            $item->fresh()->average_unit_cost
        );

        // 2.5 × 87.1234 = 217.8085, rounded to ₱217.81.
        $this->assertDatabaseHas('inventory_movements', [
            'inventory_item_id' => $item->id,
            'movement_type' => 'disposal',
            'quantity' => '2.50',
            'unit_cost' => '87.1234',
            'total_cost' => '217.81',
        ]);
    }

    public function test_disposal_rolls_back_when_movement_creation_fails(): void
    {
        $custodian = $this->createCustodian();
        $item = $this->createInventoryItem(
            'D009-C',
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
                    && $movement->movement_type === 'disposal'
                ) {
                    $failOnce = false;
                    throw new \RuntimeException('Simulated disposal movement write failure.');
                }
            }
        );

        $response = null;
        $caughtException = null;

        try {
            $response = $this->disposeAs($custodian, $item, [
                'quantity_disposed' => 3, 'remarks' => 'Simulated rollback test.',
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
                'Simulated disposal movement write failure.',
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

    private function disposeAs(
        User $user,
        InventoryItem $item,
        array $payload
    ) {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->postJson(
                "/api/inventory-items/{$item->id}/disposals",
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
            'quantity_on_hand' => number_format(
                $quantity,
                2,
                '.',
                ''
            ),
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
