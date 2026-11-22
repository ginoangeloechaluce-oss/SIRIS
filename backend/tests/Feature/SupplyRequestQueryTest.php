<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\RequestStatusHistory;
use App\Models\SupplyRequest;
use App\Models\SupplyRequestItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplyRequestQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_view_request_history(): void
    {
        $this->getJson('/api/requests/mine')
            ->assertUnauthorized();
    }

    public function test_requester_only_sees_their_own_requests(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $otherRequester = User::factory()->create();
        $otherRequester->refresh();

        $item = $this->createInventoryItem();

        $ownRequest = $this->createRequest(
            $requester,
            'OWN001',
            $item
        );

        $this->createRequest(
            $otherRequester,
            'OTHER001',
            $item
        );

        $response = $this->requestHistoryAs($requester);

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.request_number',
                $ownRequest->request_number
            )
            ->assertJsonPath(
                'data.0.status',
                'pending'
            )
            ->assertJsonCount(1, 'data.0.items')
            ->assertJsonPath(
                'data.0.items.0.stock_no',
                'Q001-C'
            )
            ->assertJsonCount(1, 'data.0.status_history')
            ->assertJsonPath(
                'data.0.status_history.0.to_status',
                'pending'
            )
            ->assertJsonPath('meta.total', 1);

        // Confirm the other Requester's reference number is not disclosed.
        $this->assertStringNotContainsString(
            'OTHER001',
            $response->getContent()
        );
    }

    public function test_inventory_custodian_cannot_use_requester_history_endpoint(): void
    {
        $custodian = User::factory()->create();

        $custodian->forceFill([
            'role' => 'inventory_custodian',
        ])->save();

        $this->requestHistoryAs($custodian->refresh())
            ->assertForbidden();
    }

    public function test_empty_request_history_returns_empty_data_and_zero_total(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $this->requestHistoryAs($requester)
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 20);
    }

    public function test_request_history_is_paginated(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        for ($index = 1; $index <= 21; $index++) {
            $this->createRequest(
                $requester,
                sprintf('PAGE%03d', $index)
            );
        }

        $response = $this->requestHistoryAs($requester);

        $response
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 21);
    }

    private function requestHistoryAs(User $user)
    {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/requests/mine');
    }

    private function createInventoryItem(): InventoryItem
    {
        return InventoryItem::create([
            'stock_no' => 'Q001-C',
            'name' => 'Bond Paper, A4',
            'unit_of_measure' => 'Ream',
            'reorder_level' => 0,
            'is_active' => true,
        ]);
    }

    private function createRequest(
        User $requester,
        string $suffix,
        ?InventoryItem $item = null
    ): SupplyRequest {
        $supplyRequest = new SupplyRequest();

        $supplyRequest->request_number = 'SIRIS-TEST-' . $suffix;
        $supplyRequest->requester()->associate($requester);
        $supplyRequest->purpose = 'Synthetic request for automated testing.';
        $supplyRequest->status = 'pending';
        $supplyRequest->save();

        if ($item !== null) {
            $requestItem = new SupplyRequestItem();

            $requestItem->supplyRequest()->associate($supplyRequest);
            $requestItem->inventoryItem()->associate($item);
            $requestItem->stock_no_snapshot = $item->stock_no;
            $requestItem->item_description_snapshot = $item->name;
            $requestItem->unit_of_measure_snapshot =
                $item->unit_of_measure;
            $requestItem->quantity_requested = '2.00';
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
