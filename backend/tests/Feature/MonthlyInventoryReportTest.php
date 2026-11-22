<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonthlyInventoryReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_monthly_inventory_report(): void
    {
        $this->getJson('/api/reports/monthly?month=2026-11')
            ->assertUnauthorized();
    }

    public function test_requester_cannot_access_monthly_inventory_report(): void
    {
        $requester = User::factory()->create();
        $requester->refresh();

        $this->reportAs($requester, '2026-11')
            ->assertForbidden();
    }

    public function test_custodian_can_generate_monthly_activity_and_current_balance_report(): void
    {
        $custodian = $this->createCustodian();

        $paper = $this->createInventoryItem(
            'M001-C',
            'Bond Paper, A4',
            'Ream',
            12,
            true,
            131.25
        );

        // This inactive item has no November movement. It must still appear
        // because the report includes all inventory items and current balances.
        $inactiveItem = $this->createInventoryItem(
            'M002-C',
            'Discontinued Supply',
            'Piece',
            5,
            false,
            10
        );

        // November transactions for the active paper item.
        $this->createMovement(
            $paper,
            $custodian,
            'restock',
            '10.00',
            '150.0000',
            '1500.00',
            '2026-11-03 09:00:00'
        );

        $this->createMovement(
            $paper,
            $custodian,
            'release',
            '2.00',
            '131.2500',
            '262.50',
            '2026-11-12 10:00:00'
        );

        $this->createMovement(
            $paper,
            $custodian,
            'disposal',
            '1.00',
            '131.2500',
            '131.25',
            '2026-11-20 14:00:00'
        );

        // These movements must not be included in the November report.
        $this->createMovement(
            $paper,
            $custodian,
            'restock',
            '7.00',
            '100.0000',
            '700.00',
            '2026-10-31 16:00:00'
        );

        $this->createMovement(
            $paper,
            $custodian,
            'restock',
            '4.00',
            '125.0000',
            '500.00',
            '2026-12-01 08:00:00'
        );

        $response = $this->reportAs($custodian, '2026-11');

        $response
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Monthly inventory report generated successfully.'
            )
            ->assertJsonPath('data.month', '2026-11')
            ->assertJsonPath('data.period_start', '2026-11-01')
            ->assertJsonPath('data.period_end', '2026-11-30');

        // The selected month has exactly three movements.
        $response
            ->assertJsonPath('data.summary.inventory_item_count', 2)
            ->assertJsonPath('data.summary.movement_count', 3);

        // Restock summary.
        $response
            ->assertJsonPath(
                'data.summary.monthly_movements.restocks.movement_count',
                1
            )
            ->assertJsonPath(
                'data.summary.monthly_movements.restocks.total_value',
                '1500.00'
            );

        // Release summary.
        $response
            ->assertJsonPath(
                'data.summary.monthly_movements.releases.movement_count',
                1
            )
            ->assertJsonPath(
                'data.summary.monthly_movements.releases.total_value',
                '262.50'
            );

        // Disposal summary.
        $response
            ->assertJsonPath(
                'data.summary.monthly_movements.disposals.movement_count',
                1
            )
            ->assertJsonPath(
                'data.summary.monthly_movements.disposals.total_value',
                '131.25'
            );

        // Item details are sorted by stock number.
        $response
            ->assertJsonPath('data.items.0.stock_no', 'M001-C')
            ->assertJsonPath(
                'data.items.0.monthly_activity.restocks.quantity_received',
                '10.00'
            )
            ->assertJsonPath(
                'data.items.0.monthly_activity.releases.quantity_released',
                '2.00'
            )
            ->assertJsonPath(
                'data.items.0.monthly_activity.disposals.quantity_disposed',
                '1.00'
            );

        // The current balance comes from inventory_items, not from summing
        // November movements or pretending it is the historical month-end.
        $response
            ->assertJsonPath(
                'data.items.0.current_balance.quantity_on_hand',
                '12.00'
            )
            ->assertJsonPath(
                'data.items.0.current_balance.average_unit_cost',
                '131.2500'
            )
            ->assertJsonPath(
                'data.items.0.current_balance.current_inventory_value',
                '1575.00'
            );

        // The inactive item is still reported and has zero November activity.
        $response
            ->assertJsonPath('data.items.1.stock_no', 'M002-C')
            ->assertJsonPath('data.items.1.is_active', false)
            ->assertJsonPath(
                'data.items.1.monthly_activity.restocks.movement_count',
                0
            )
            ->assertJsonPath(
                'data.items.1.monthly_activity.releases.movement_count',
                0
            )
            ->assertJsonPath(
                'data.items.1.monthly_activity.disposals.movement_count',
                0
            );

        // Current inventory value includes both items:
        // (12 × 131.25) + (5 × 10.00) = 1625.00.
        $response->assertJsonPath(
            'data.summary.current_inventory_value',
            '1625.00'
        );

        // The five created movements exist, but only three belong to November.
        $this->assertDatabaseCount('inventory_movements', 5);

        // Keep the second item fixture explicit so the intended state is clear.
        $this->assertSame(
            5.0,
            (float) $inactiveItem->fresh()->quantity_on_hand
        );
    }

    public function test_invalid_month_format_is_rejected(): void
    {
        $custodian = $this->createCustodian();

        $response = $this->reportAs($custodian, 'November 2026');

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['month']);
    }

    public function test_month_without_movements_returns_zero_activity_and_current_balances(): void
    {
        $custodian = $this->createCustodian();

        $item = $this->createInventoryItem(
            'M003-C',
            'Ballpen, Black',
            'Piece',
            4,
            true,
            5
        );

        // No movement records are created for September 2026.
        $response = $this->reportAs($custodian, '2026-09');

        $response
            ->assertOk()
            ->assertJsonPath('data.month', '2026-09')
            ->assertJsonPath('data.summary.movement_count', 0)
            ->assertJsonPath(
                'data.summary.monthly_movements.restocks.movement_count',
                0
            )
            ->assertJsonPath(
                'data.summary.monthly_movements.releases.movement_count',
                0
            )
            ->assertJsonPath(
                'data.summary.monthly_movements.disposals.movement_count',
                0
            )
            ->assertJsonPath(
                'data.items.0.current_balance.quantity_on_hand',
                '4.00'
            )
            ->assertJsonPath(
                'data.items.0.current_balance.current_inventory_value',
                '20.00'
            )
            ->assertJsonPath(
                'data.summary.current_inventory_value',
                '20.00'
            );

        $this->assertSame(
            4.0,
            (float) $item->fresh()->quantity_on_hand
        );
    }

    private function reportAs(User $user, string $month)
    {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/reports/monthly?' . http_build_query([
                'month' => $month,
            ]));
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

    private function createMovement(
        InventoryItem $item,
        User $performer,
        string $type,
        string $quantity,
        string $unitCost,
        string $totalCost,
        string $occurredAt
    ): InventoryMovement {
        $movement = new InventoryMovement();

        $movement->inventoryItem()->associate($item);
        $movement->performedBy()->associate($performer);

        $movement->movement_type = $type;
        $movement->quantity = $quantity;
        $movement->unit_cost = $unitCost;
        $movement->total_cost = $totalCost;
        $movement->occurred_at = $occurredAt;
        $movement->remarks = 'Synthetic monthly-report test movement.';
        $movement->save();

        return $movement;
    }
}
