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

class SupplyRequestRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_revise_a_supply_request(): void
    {
        $requester = $this->createRequester();
        $custodian = $this->createCustodian();
        $item = $this->createInventoryItem(
            'RV001-C',
            'Bond Paper, A4',
            'Ream',
            '20.00',
            true
        );

        $supplyRequest = $this->createRequest(
            $requester,
            $custodian,
            [['item' => $item, 'quantity' => '3.00']]
        );

        $this->patchJson(
            "/api/requests/{$supplyRequest->id}",
            $this->validRevisionPayload($item)
        )->assertUnauthorized();

        $this->assertSame(
            'returned_for_revision',
            $supplyRequest->fresh()->status
        );

        $this->assertDatabaseCount('request_status_histories', 2);
    }

    public function test_inventory_custodian_cannot_revise_a_supply_request(): void
    {
        $requester = $this->createRequester();
        $custodian = $this->createCustodian();
        $item = $this->createInventoryItem(
            'RV002-C',
            'Ballpen, Blue',
            'Piece',
            '50.00',
            true
        );

        $supplyRequest = $this->createRequest(
            $requester,
            $custodian,
            [['item' => $item, 'quantity' => '2.00']]
        );

        $this->reviseAs(
            $custodian,
            $supplyRequest,
            $this->validRevisionPayload($item)
        )->assertForbidden();

        $this->assertSame(
            'returned_for_revision',
            $supplyRequest->fresh()->status
        );

        $this->assertDatabaseCount('request_status_histories', 2);
    }

    public function test_requester_can_revise_and_resubmit_their_own_request(): void
    {
        $requester = $this->createRequester();
        $custodian = $this->createCustodian();

        $paper = $this->createInventoryItem(
            'RV003-C',
            'Bond Paper, A4',
            'Ream',
            '20.00',
            true
        );

        $oldPen = $this->createInventoryItem(
            'RV004-C',
            'Ballpen, Blue',
            'Piece',
            '50.00',
            true
        );

        $newFolder = $this->createInventoryItem(
            'RV005-C',
            'Folder, Long',
            'Piece',
            '30.00',
            true
        );

        $supplyRequest = $this->createRequest(
            $requester,
            $custodian,
            [
                [
                    'item' => $paper,
                    'quantity' => '3.00',
                    'remarks' => 'Original paper request.',
                ],
                [
                    'item' => $oldPen,
                    'quantity' => '2.00',
                    'remarks' => 'Original pen request.',
                ],
            ]
        );

        $originalRequestId = $supplyRequest->id;
        $originalRequestNumber = $supplyRequest->request_number;

        $originalPaperLineId = $supplyRequest->items()
            ->where('inventory_item_id', $paper->id)
            ->value('id');

        $response = $this->reviseAs(
            $requester,
            $supplyRequest,
            [
                'purpose' => 'Revised purpose: preparation of office documents',
                'items' => [
                    [
                        'inventory_item_id' => $paper->id,
                        'quantity_requested' => '5.00',
                        'remarks' => 'Updated paper quantity.',
                    ],
                    [
                        'inventory_item_id' => $newFolder->id,
                        'quantity_requested' => '4.00',
                        'remarks' => 'Added folders.',
                    ],
                ],
            ]
        );

        $response
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Supply request revised and resubmitted successfully.'
            )
            ->assertJsonPath('data.id', $originalRequestId)
            ->assertJsonPath('data.request_number', $originalRequestNumber)
            ->assertJsonPath(
                'data.purpose',
                'Revised purpose: preparation of office documents'
            )
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonCount(2, 'data.items');

        $this->assertDatabaseHas('supply_requests', [
            'id' => $originalRequestId,
            'requester_id' => $requester->id,
            'request_number' => $originalRequestNumber,
            'purpose' => 'Revised purpose: preparation of office documents',
            'status' => 'pending',
        ]);

        // The existing paper line is updated rather than duplicated.
        $this->assertDatabaseHas('supply_request_items', [
            'id' => $originalPaperLineId,
            'supply_request_id' => $originalRequestId,
            'inventory_item_id' => $paper->id,
            'quantity_requested' => '5.00',
            'remarks' => 'Updated paper quantity.',
        ]);

        // The newly selected folder is added to the same request.
        $this->assertDatabaseHas('supply_request_items', [
            'supply_request_id' => $originalRequestId,
            'inventory_item_id' => $newFolder->id,
            'quantity_requested' => '4.00',
            'remarks' => 'Added folders.',
        ]);

        // The omitted pen line is removed.
        $this->assertDatabaseMissing('supply_request_items', [
            'supply_request_id' => $originalRequestId,
            'inventory_item_id' => $oldPen->id,
        ]);

        $this->assertDatabaseCount('supply_request_items', 2);

        // Previous history remains, and resubmission adds a third event.
        $this->assertDatabaseCount('request_status_histories', 3);

        $this->assertDatabaseHas('request_status_histories', [
            'supply_request_id' => $originalRequestId,
            'from_status' => 'returned_for_revision',
            'to_status' => 'pending',
            'changed_by_id' => $requester->id,
            'remarks' => 'Request revised and resubmitted.',
        ]);

        // Revision must never deduct stock or create movement records.
        $this->assertSame(
            '20.00',
            $paper->fresh()->quantity_on_hand
        );

        $this->assertSame(
            '50.00',
            $oldPen->fresh()->quantity_on_hand
        );

        $this->assertSame(
            '30.00',
            $newFolder->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_requester_cannot_revise_another_users_request(): void
    {
        $originalRequester = $this->createRequester();
        $otherRequester = $this->createRequester();
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'RV006-C',
            'Envelope, Long',
            'Piece',
            '100.00',
            true
        );

        $supplyRequest = $this->createRequest(
            $originalRequester,
            $custodian,
            [['item' => $item, 'quantity' => '3.00']]
        );

        $response = $this->reviseAs(
            $otherRequester,
            $supplyRequest,
            $this->validRevisionPayload($item)
        );

        $response
            ->assertNotFound()
            ->assertJsonPath('message', 'Supply request not found.');

        $this->assertSame(
            'Original purpose',
            $supplyRequest->fresh()->purpose
        );

        $this->assertSame(
            'returned_for_revision',
            $supplyRequest->fresh()->status
        );

        $this->assertDatabaseCount('request_status_histories', 2);
    }

    public function test_request_that_is_not_returned_for_revision_cannot_be_revised(): void
    {
        $requester = $this->createRequester();
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'RV007-C',
            'Folder, Manila',
            'Piece',
            '20.00',
            true
        );

        $supplyRequest = $this->createRequest(
            $requester,
            $custodian,
            [['item' => $item, 'quantity' => '2.00']],
            'pending'
        );

        $this->reviseAs(
            $requester,
            $supplyRequest,
            $this->validRevisionPayload($item)
        )
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'Only requests returned for revision can be revised.'
            );

        $this->assertSame('pending', $supplyRequest->fresh()->status);

        $this->assertSame(
            'Original purpose',
            $supplyRequest->fresh()->purpose
        );

        $this->assertDatabaseCount('request_status_histories', 1);
    }

    public function test_invalid_revision_data_is_rejected_without_changes(): void
    {
        $requester = $this->createRequester();
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'RV008-C',
            'Ballpen, Black',
            'Piece',
            '25.00',
            true
        );

        $supplyRequest = $this->createRequest(
            $requester,
            $custodian,
            [['item' => $item, 'quantity' => '2.00']]
        );

        $this->reviseAs($requester, $supplyRequest, [
            'items' => [
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => '3.00',
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['purpose']);

        $this->reviseAs($requester, $supplyRequest, [
            'purpose' => 'Invalid zero quantity',
            'items' => [
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => '0.00',
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.quantity_requested',
            ]);

        $this->reviseAs($requester, $supplyRequest, [
            'purpose' => 'Duplicate item test',
            'items' => [
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => '3.00',
                ],
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => '4.00',
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.inventory_item_id',
            ]);

        $this->reviseAs($requester, $supplyRequest, [
            'purpose' => 'Empty item list',
            'items' => [],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $this->assertSame(
            'Original purpose',
            $supplyRequest->fresh()->purpose
        );

        $this->assertSame(
            'returned_for_revision',
            $supplyRequest->fresh()->status
        );

        $this->assertDatabaseCount('supply_request_items', 1);
        $this->assertDatabaseCount('request_status_histories', 2);
        $this->assertDatabaseCount('inventory_movements', 0);

        $this->assertSame(
            '25.00',
            $item->fresh()->quantity_on_hand
        );
    }

    public function test_inactive_or_nonexistent_inventory_item_cannot_be_added(): void
    {
        $requester = $this->createRequester();
        $custodian = $this->createCustodian();

        $existingItem = $this->createInventoryItem(
            'RV009-C',
            'Bond Paper, Legal',
            'Ream',
            '20.00',
            true
        );

        $inactiveItem = $this->createInventoryItem(
            'RV010-C',
            'Discontinued Supply',
            'Piece',
            '10.00',
            false
        );

        $supplyRequest = $this->createRequest(
            $requester,
            $custodian,
            [['item' => $existingItem, 'quantity' => '2.00']]
        );

        $this->reviseAs($requester, $supplyRequest, [
            'purpose' => 'Try to add an inactive item',
            'items' => [
                [
                    'inventory_item_id' => $inactiveItem->id,
                    'quantity_requested' => '1.00',
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.inventory_item_id',
            ]);

        $this->reviseAs($requester, $supplyRequest, [
            'purpose' => 'Try to add a nonexistent item',
            'items' => [
                [
                    'inventory_item_id' => 999999,
                    'quantity_requested' => '1.00',
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.inventory_item_id',
            ]);

        $this->assertSame(
            'Original purpose',
            $supplyRequest->fresh()->purpose
        );

        $this->assertSame(
            'returned_for_revision',
            $supplyRequest->fresh()->status
        );

        $this->assertDatabaseCount('supply_request_items', 1);
        $this->assertDatabaseCount('request_status_histories', 2);
        $this->assertDatabaseCount('inventory_movements', 0);

        $this->assertSame(
            '20.00',
            $existingItem->fresh()->quantity_on_hand
        );

        $this->assertSame(
            '10.00',
            $inactiveItem->fresh()->quantity_on_hand
        );
    }

    public function test_nonexistent_request_returns_not_found(): void
    {
        $requester = $this->createRequester();

        $item = $this->createInventoryItem(
            'RV011-C',
            'Synthetic Supply',
            'Piece',
            '5.00',
            true
        );

        $this->actingAs($requester, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->patchJson(
                '/api/requests/999999',
                $this->validRevisionPayload($item)
            )
            ->assertNotFound();
    }

    public function test_failed_status_history_write_rolls_back_entire_revision(): void
    {
        $requester = $this->createRequester();
        $custodian = $this->createCustodian();

        $paper = $this->createInventoryItem(
            'RV012-C',
            'Bond Paper, A4',
            'Ream',
            '20.00',
            true
        );

        $pen = $this->createInventoryItem(
            'RV013-C',
            'Ballpen, Blue',
            'Piece',
            '50.00',
            true
        );

        $folder = $this->createInventoryItem(
            'RV014-C',
            'Folder, Long',
            'Piece',
            '30.00',
            true
        );

        $supplyRequest = $this->createRequest(
            $requester,
            $custodian,
            [
                [
                    'item' => $paper,
                    'quantity' => '3.00',
                    'remarks' => 'Original paper request.',
                ],
                [
                    'item' => $pen,
                    'quantity' => '2.00',
                    'remarks' => 'Original pen request.',
                ],
            ]
        );

        $requestId = $supplyRequest->id;

        // Simulate a failure when the final resubmission history entry
        // is about to be created.
        $failOnce = true;

        RequestStatusHistory::creating(
            function (RequestStatusHistory $history) use (
                &$failOnce,
                $requestId
            ): void {
                if (
                    $failOnce
                    && (int) $history->supply_request_id === $requestId
                    && $history->from_status === 'returned_for_revision'
                    && $history->to_status === 'pending'
                ) {
                    $failOnce = false;

                    throw new \RuntimeException(
                        'Simulated status-history write failure.'
                    );
                }
            }
        );

        $response = null;

        try {
            $response = $this->reviseAs(
                $requester,
                $supplyRequest,
                [
                    'purpose' => 'This purpose should be rolled back.',
                    'items' => [
                        [
                            'inventory_item_id' => $paper->id,
                            'quantity_requested' => '8.00',
                            'remarks' => 'This change should be rolled back.',
                        ],
                        [
                            'inventory_item_id' => $folder->id,
                            'quantity_requested' => '4.00',
                            'remarks' => 'This new line should be rolled back.',
                        ],
                    ],
                ]
            );
        } catch (\Throwable $exception) {
            $this->assertSame(
                'Simulated status-history write failure.',
                $exception->getMessage()
            );
        }

        // Depending on the test exception handler, the failure may be
        // returned as an HTTP 500 response or thrown to the test.
        if ($response !== null) {
            $response->assertServerError();
        }

        // The request header must retain its original values.
        $this->assertDatabaseHas('supply_requests', [
            'id' => $requestId,
            'purpose' => 'Original purpose',
            'status' => 'returned_for_revision',
        ]);

        // The original paper line must have its original quantity.
        $this->assertDatabaseHas('supply_request_items', [
            'supply_request_id' => $requestId,
            'inventory_item_id' => $paper->id,
            'quantity_requested' => '3.00',
            'remarks' => 'Original paper request.',
        ]);

        // The omitted pen line must not have been deleted.
        $this->assertDatabaseHas('supply_request_items', [
            'supply_request_id' => $requestId,
            'inventory_item_id' => $pen->id,
            'quantity_requested' => '2.00',
            'remarks' => 'Original pen request.',
        ]);

        // The new folder line must not have been retained.
        $this->assertDatabaseMissing('supply_request_items', [
            'supply_request_id' => $requestId,
            'inventory_item_id' => $folder->id,
        ]);

        $this->assertDatabaseCount('supply_request_items', 2);

        // Only the two original status events must remain.
        $this->assertDatabaseCount('request_status_histories', 2);

        $this->assertSame(
            '20.00',
            $paper->fresh()->quantity_on_hand
        );

        $this->assertSame(
            '50.00',
            $pen->fresh()->quantity_on_hand
        );

        $this->assertSame(
            '30.00',
            $folder->fresh()->quantity_on_hand
        );

        $this->assertDatabaseCount('inventory_movements', 0);
    }

    private function reviseAs(
        User $user,
        SupplyRequest $supplyRequest,
        array $payload
    ) {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->patchJson(
                "/api/requests/{$supplyRequest->id}",
                $payload
            );
    }

    private function validRevisionPayload(InventoryItem $item): array
    {
        return [
            'purpose' => 'Revised office purpose',
            'items' => [
                [
                    'inventory_item_id' => $item->id,
                    'quantity_requested' => '3.00',
                    'remarks' => 'Updated request remarks.',
                ],
            ],
        ];
    }

    private function createRequester(): User
    {
        $requester = User::factory()->create();

        $requester->forceFill([
            'role' => 'requester',
        ])->save();

        return $requester->refresh();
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
        string $quantity,
        bool $active
    ): InventoryItem {
        $item = InventoryItem::create([
            'stock_no' => $stockNo,
            'name' => $name,
            'unit_of_measure' => $unit,
            'reorder_level' => '0.00',
            'is_active' => $active,
        ]);

        $item->forceFill([
            'quantity_on_hand' => $quantity,
            'average_unit_cost' => '0.0000',
        ])->save();

        return $item;
    }

    private function createRequest(
        User $requester,
        User $custodian,
        array $lines,
        string $status = 'returned_for_revision'
    ): SupplyRequest {
        $supplyRequest = new SupplyRequest();

        $supplyRequest->request_number =
            'SIRIS-TEST-' . strtoupper(Str::random(8));

        $supplyRequest->requester()->associate($requester);
        $supplyRequest->purpose = 'Original purpose';
        $supplyRequest->status = $status;
        $supplyRequest->save();

        foreach ($lines as $line) {
            /** @var InventoryItem $item */
            $item = $line['item'];

            $requestItem = new SupplyRequestItem();

            $requestItem->supplyRequest()->associate($supplyRequest);
            $requestItem->inventoryItem()->associate($item);
            $requestItem->quantity_requested = $line['quantity'];
            $requestItem->remarks = $line['remarks'] ?? null;
            $requestItem->stock_no_snapshot = $item->stock_no;
            $requestItem->item_description_snapshot = $item->name;
            $requestItem->unit_of_measure_snapshot =
                $item->unit_of_measure;
            $requestItem->save();
        }

        $this->recordHistory(
            $supplyRequest,
            null,
            'pending',
            $requester,
            'Request submitted.'
        );

        if ($status === 'returned_for_revision') {
            $this->recordHistory(
                $supplyRequest,
                'pending',
                'returned_for_revision',
                $custodian,
                'Please revise the request.'
            );
        }

        return $supplyRequest->fresh();
    }

    private function recordHistory(
        SupplyRequest $supplyRequest,
        ?string $fromStatus,
        string $toStatus,
        User $changedBy,
        string $remarks
    ): void {
        $history = new RequestStatusHistory();

        $history->supplyRequest()->associate($supplyRequest);
        $history->from_status = $fromStatus;
        $history->to_status = $toStatus;
        $history->changedBy()->associate($changedBy);
        $history->remarks = $remarks;
        $history->changed_at = now();
        $history->save();
    }
}
