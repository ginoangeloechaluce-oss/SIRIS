<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /**
     * Generate a consolidated monthly inventory activity report.
     *
     * Monthly activity is based on inventory movement records.
     * Current balances are reported separately and must not be interpreted
     * as historical month-end balances for a past reporting period.
     */
    public function monthly(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => [
                'required',
                'date_format:Y-m',
            ],
        ]);

        $periodStart = CarbonImmutable::createFromFormat(
            '!Y-m',
            $validated['month'],
            config('app.timezone')
        );

        $nextMonth = $periodStart->addMonth();

        // Aggregate recorded inventory movements for the selected month.
        // The upper boundary is exclusive so the final day is included
        // without needing to manufacture an end-of-day timestamp.
        $movementRows = DB::table('inventory_movements')
            ->select('inventory_item_id', 'movement_type')
            ->selectRaw('COUNT(*) AS movement_count')
            ->selectRaw('SUM(quantity) AS total_quantity')
            ->selectRaw('SUM(total_cost) AS total_value')
            ->where('occurred_at', '>=', $periodStart->toDateTimeString())
            ->where('occurred_at', '<', $nextMonth->toDateTimeString())
            ->groupBy('inventory_item_id', 'movement_type')
            ->get()
            ->groupBy('inventory_item_id');

        // Include inactive items as well so their historical activity remains
        // visible in the report.
        $inventoryItems = InventoryItem::query()
            ->orderBy('stock_no')
            ->get();

        $movementTypes = [
            'restock',
            'release',
            'disposal',
        ];

        $summaryCounts = array_fill_keys($movementTypes, 0);

        $summaryValues = array_fill_keys(
            $movementTypes,
            '0.00'
        );

        $currentInventoryValue = '0.00';
        $reportItems = [];

        foreach ($inventoryItems as $item) {
            $activity = [];

            foreach ($movementTypes as $type) {
                $activity[$type] = [
                    'movement_count' => 0,
                    'quantity' => '0.00',
                    'total_value' => '0.00',
                ];
            }

            $itemMovements = $movementRows->get(
                $item->id,
                collect()
            );

            foreach ($itemMovements as $movement) {
                $type = (string) $movement->movement_type;

                // Count only the three movement types currently implemented
                // by SIRIS. Unknown types do not enter these totals.
                if (! array_key_exists($type, $activity)) {
                    continue;
                }

                $quantity = self::fixedDecimal(
                    (string) ($movement->total_quantity ?? '0'),
                    2
                );

                $value = self::fixedDecimal(
                    (string) ($movement->total_value ?? '0'),
                    2
                );

                $count = (int) $movement->movement_count;

                $activity[$type] = [
                    'movement_count' => $count,
                    'quantity' => $quantity,
                    'total_value' => $value,
                ];

                $summaryCounts[$type] += $count;

                $summaryValues[$type] = bcadd(
                    $summaryValues[$type],
                    $value,
                    2
                );
            }

            // Current inventory valuation is calculated from the current
            // quantity and current weighted-average unit cost.
            $quantityOnHand = (string) $item->quantity_on_hand;
            $averageUnitCost = (string) $item->average_unit_cost;

            $itemCurrentValue = self::roundDecimal(
                bcmul(
                    $quantityOnHand,
                    $averageUnitCost,
                    6
                ),
                2
            );

            $currentInventoryValue = bcadd(
                $currentInventoryValue,
                $itemCurrentValue,
                2
            );

            $reportItems[] = [
                'inventory_item_id' => $item->id,
                'stock_no' => $item->stock_no,
                'name' => $item->name,
                'unit_of_measure' => $item->unit_of_measure,
                'is_active' => $item->is_active,

                'monthly_activity' => [
                    'restocks' => [
                        'movement_count' =>
                            $activity['restock']['movement_count'],
                        'quantity_received' =>
                            $activity['restock']['quantity'],
                        'total_value' =>
                            $activity['restock']['total_value'],
                    ],
                    'releases' => [
                        'movement_count' =>
                            $activity['release']['movement_count'],
                        'quantity_released' =>
                            $activity['release']['quantity'],
                        'total_value' =>
                            $activity['release']['total_value'],
                    ],
                    'disposals' => [
                        'movement_count' =>
                            $activity['disposal']['movement_count'],
                        'quantity_disposed' =>
                            $activity['disposal']['quantity'],
                        'total_value' =>
                            $activity['disposal']['total_value'],
                    ],
                ],

                'current_balance' => [
                    'quantity_on_hand' => $quantityOnHand,
                    'average_unit_cost' => $averageUnitCost,
                    'current_inventory_value' => $itemCurrentValue,
                ],
            ];
        }

        $totalMovementCount = array_sum($summaryCounts);

        return response()->json([
            'message' => 'Monthly inventory report generated successfully.',

            'data' => [
                'month' => $validated['month'],
                'period_start' => $periodStart->toDateString(),
                'period_end' => $nextMonth
                    ->subDay()
                    ->toDateString(),
                'generated_at' => now()->toISOString(),

                'summary' => [
                    'inventory_item_count' => count($reportItems),
                    'movement_count' => $totalMovementCount,

                    'monthly_movements' => [
                        'restocks' => [
                            'movement_count' => $summaryCounts['restock'],
                            'total_value' => $summaryValues['restock'],
                        ],
                        'releases' => [
                            'movement_count' => $summaryCounts['release'],
                            'total_value' => $summaryValues['release'],
                        ],
                        'disposals' => [
                            'movement_count' => $summaryCounts['disposal'],
                            'total_value' => $summaryValues['disposal'],
                        ],
                    ],

                    'current_inventory_value' => $currentInventoryValue,
                ],

                'items' => $reportItems,
            ],
        ]);
    }

    /**
     * Format a decimal without converting it to a floating-point number.
     */
    private static function fixedDecimal(
        string $value,
        int $scale
    ): string {
        return bcadd($value, '0', $scale);
    }

    /**
     * Round a non-negative decimal value using half-up rounding.
     */
    private static function roundDecimal(
        string $value,
        int $scale
    ): string {
        $factor = '1' . str_repeat('0', $scale);

        $scaledValue = bcmul(
            $value,
            $factor,
            $scale + 8
        );

        $roundedValue = bcadd(
            $scaledValue,
            '0.5',
            $scale + 8
        );

        $roundedInteger = bcdiv(
            $roundedValue,
            '1',
            0
        );

        return bcdiv(
            $roundedInteger,
            $factor,
            $scale
        );
    }
}
