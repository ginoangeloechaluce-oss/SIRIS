<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryListingTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_inventory_listing(): void
    {
        $this->getJson('/api/inventory-items')
            ->assertUnauthorized();
    }

    public function test_requester_cannot_access_inventory_listing(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $this->inventoryAs($requester)
            ->assertForbidden();
    }

    public function test_custodian_can_view_inventory_and_current_valuation(): void
    {
        $custodian = $this->createCustodian();

        $this->createInventoryItem(
            'I001-C',
            'Bond Paper, A4',
            'Standard office paper',
            'Ream',
            '10.00',
            '12.5000',
            '10.00',
            true
        );

        $this->createInventoryItem(
            'I002-C',
            'Ballpen, Blue',
            'Piece',
            'Piece',
            '0.00',
            '5.0000',
            '5.00',
            true
        );

        $response = $this->inventoryAs($custodian);

        $response
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 2)

            // Inventory is sorted by stock number.
            ->assertJsonPath('data.0.stock_no', 'I001-C')
            ->assertJsonPath('data.0.name', 'Bond Paper, A4')
            ->assertJsonPath(
                'data.0.description',
                'Standard office paper'
            )

            // Current inventory balance and valuation.
            ->assertJsonPath(
                'data.0.quantity_on_hand',
                '10.00'
            )
            ->assertJsonPath(
                'data.0.average_unit_cost',
                '12.5000'
            )
            ->assertJsonPath(
                'data.0.current_inventory_value',
                '125.00'
            )
            ->assertJsonPath(
                'data.0.reorder_level',
                '10.00'
            )

            // Quantity equals the reorder level, so low-stock is true.
            ->assertJsonPath('data.0.is_available', true)
            ->assertJsonPath('data.0.is_low_stock', true)
            ->assertJsonPath('data.0.is_active', true)

            // Zero stock is unavailable and also meets the low-stock rule.
            ->assertJsonPath('data.1.stock_no', 'I002-C')
            ->assertJsonPath('data.1.is_available', false)
            ->assertJsonPath('data.1.is_low_stock', true);
    }

    public function test_inventory_can_be_searched_by_stock_number_name_and_description(): void
    {
        $custodian = $this->createCustodian();

        $this->createInventoryItem(
            'FIND-001',
            'Plain Office Item',
            'Description search token',
            'Piece',
            '5.00',
            '2.0000',
            '1.00',
            true
        );

        $this->createInventoryItem(
            'OTHER-002',
            'Name Search Token',
            null,
            'Piece',
            '5.00',
            '2.0000',
            '1.00',
            true
        );

        $this->createInventoryItem(
            'SEARCH-003',
            'Third Office Item',
            null,
            'Piece',
            '5.00',
            '2.0000',
            '1.00',
            true
        );

        $this->inventoryAs($custodian, [
            'search' => 'FIND-001',
        ])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stock_no', 'FIND-001');

        $this->inventoryAs($custodian, [
            'search' => 'Name Search Token',
        ])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stock_no', 'OTHER-002');

        $this->inventoryAs($custodian, [
            'search' => 'Description search token',
        ])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stock_no', 'FIND-001');
    }

    public function test_inventory_can_be_filtered_by_active_status(): void
    {
        $custodian = $this->createCustodian();

        $this->createInventoryItem(
            'A001-C',
            'Active Supply',
            null,
            'Piece',
            '10.00',
            '3.0000',
            '2.00',
            true
        );

        $this->createInventoryItem(
            'I001-C',
            'Inactive Supply',
            null,
            'Piece',
            '5.00',
            '4.0000',
            '1.00',
            false
        );

        $activeResponse = $this->inventoryAs($custodian, [
            'is_active' => 1,
        ]);

        $activeResponse
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stock_no', 'A001-C')
            ->assertJsonPath('data.0.is_active', true);

        $inactiveResponse = $this->inventoryAs($custodian, [
            'is_active' => 0,
        ]);

        $inactiveResponse
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stock_no', 'I001-C')
            ->assertJsonPath('data.0.is_active', false);
    }

    public function test_inventory_listing_is_paginated(): void
    {
        $custodian = $this->createCustodian();

        for ($index = 1; $index <= 21; $index++) {
            $this->createInventoryItem(
                sprintf('PAGE-%03d', $index),
                sprintf('Synthetic Supply %03d', $index),
                null,
                'Piece',
                '10.00',
                '1.0000',
                '2.00',
                true
            );
        }

        $this->inventoryAs($custodian)
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 21);

        $this->inventoryAs($custodian, [
            'page' => 2,
        ])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', 21);
    }

    public function test_invalid_inventory_listing_parameters_are_rejected(): void
    {
        $custodian = $this->createCustodian();

        $this->inventoryAs($custodian, [
            'per_page' => 0,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);

        $this->inventoryAs($custodian, [
            'per_page' => 101,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);

        $this->inventoryAs($custodian, [
            'is_active' => 'maybe',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);
    }

    private function inventoryAs(
        User $user,
        array $query = []
    ) {
        $queryString = http_build_query($query);

        $url = '/api/inventory-items';

        if ($queryString !== '') {
            $url .= '?' . $queryString;
        }

        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson($url);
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
        ?string $description,
        string $unit,
        string $quantity,
        string $averageUnitCost,
        string $reorderLevel,
        bool $active
    ): InventoryItem {
        $item = InventoryItem::create([
            'stock_no' => $stockNo,
            'name' => $name,
            'description' => $description,
            'unit_of_measure' => $unit,
            'reorder_level' => $reorderLevel,
            'is_active' => $active,
        ]);

        $item->forceFill([
            'quantity_on_hand' => $quantity,
            'average_unit_cost' => $averageUnitCost,
        ])->save();

        return $item;
    }
}
