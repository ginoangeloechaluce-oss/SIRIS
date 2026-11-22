<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryItemManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_create_inventory_item(): void
    {
        $this->withHeader('Origin', 'http://localhost:8080')
            ->postJson('/api/inventory-items', $this->validItemPayload())
            ->assertUnauthorized();
    }

    public function test_requester_cannot_create_inventory_item(): void
    {
        $requester = $this->userWithRole('requester');

        $this->createAs($requester, $this->validItemPayload())
            ->assertForbidden();
    }

    public function test_custodian_can_create_inventory_item_with_zero_initial_stock(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $this->createAs($custodian, $this->validItemPayload())
            ->assertCreated()
            ->assertJsonPath('message', 'Inventory item created successfully.')
            ->assertJsonPath('data.stock_no', 'TEST-001')
            ->assertJsonPath('data.name', 'Bond Paper')
            ->assertJsonPath('data.unit_of_measure', 'Ream')
            ->assertJsonPath('data.quantity_on_hand', '0.00')
            ->assertJsonPath('data.average_unit_cost', '0.0000')
            ->assertJsonPath('data.reorder_level', '5.00')
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('inventory_items', [
            'stock_no' => 'TEST-001',
            'name' => 'Bond Paper',
        ]);
    }

    public function test_create_rejects_duplicate_stock_number(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $this->makeInventoryItem('TEST-001', 'Existing supply');

        $this->createAs($custodian, $this->validItemPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stock_no']);
    }

    public function test_create_validates_required_fields_and_reorder_level(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $this->createAs($custodian, [
            'stock_no' => '',
            'name' => '',
            'unit_of_measure' => '',
            'reorder_level' => '-1',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'stock_no',
                'name',
                'unit_of_measure',
                'reorder_level',
            ]);
    }

    public function test_create_ignores_client_supplied_stock_cost_and_active_status(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $payload = array_merge($this->validItemPayload(), [
            'quantity_on_hand' => '500.00',
            'average_unit_cost' => '999.9999',
            'is_active' => false,
        ]);

        $this->createAs($custodian, $payload)
            ->assertCreated()
            ->assertJsonPath('data.quantity_on_hand', '0.00')
            ->assertJsonPath('data.average_unit_cost', '0.0000')
            ->assertJsonPath('data.is_active', true);

        $item = InventoryItem::where('stock_no', 'TEST-001')->firstOrFail();

        $this->assertSame('0.00', $item->quantity_on_hand);
        $this->assertSame('0.0000', $item->average_unit_cost);
        $this->assertTrue($item->is_active);
    }

    public function test_guest_cannot_update_inventory_item(): void
    {
        $item = $this->makeInventoryItem('TEST-001', 'Bond Paper');

        $this->withHeader('Origin', 'http://localhost:8080')
            ->patchJson("/api/inventory-items/{$item->id}", [
                'name' => 'Updated Bond Paper',
            ])
            ->assertUnauthorized();
    }

    public function test_requester_cannot_update_inventory_item(): void
    {
        $requester = $this->userWithRole('requester');
        $item = $this->makeInventoryItem('TEST-001', 'Bond Paper');

        $this->updateAs($requester, $item, [
            'name' => 'Updated Bond Paper',
        ])->assertForbidden();
    }

    public function test_custodian_can_update_catalog_fields_without_changing_stock_or_cost(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $item = $this->makeInventoryItem(
            'TEST-001',
            'Old Supply Name',
            true,
            '12.00',
            '2.1250'
        );

        $this->updateAs($custodian, $item, [
            'name' => 'Updated Supply Name',
            'description' => 'Updated description',
            'reorder_level' => '8.00',
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Inventory item updated successfully.')
            ->assertJsonPath('data.name', 'Updated Supply Name')
            ->assertJsonPath('data.description', 'Updated description')
            ->assertJsonPath('data.quantity_on_hand', '12.00')
            ->assertJsonPath('data.average_unit_cost', '2.1250')
            ->assertJsonPath('data.reorder_level', '8.00');

        $item->refresh();

        $this->assertSame('12.00', $item->quantity_on_hand);
        $this->assertSame('2.1250', $item->average_unit_cost);
    }

    public function test_update_rejects_duplicate_stock_number(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $this->makeInventoryItem('TEST-001', 'First supply');
        $secondItem = $this->makeInventoryItem('TEST-002', 'Second supply');

        $this->updateAs($custodian, $secondItem, [
            'stock_no' => 'TEST-001',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stock_no']);
    }

    public function test_update_rejects_invalid_reorder_level(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');
        $item = $this->makeInventoryItem('TEST-001', 'Bond Paper');

        $this->updateAs($custodian, $item, [
            'reorder_level' => '-1',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reorder_level']);
    }

    public function test_update_cannot_change_stock_cost_or_active_status(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $item = $this->makeInventoryItem(
            'TEST-001',
            'Original Name',
            true,
            '12.00',
            '2.1250'
        );

        $this->updateAs($custodian, $item, [
            'name' => 'Updated Name',
            'quantity_on_hand' => '999.00',
            'average_unit_cost' => '999.9999',
            'is_active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated Name')
            ->assertJsonPath('data.quantity_on_hand', '12.00')
            ->assertJsonPath('data.average_unit_cost', '2.1250')
            ->assertJsonPath('data.is_active', true);

        $item->refresh();

        $this->assertSame('12.00', $item->quantity_on_hand);
        $this->assertSame('2.1250', $item->average_unit_cost);
        $this->assertTrue($item->is_active);
    }

    public function test_inactive_inventory_item_cannot_be_updated_or_reactivated(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $item = $this->makeInventoryItem(
            'TEST-001',
            'Inactive Supply',
            false
        );

        $this->updateAs($custodian, $item, [
            'name' => 'Attempted Update',
            'is_active' => true,
        ])
            ->assertStatus(409);

        $item->refresh();

        $this->assertSame('Inactive Supply', $item->name);
        $this->assertFalse($item->is_active);
    }

    public function test_update_requires_at_least_one_editable_field(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');
        $item = $this->makeInventoryItem('TEST-001', 'Bond Paper');

        $this->updateAs($custodian, $item, [])
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'At least one editable field must be provided.'
            );
    }

    public function test_update_returns_not_found_for_missing_item(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $this->updatePathAs(
            $custodian,
            '/api/inventory-items/999999',
            ['name' => 'Updated Name']
        )->assertNotFound();
    }

    private function validItemPayload(): array
    {
        return [
            'stock_no' => 'TEST-001',
            'name' => 'Bond Paper',
            'description' => 'A4 bond paper',
            'unit_of_measure' => 'Ream',
            'reorder_level' => '5.00',
        ];
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();

        $user->forceFill([
            'role' => $role,
        ])->save();

        return $user->refresh();
    }

    private function makeInventoryItem(
        string $stockNo,
        string $name,
        bool $isActive = true,
        string $quantity = '12.00',
        string $averageUnitCost = '2.1250'
    ): InventoryItem {
        $item = InventoryItem::create([
            'stock_no' => $stockNo,
            'name' => $name,
            'description' => 'Test description',
            'unit_of_measure' => 'Piece',
            'reorder_level' => '2.00',
            'is_active' => $isActive,
        ]);

        $item->forceFill([
            'quantity_on_hand' => $quantity,
            'average_unit_cost' => $averageUnitCost,
        ])->save();

        return $item->refresh();
    }

    private function createAs(User $user, array $payload)
    {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->postJson('/api/inventory-items', $payload);
    }

    private function updateAs(
        User $user,
        InventoryItem $item,
        array $payload
    ) {
        return $this->updatePathAs(
            $user,
            "/api/inventory-items/{$item->id}",
            $payload
        );
    }

    private function updatePathAs(
        User $user,
        string $path,
        array $payload
    ) {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->patchJson($path, $payload);
    }
}
