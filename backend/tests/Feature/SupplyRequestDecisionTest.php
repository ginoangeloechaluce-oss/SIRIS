<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\RequestStatusHistory;
use App\Models\SupplyRequest;
use App\Models\SupplyRequestItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplyRequestDecisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_process_a_supply_request(): void
    {
        $requester = User::factory()->create();

        $item = $this->createInventoryItem(
            'D001-C',
            'Bond Paper, A4',
            'Ream',
            20,
            true,
            4.00
        );

        $supplyRequest = $this->createPendingRequest($requester, [
            ['item' => $item, 'quantity' => 3],
        ]);

        $this->patchJson(
            "/api/requests/{$supplyRequest->id}/decision",
            ['decision' => 'release']
        )->assertUnauthorized();

        $this->assertSame(
            'pending',
            $supplyRequest->fresh()->status
        );

        $this->assertSame(
            20.0,
            (float) $item->fresh()->quantity_on_hand
        );
    }

    public function test_requester_cannot_process_a_supply_request(): void
    {
        $requester = User::factory()->create();

        $item = $this->createInventoryItem(
            'D002-C',
            'Ballpen, Blue',
            'Piece',
            50,
            true,
            1.50
        );

        $supplyRequest = $this->createPendingRequest($requester, [
            ['item' => $item, 'quantity' => 2],
        ]);

        $response = $this->decideAs($requester, $supplyRequest, [
            'decision' => 'release',
        ]);

        $response->assertForbidden();

        $this->assertSame(
            'pending',
            $supplyRequest->fresh()->status
        );

        $this->assertSame(
            50.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_custodian_can_release_request_and_record_stock_movements(): void
    {
        $requester = User::factory()->create();
        $custodian = $this->createCustodian();

        $paper = $this->createInventoryItem(
            'D003-C',
            'Bond Paper, A4',
            'Ream',
            20,
            true,
            4.00
        );

        $pen = $this->createInventoryItem(
            'D004-C',
            'Ballpen, Blue',
            'Piece',
            50,
            true,
            1.50
        );

        $supplyRequest = $this->createPendingRequest($requester, [
            ['item' => $paper, 'quantity' => 3],
            ['item' => $pen, 'quantity' => 2],
        ]);

        $response = $this->decideAs($custodian, $supplyRequest, [
            'decision' => 'release',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Supply request released successfully.'
            )
            ->assertJsonPath('data.status', 'released')
            ->assertJsonPath('data.items.0.stock_available', true)
            ->assertJsonPath('data.items.0.quantity_issued', 3)
            ->assertJsonPath('data.items.1.quantity_issued', 2);

        $this->assertSame(
            'released',
            $supplyRequest->fresh()->status
        );

        $this->assertSame(
            $custodian->id,
            $supplyRequest->fresh()->released_by_id
        );

        $this->assertNotNull(
            $supplyRequest->fresh()->released_at
        );

        // Verify that the correct stock quantities were deducted.
        $this->assertSame(
            17.0,
            (float) $paper->fresh()->quantity_on_hand
        );

        $this->assertSame(
            48.0,
            (float) $pen->fresh()->quantity_on_hand
        );

        // Each released item must have its own inventory movement.
        $movements = InventoryMovement::query()
            ->where('movement_type', 'release')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $movements);

        $this->assertSame(
            3.0,
            (float) $movements[0]->quantity
        );

        $this->assertSame(
            4.0,
            (float) $movements[0]->unit_cost
        );

        $this->assertSame(
            12.0,
            (float) $movements[0]->total_cost
        );

        $this->assertSame(
            $custodian->id,
            $movements[0]->performed_by_id
        );

        // The status history must record the custodian's decision.
        $history = RequestStatusHistory::query()
            ->where('supply_request_id', $supplyRequest->id)
            ->where('to_status', 'released')
            ->firstOrFail();

        $this->assertSame('pending', $history->from_status);
        $this->assertSame($custodian->id, $history->changed_by_id);

        $this->assertDatabaseCount(
            'request_status_histories',
            2
        );
    }

    public function test_release_rolls_back_when_movement_creation_fails(): void
    {
        $requester = User::factory()->create();
        $custodian = $this->createCustodian();

        $paper = $this->createInventoryItem(
            'D020-C',
            'Rollback Test Paper',
            'Ream',
            20,
            true,
            4.00
        );

        $pen = $this->createInventoryItem(
            'D021-C',
            'Rollback Test Pen',
            'Piece',
            50,
            true,
            1.50
        );

        $supplyRequest = $this->createPendingRequest($requester, [
            ['item' => $paper, 'quantity' => 3],
            ['item' => $pen, 'quantity' => 2],
        ]);

        $failOnce = true;

        InventoryMovement::creating(
            function (InventoryMovement $movement) use (
                &$failOnce,
                $pen
            ): void {
                if (
                    $failOnce
                    && $movement->movement_type === 'release'
                    && (int) $movement->inventory_item_id === $pen->id
                ) {
                    $failOnce = false;

                    throw new \RuntimeException(
                        'Simulated release movement write failure.'
                    );
                }
            }
        );

        $response = null;
        $caughtException = null;

        try {
            $response = $this->decideAs($custodian, $supplyRequest, [
                'decision' => 'release',
            ]);
        } catch (\Throwable $exception) {
            $caughtException = $exception;
        }

        $this->assertFalse(
            $failOnce,
            'The simulated release movement failure was not triggered.'
        );

        if ($caughtException !== null) {
            $this->assertSame(
                'Simulated release movement write failure.',
                $caughtException->getMessage()
            );
        }

        if ($response !== null) {
            $response->assertServerError();
        }

        // Both stock balances must remain unchanged.
        $this->assertSame(
            20.0,
            (float) $paper->fresh()->quantity_on_hand
        );

        $this->assertSame(
            50.0,
            (float) $pen->fresh()->quantity_on_hand
        );

        // The request must remain pending and unreleased.
        $freshRequest = $supplyRequest->fresh();

        $this->assertSame('pending', $freshRequest->status);
        $this->assertNull($freshRequest->released_by_id);
        $this->assertNull($freshRequest->released_at);

        // The first movement must also have been rolled back.
        $this->assertDatabaseCount('inventory_movements', 0);

        // Only the original submission history should remain.
        $this->assertDatabaseCount('request_status_histories', 1);

        // Request lines must not retain partial release updates.
        foreach ($supplyRequest->items as $requestItem) {
            $freshItem = $requestItem->fresh();

            $this->assertNull($freshItem->stock_available);
            $this->assertNull($freshItem->quantity_issued);
        }
    }

    public function test_insufficient_stock_prevents_the_entire_release(): void
    {
        $requester = User::factory()->create();
        $custodian = $this->createCustodian();

        // The first item has enough stock; the second does not.
        $paper = $this->createInventoryItem(
            'D005-C',
            'Bond Paper, A4',
            'Ream',
            10,
            true,
            4.00
        );

        $pen = $this->createInventoryItem(
            'D006-C',
            'Ballpen, Black',
            'Piece',
            1,
            true,
            1.50
        );

        $supplyRequest = $this->createPendingRequest($requester, [
            ['item' => $paper, 'quantity' => 2],
            ['item' => $pen, 'quantity' => 4],
        ]);

        $response = $this->decideAs($custodian, $supplyRequest, [
            'decision' => 'release',
        ]);

        $response
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'The request cannot be released because one or more items are unavailable or have insufficient stock. No inventory was changed.'
            )
            ->assertJsonPath(
                'errors.items.0.reason',
                'insufficient_stock'
            );

        // Even the item that had enough stock remains unchanged.
        $this->assertSame(
            10.0,
            (float) $paper->fresh()->quantity_on_hand
        );

        $this->assertSame(
            1.0,
            (float) $pen->fresh()->quantity_on_hand
        );

        $this->assertSame(
            'pending',
            $supplyRequest->fresh()->status
        );

        $this->assertDatabaseCount('inventory_movements', 0);

        // Only the initial submission history should exist.
        $this->assertDatabaseCount(
            'request_status_histories',
            1
        );
    }

    public function test_custodian_can_reject_request_without_deducting_stock(): void
    {
        $requester = User::factory()->create();
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D007-C',
            'Folder, Long',
            'Piece',
            20,
            true,
            2.00
        );

        $supplyRequest = $this->createPendingRequest($requester, [
            ['item' => $item, 'quantity' => 3],
        ]);

        $response = $this->decideAs($custodian, $supplyRequest, [
            'decision' => 'reject',
            'remarks' => 'The stated request is not approved.',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertSame(
            'rejected',
            $supplyRequest->fresh()->status
        );

        $this->assertNull($supplyRequest->fresh()->released_by_id);
        $this->assertNull($supplyRequest->fresh()->released_at);

        $this->assertSame(
            20.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);

        $this->assertDatabaseHas('request_status_histories', [
            'supply_request_id' => $supplyRequest->id,
            'from_status' => 'pending',
            'to_status' => 'rejected',
            'changed_by_id' => $custodian->id,
            'remarks' => 'The stated request is not approved.',
        ]);
    }

    public function test_custodian_can_return_request_for_revision_without_deducting_stock(): void
    {
        $requester = User::factory()->create();
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D008-C',
            'Envelope, Long',
            'Piece',
            30,
            true,
            1.00
        );

        $supplyRequest = $this->createPendingRequest($requester, [
            ['item' => $item, 'quantity' => 5],
        ]);

        $response = $this->decideAs($custodian, $supplyRequest, [
            'decision' => 'return_for_revision',
            'remarks' => 'Please clarify the quantity requested.',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath(
                'data.status',
                'returned_for_revision'
            );

        $this->assertSame(
            'returned_for_revision',
            $supplyRequest->fresh()->status
        );

        $this->assertSame(
            30.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);

        $this->assertDatabaseHas('request_status_histories', [
            'supply_request_id' => $supplyRequest->id,
            'from_status' => 'pending',
            'to_status' => 'returned_for_revision',
            'changed_by_id' => $custodian->id,
            'remarks' => 'Please clarify the quantity requested.',
        ]);
    }

    public function test_processed_request_cannot_be_released_twice(): void
    {
        $requester = User::factory()->create();
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D009-C',
            'Bond Paper, Legal',
            'Ream',
            10,
            true,
            5.00
        );

        $supplyRequest = $this->createPendingRequest($requester, [
            ['item' => $item, 'quantity' => 3],
        ]);

        $this->decideAs($custodian, $supplyRequest, [
            'decision' => 'release',
        ])->assertOk();

        $this->decideAs($custodian, $supplyRequest, [
            'decision' => 'release',
        ])->assertStatus(409);

        // The second attempt must not deduct stock again.
        $this->assertSame(
            7.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 1);

        $this->assertDatabaseCount(
            'request_status_histories',
            2
        );
    }

    public function test_rejection_requires_remarks(): void
    {
        $requester = User::factory()->create();
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'D010-C',
            'Folder, Legal',
            'Piece',
            15,
            true,
            2.00
        );

        $supplyRequest = $this->createPendingRequest($requester, [
            ['item' => $item, 'quantity' => 2],
        ]);

        $response = $this->decideAs($custodian, $supplyRequest, [
            'decision' => 'reject',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['remarks']);

        $this->assertSame(
            'pending',
            $supplyRequest->fresh()->status
        );

        $this->assertSame(
            15.0,
            (float) $item->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);

        $this->assertDatabaseCount(
            'request_status_histories',
            1
        );
    }

    private function decideAs(
        User $user,
        SupplyRequest $supplyRequest,
        array $payload
    ) {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->patchJson(
                "/api/requests/{$supplyRequest->id}/decision",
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
        float $unitCost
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
            'average_unit_cost' => $unitCost,
        ])->save();

        return $item;
    }

    /**
     * Create a pending request directly as test setup.
     *
     * The submission endpoint is tested separately in
     * SupplyRequestSubmissionTest.
     */
    private function createPendingRequest(
        User $requester,
        array $requestedItems
    ): SupplyRequest {
        $supplyRequest = new SupplyRequest();

        $supplyRequest->request_number = 'SIRIS-TEST-'
            . strtoupper(Str::random(12));

        $supplyRequest->requester()->associate($requester);
        $supplyRequest->purpose = 'For synthetic testing purposes.';
        $supplyRequest->status = 'pending';
        $supplyRequest->save();

        foreach ($requestedItems as $requestedItem) {
            /** @var InventoryItem $inventoryItem */
            $inventoryItem = $requestedItem['item'];

            $requestItem = new SupplyRequestItem();

            $requestItem->supplyRequest()->associate($supplyRequest);
            $requestItem->inventoryItem()->associate($inventoryItem);

            $requestItem->stock_no_snapshot = $inventoryItem->stock_no;
            $requestItem->item_description_snapshot = $inventoryItem->name;
            $requestItem->unit_of_measure_snapshot =
                $inventoryItem->unit_of_measure;

            $requestItem->quantity_requested =
                $requestedItem['quantity'];

            $requestItem->stock_available = null;
            $requestItem->quantity_issued = null;
            $requestItem->remarks = null;
            $requestItem->save();
        }

        $history = new RequestStatusHistory();

        $history->supplyRequest()->associate($supplyRequest);
        $history->from_status = null;
        $history->to_status = 'pending';
        $history->changedBy()->associate($requester);
        $history->remarks = 'Request submitted.';
        $history->changed_at = now();
        $history->save();

        return $supplyRequest->refresh();
    }
}
