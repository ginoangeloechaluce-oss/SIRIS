<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\RequestStatusHistory;
use App\Models\SupplyRequest;
use App\Models\SupplyRequestItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplyRequestDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_view_request_details(): void
    {
        $this->getJson('/api/requests/1')
            ->assertUnauthorized();
    }

    public function test_requester_can_view_their_own_request_details(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $item = $this->createInventoryItem();

        $supplyRequest = $this->createRequest(
            $requester,
            'OWN001',
            $item
        );

        $response = $this->showAs($requester, $supplyRequest);

        $response
            ->assertOk()
            ->assertJsonPath(
                'data.request_number',
                $supplyRequest->request_number
            )
            ->assertJsonPath(
                'data.purpose',
                'Synthetic request for detail testing.'
            )
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath(
                'data.requester.id',
                $requester->id
            )
            ->assertJsonPath(
                'data.requester.name',
                $requester->name
            )
            ->assertJsonPath('data.released_by', null)
            ->assertJsonPath('data.released_at', null)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath(
                'data.items.0.stock_no',
                'Q001-C'
            )
            ->assertJsonPath(
                'data.items.0.description',
                'Bond Paper, A4'
            )
            ->assertJsonPath(
                'data.items.0.quantity_requested',
                2
            )
            ->assertJsonPath(
                'data.items.0.quantity_issued',
                null
            )
            ->assertJsonCount(1, 'data.status_history')
            ->assertJsonPath(
                'data.status_history.0.from_status',
                null
            )
            ->assertJsonPath(
                'data.status_history.0.to_status',
                'pending'
            )
            ->assertJsonPath(
                'data.status_history.0.changed_by.id',
                $requester->id
            )
            ->assertJsonPath(
                'data.status_history.0.remarks',
                'Request submitted.'
            );

        // Request details must not reveal the current inventory balance
        // or costing information.
        $response
            ->assertJsonMissingPath(
                'data.items.0.quantity_on_hand'
            )
            ->assertJsonMissingPath(
                'data.items.0.average_unit_cost'
            )
            ->assertJsonMissingPath(
                'data.items.0.total_cost'
            );
    }

    public function test_requester_cannot_view_another_users_request(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $otherRequester = User::factory()->create();
        $otherRequester->refresh();

        $supplyRequest = $this->createRequest(
            $otherRequester,
            'OTHER001'
        );

        $response = $this->showAs($requester, $supplyRequest);

        $response
            ->assertNotFound()
            ->assertJsonPath(
                'message',
                'Supply request not found.'
            );

        $this->assertStringNotContainsString(
            $supplyRequest->request_number,
            $response->getContent()
        );
    }

    public function test_custodian_can_view_another_users_request(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $custodian = $this->createCustodian();

        $supplyRequest = $this->createRequest(
            $requester,
            'CUSTODIAN001'
        );

        $this->showAs($custodian, $supplyRequest)
            ->assertOk()
            ->assertJsonPath(
                'data.request_number',
                $supplyRequest->request_number
            )
            ->assertJsonPath(
                'data.requester.id',
                $requester->id
            )
            ->assertJsonPath('data.status', 'pending');
    }

    public function test_nonexistent_request_returns_not_found(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $this->actingAs($requester, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/requests/999999')
            ->assertNotFound();
    }

    public function test_system_admin_cannot_use_request_details_endpoint(): void
    {
        $admin = User::factory()->create();

        $admin->forceFill([
            'role' => 'system_admin',
        ])->save();

        $admin->refresh();

        $supplyRequest = $this->createRequest(
            $admin,
            'ADMINTEST001'
        );

        $this->showAs($admin, $supplyRequest)
            ->assertForbidden();
    }

    private function showAs(
        User $user,
        SupplyRequest $supplyRequest
    ) {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson(
                "/api/requests/{$supplyRequest->id}"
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

    private function createInventoryItem(): InventoryItem
    {
        $item = InventoryItem::create([
            'stock_no' => 'Q001-C',
            'name' => 'Bond Paper, A4',
            'unit_of_measure' => 'Ream',
            'reorder_level' => 0,
            'is_active' => true,
        ]);

        $item->forceFill([
            'quantity_on_hand' => '10.00',
            'average_unit_cost' => '100.0000',
        ])->save();

        return $item;
    }

    private function createRequest(
        User $requester,
        string $suffix,
        ?InventoryItem $item = null
    ): SupplyRequest {
        $supplyRequest = new SupplyRequest();

        $supplyRequest->request_number =
            'SIRIS-DETAIL-' . $suffix;

        $supplyRequest->requester()->associate($requester);
        $supplyRequest->purpose =
            'Synthetic request for detail testing.';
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
