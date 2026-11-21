<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplyCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_the_supply_catalog(): void
    {
        $this->getJson('/api/catalog')
            ->assertUnauthorized();
    }

    public function test_authenticated_user_sees_active_supplies_in_alphabetical_order(): void
    {
        $user = User::factory()->create();
        $user->refresh();

        $this->createInventoryItem(
            'S061-C',
            'Folder, Long',
            'Piece',
            0,
            true
        );

        $this->createInventoryItem(
            'S059-C',
            'Bond Paper, A4',
            'Ream',
            25,
            true
        );

        $this->createInventoryItem(
            'S060-C',
            'Ballpen, Blue',
            'Piece',
            50,
            true
        );

        $this->createInventoryItem(
            'S099-C',
            'Inactive Supply',
            'Piece',
            10,
            false
        );

        $response = $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/catalog');

        $response
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.name', 'Ballpen, Blue')
            ->assertJsonPath('data.1.name', 'Bond Paper, A4')
            ->assertJsonPath('data.2.name', 'Folder, Long');

        $response
            ->assertJsonPath('data.0.is_available', true)
            ->assertJsonPath('data.1.is_available', true)
            ->assertJsonPath('data.2.is_available', false);
    }

    public function test_catalog_does_not_expose_exact_stock_quantities_or_costs(): void
    {
        $user = User::factory()->create();
        $user->refresh();

        $this->createInventoryItem(
            'S059-C',
            'Bond Paper, A4',
            'Ream',
            25,
            true,
            123.45
        );

        $response = $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/catalog');

        $response
            ->assertOk()
            ->assertJsonMissingPath('data.0.quantity_on_hand')
            ->assertJsonMissingPath('data.0.average_unit_cost')
            ->assertJsonMissingPath('data.0.total_cost');
    }

    /**
     * Create a synthetic inventory record for automated tests.
     *
     * Quantities and costs are assigned explicitly because the
     * InventoryItem model deliberately protects those fields from
     * ordinary mass assignment.
     */
    private function createInventoryItem(
        string $stockNo,
        string $name,
        string $unit,
        float $quantity,
        bool $active,
        float $unitCost = 0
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
}
