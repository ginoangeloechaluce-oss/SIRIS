<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\SupplyRequest;
use App\Models\SupplyRequestItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PendingSupplyRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_pending_request_queue(): void
    {
        $this->getJson('/api/requests/pending')
            ->assertUnauthorized();
    }

    public function test_requester_cannot_access_pending_request_queue(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $this->queueAs($requester)
            ->assertForbidden();
    }

    public function test_custodian_can_view_pending_requests_with_requester_and_item_details(): void
    {
        $custodian = $this->createCustodian();
        $requester = User::factory()->create();
        $requester->refresh();

        $item = $this->createInventoryItem();

        $supplyRequest = $this->createRequest(
            $requester,
            'DETAILS001',
            'pending',
            $item
        );

        $response = $this->queueAs($custodian);

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.request_number',
                $supplyRequest->request_number
            )
            ->assertJsonPath(
                'data.0.purpose',
                'Synthetic request for queue testing.'
            )
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath(
                'data.0.requester.id',
                $requester->id
            )
            ->assertJsonPath(
                'data.0.requester.name',
                $requester->name
            )
            ->assertJsonCount(1, 'data.0.items')
            ->assertJsonPath(
                'data.0.items.0.stock_no',
                'P001-C'
            )
            ->assertJsonPath(
                'data.0.items.0.description',
                'Bond Paper, A4'
            )
            ->assertJsonPath(
                'data.0.items.0.quantity_requested',
                2
            )
            ->assertJsonPath('meta.total', 1);
    }

    public function test_processed_requests_are_excluded_from_pending_queue(): void
    {
        $custodian = $this->createCustodian();
        $requester = User::factory()->create();
        $requester->refresh();

        $this->createRequest(
            $requester,
            'PENDING001',
            'pending'
        );

        $this->createRequest(
            $requester,
            'RELEASED001',
            'released'
        );

        $this->createRequest(
            $requester,
            'REJECTED001',
            'rejected'
        );

        $this->createRequest(
            $requester,
            'RETURNED001',
            'returned_for_revision'
        );

        $response = $this->queueAs($custodian);

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.request_number',
                'SIRIS-QUEUE-PENDING001'
            )
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('meta.total', 1);

        $this->assertStringNotContainsString(
            'RELEASED001',
            $response->getContent()
        );

        $this->assertStringNotContainsString(
            'REJECTED001',
            $response->getContent()
        );

        $this->assertStringNotContainsString(
            'RETURNED001',
            $response->getContent()
        );
    }

    public function test_oldest_pending_requests_appear_first(): void
    {
        $custodian = $this->createCustodian();
        $requester = User::factory()->create();
        $requester->refresh();

        $newerRequest = $this->createRequest(
            $requester,
            'NEWER001'
        );

        $olderRequest = $this->createRequest(
            $requester,
            'OLDER001'
        );

        // Give the older request an earlier submission timestamp.
        $olderRequest->created_at = now()->subDays(2);
        $olderRequest->save();

        $response = $this->queueAs($custodian);

        $response
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath(
                'data.0.request_number',
                $olderRequest->request_number
            )
            ->assertJsonPath(
                'data.1.request_number',
                $newerRequest->request_number
            );
    }

    public function test_pending_request_queue_is_paginated(): void
    {
        $custodian = $this->createCustodian();
        $requester = User::factory()->create();
        $requester->refresh();

        for ($index = 1; $index <= 21; $index++) {
            $this->createRequest(
                $requester,
                sprintf('PAGE%03d', $index)
            );
        }

        $response = $this->queueAs($custodian);

        $response
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 21);
    }

    public function test_empty_pending_queue_returns_zero_results(): void
    {
        $custodian = $this->createCustodian();
        $requester = User::factory()->create();
        $requester->refresh();

        // There is a request, but it has already been rejected.
        $this->createRequest(
            $requester,
            'EMPTYQUEUE001',
            'rejected'
        );

        $response = $this->queueAs($custodian);

        $response
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 20);
    }

    private function queueAs(User $user)
    {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/requests/pending');
    }

    private function createCustodian(): User
    {
        $custodian = User::factory()->create();

        $custodian->forceFill([
            'role' => 'inventory_custodian',
        ])->save();

        return $custodian->refresh();
    }

    private function createInventoryItem(): InventoryItem
    {
        return InventoryItem::create([
            'stock_no' => 'P001-C',
            'name' => 'Bond Paper, A4',
            'unit_of_measure' => 'Ream',
            'reorder_level' => 0,
            'is_active' => true,
        ]);
    }

    private function createRequest(
        User $requester,
        string $suffix,
        string $status = 'pending',
        ?InventoryItem $item = null
    ): SupplyRequest {
        $supplyRequest = new SupplyRequest();

        $supplyRequest->request_number = 'SIRIS-QUEUE-' . $suffix;
        $supplyRequest->requester()->associate($requester);
        $supplyRequest->purpose =
            'Synthetic request for queue testing.';
        $supplyRequest->status = $status;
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

        return $supplyRequest->refresh();
    }
}
