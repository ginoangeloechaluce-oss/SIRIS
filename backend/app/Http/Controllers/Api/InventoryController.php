<?php

namespace App\Http\Controllers\Api;

use Illuminate\Validation\Rule;
use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\InventoryItemStatusHistory;
use App\Models\InventoryMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{    /**
 * Register a new supply in the inventory catalog.
 *
 * Initial stock and average cost are controlled by database defaults.
 * They must not be supplied directly through this endpoint.
 */
public function store(Request $request): JsonResponse
{
    $validated = $request->validate([
        'stock_no' => [
            'required',
            'string',
            'max:50',
            'unique:inventory_items,stock_no',
        ],
        'name' => [
            'required',
            'string',
            'max:150',
        ],
        'description' => [
            'sometimes',
            'nullable',
            'string',
        ],
        'unit_of_measure' => [
            'required',
            'string',
            'max:50',
        ],
        'reorder_level' => [
            'sometimes',
            'numeric',
            'decimal:0,2',
            'min:0',
            'max:9999999999.99',
        ],
    ]);

    // Only explicitly validated catalog fields are accepted.
    // Stock quantity, average cost, and active status remain
    // controlled by server-side logic and database defaults.
    $item = InventoryItem::create($validated);
    $item->refresh();

    return response()->json([
        'message' => 'Inventory item created successfully.',
        'data' => [
            'id' => $item->id,
            'stock_no' => $item->stock_no,
            'name' => $item->name,
            'description' => $item->description,
            'unit_of_measure' => $item->unit_of_measure,
            'quantity_on_hand' => $item->quantity_on_hand,
            'average_unit_cost' => $item->average_unit_cost,
            'reorder_level' => $item->reorder_level,
            'is_active' => $item->is_active,
            'created_at' => $item->created_at?->toISOString(),
        ],
    ], 201);
}

/**
 * Update an existing inventory item's catalog information.
 *
 * Stock quantity, average cost, and active status cannot be changed
 * through this endpoint.
 */
public function update(
    Request $request,
    InventoryItem $inventoryItem
): JsonResponse {
    if (! $inventoryItem->is_active) {
        return response()->json([
            'message' => 'Inactive inventory items cannot be updated.',
        ], 409);
    }

    $validated = $request->validate([
        'stock_no' => [
            'sometimes',
            'required',
            'string',
            'max:50',
            Rule::unique('inventory_items', 'stock_no')
                ->ignore($inventoryItem->id),
        ],
        'name' => [
            'sometimes',
            'required',
            'string',
            'max:150',
        ],
        'description' => [
            'sometimes',
            'nullable',
            'string',
        ],
        'unit_of_measure' => [
            'sometimes',
            'required',
            'string',
            'max:50',
        ],
        'reorder_level' => [
            'sometimes',
            'numeric',
            'decimal:0,2',
            'min:0',
            'max:9999999999.99',
        ],
    ]);

    if (empty($validated)) {
        return response()->json([
            'message' => 'At least one editable field must be provided.',
        ], 422);
    }

    // Only validated catalog fields can be modified.
    $inventoryItem->fill($validated);
    $inventoryItem->save();

    return response()->json([
        'message' => 'Inventory item updated successfully.',
        'data' => [
            'id' => $inventoryItem->id,
            'stock_no' => $inventoryItem->stock_no,
            'name' => $inventoryItem->name,
            'description' => $inventoryItem->description,
            'unit_of_measure' => $inventoryItem->unit_of_measure,
            'quantity_on_hand' => $inventoryItem->quantity_on_hand,
            'average_unit_cost' => $inventoryItem->average_unit_cost,
            'reorder_level' => $inventoryItem->reorder_level,
            'is_active' => $inventoryItem->is_active,
            'updated_at' => $inventoryItem->updated_at?->toISOString(),
        ],
    ]);
}

/**
     * List inventory items for the Inventory Custodian.
     *
     * Includes current stock, costing, and low-stock information.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],
        ]);

        $query = InventoryItem::query();

        // Search by stock number, name, or description.
        $search = trim($validated['search'] ?? '');

        if ($search !== '') {
            $query->where(
                function ($builder) use ($search): void {
                    $pattern = '%' . $search . '%';

                    $builder
                        ->where('stock_no', 'like', $pattern)
                        ->orWhere('name', 'like', $pattern)
                        ->orWhere('description', 'like', $pattern);
                }
            );
        }

        // Allow custodians to view active or inactive inventory records.
        if (array_key_exists('is_active', $validated)) {
            $query->where('is_active', $validated['is_active']);
        }

        // Sort consistently so pagination is predictable.
        $items = $query
            ->orderBy('stock_no')
            ->orderBy('id')
            ->paginate((int) ($validated['per_page'] ?? 20));

        $data = $items->getCollection()
            ->map(static function (InventoryItem $item): array {
                $quantityOnHand = (string) $item->quantity_on_hand;
                $averageUnitCost = (string) $item->average_unit_cost;

                // Calculate inventory value using decimal arithmetic.
                $currentInventoryValue = self::roundDecimal(
                    bcmul(
                        $quantityOnHand,
                        $averageUnitCost,
                        6
                    ),
                    2
                );

                return [
                    'id' => $item->id,
                    'stock_no' => $item->stock_no,
                    'name' => $item->name,
                    'description' => $item->description,
                    'unit_of_measure' => $item->unit_of_measure,

                    'quantity_on_hand' => $quantityOnHand,
                    'average_unit_cost' => $averageUnitCost,
                    'current_inventory_value' => $currentInventoryValue,

                    'reorder_level' => (string) $item->reorder_level,

                    'is_available' => bccomp(
                        $quantityOnHand,
                        '0',
                        2
                    ) > 0,

                    'is_low_stock' => bccomp(
                        $quantityOnHand,
                        (string) $item->reorder_level,
                        2
                    ) <= 0,

                    'is_active' => $item->is_active,
                ];
            })
            ->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }
    /**
     * Record a restock and recalculate the weighted-average unit cost.
     *
     * Inventory quantity, average cost, and the movement record are saved
     * inside one database transaction.
     */
    public function restock(
        Request $request,
        InventoryItem $inventoryItem
    ): JsonResponse {
        $validated = $request->validate([
            'quantity_received' => [
                'required',
                'numeric',
                'decimal:0,2',
                'gt:0',
                'max:9999999999.99',
            ],
            'unit_cost' => [
                'required',
                'numeric',
                'decimal:0,4',
                'gt:0',
                'max:99999999.9999',
            ],
            'remarks' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        return DB::transaction(function () use (
            $request,
            $inventoryItem,
            $validated
        ): JsonResponse {
            // Lock the inventory record while updating its stock and cost.
            $item = InventoryItem::query()
                ->whereKey($inventoryItem->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $item->is_active) {
                return response()->json([
                    'message' => 'Inactive inventory items cannot be restocked.',
                ], 409);
            }

            $quantityReceived = (string) $validated['quantity_received'];
            $purchaseUnitCost = (string) $validated['unit_cost'];

            $existingQuantity = (string) $item->quantity_on_hand;
            $existingAverageCost = (string) $item->average_unit_cost;

            // Calculate the new stock balance using decimal arithmetic.
            $newQuantity = bcadd(
                $existingQuantity,
                $quantityReceived,
                2
            );

            if (bccomp($newQuantity, '9999999999.99', 2) > 0) {
                throw ValidationException::withMessages([
                    'quantity_received' =>
                        'The resulting stock quantity exceeds the supported limit.',
                ]);
            }

            // The purchase value is calculated to six decimal places because
            // quantity supports two decimals and unit cost supports four.
            $existingStockValue = bcmul(
                $existingQuantity,
                $existingAverageCost,
                6
            );

            $receivedStockValue = bcmul(
                $quantityReceived,
                $purchaseUnitCost,
                6
            );

            $totalReceivedCost = self::roundDecimal(
                $receivedStockValue,
                2
            );

            // inventory_movements.total_cost is DECIMAL(14,2).
            if (
                bccomp(
                    $totalReceivedCost,
                    '999999999999.99',
                    2
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'quantity_received' =>
                        'The total restock value exceeds the supported limit.',
                ]);
            }

            // When stock remains, combine its current value with the new
            // receipt's value. If stock is zero, use the new purchase cost.
            if (bccomp($existingQuantity, '0', 2) === 0) {
                $newAverageCost = bcadd(
                    $purchaseUnitCost,
                    '0',
                    4
                );
            } else {
                $combinedStockValue = bcadd(
                    $existingStockValue,
                    $receivedStockValue,
                    6
                );

                $unroundedAverageCost = bcdiv(
                    $combinedStockValue,
                    $newQuantity,
                    10
                );

                $newAverageCost = self::roundDecimal(
                    $unroundedAverageCost,
                    4
                );
            }

            // Update protected inventory fields explicitly. We deliberately
            // do not mass-assign quantity_on_hand or average_unit_cost.
            $item->quantity_on_hand = $newQuantity;
            $item->average_unit_cost = $newAverageCost;
            $item->save();

            // Record the receipt as a separate inventory movement.
            $movement = new InventoryMovement();

            $movement->inventoryItem()->associate($item);
            $movement->performedBy()->associate($request->user());

            $movement->movement_type = 'restock';
            $movement->quantity = $quantityReceived;
            $movement->unit_cost = $purchaseUnitCost;
            $movement->total_cost = $totalReceivedCost;
            $movement->occurred_at = now();
            $movement->remarks = $validated['remarks'] ?? null;
            $movement->save();

            $item->refresh();
            $movement->refresh();

            return response()->json([
                'message' => 'Inventory restocked successfully.',
                'data' => [
                    'inventory_item' => [
                        'id' => $item->id,
                        'stock_no' => $item->stock_no,
                        'name' => $item->name,
                        'quantity_on_hand' => $item->quantity_on_hand,
                        'average_unit_cost' => $item->average_unit_cost,
                    ],
                    'movement' => [
                        'id' => $movement->id,
                        'movement_type' => $movement->movement_type,
                        'quantity' => $movement->quantity,
                        'unit_cost' => $movement->unit_cost,
                        'total_cost' => $movement->total_cost,
                        'occurred_at' => $movement->occurred_at?->toISOString(),
                        'remarks' => $movement->remarks,
                    ],
                ],
            ], 201);
        });
    }

    /**
     * Reactivate an inventory item without changing its stock or cost.
     *
     * The status change and audit record are saved in one transaction.
     */
    public function activate(
        Request $request,
        InventoryItem $inventoryItem
    ): JsonResponse {
        $validated = $request->validate([
            'remarks' => [
                'sometimes',
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        return DB::transaction(function () use (
            $request,
            $inventoryItem,
            $validated
        ): JsonResponse {
            $item = InventoryItem::query()
                ->whereKey($inventoryItem->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($item->is_active) {
                return response()->json([
                    'message' => 'Inventory item is already active.',
                ], 409);
            }

            $now = now();

            $item->is_active = true;
            $item->save();

            $history = new InventoryItemStatusHistory();
            $history->inventoryItem()->associate($item);
            $history->changedBy()->associate($request->user());
            $history->from_status = 'inactive';
            $history->to_status = 'active';
            $history->remarks = $validated['remarks'] ?? null;
            $history->changed_at = $now;
            $history->save();

            $item->refresh();
            $history->refresh();

            return response()->json([
                'message' => 'Inventory item activated successfully.',
                'data' => [
                    'inventory_item' => [
                        'id' => $item->id,
                        'stock_no' => $item->stock_no,
                        'name' => $item->name,
                        'is_active' => $item->is_active,
                        'quantity_on_hand' =>
                            (string) $item->quantity_on_hand,
                        'average_unit_cost' =>
                            (string) $item->average_unit_cost,
                    ],
                    'status_history' => [
                        'id' => $history->id,
                        'from_status' => $history->from_status,
                        'to_status' => $history->to_status,
                        'remarks' => $history->remarks,
                        'changed_at' =>
                            $history->changed_at?->toISOString(),
                        'changed_by_id' => $history->changed_by_id,
                    ],
                ],
            ]);
        });
    }

    /**
     * Deactivate an inventory item without physically deleting it.
     *
     * The status change and audit record are saved in one transaction.
     * Stock quantity, average unit cost, and movement history remain intact.
     */
    public function deactivate(
        Request $request,
        InventoryItem $inventoryItem
    ): JsonResponse {
        $validated = $request->validate([
            'remarks' => [
                'sometimes',
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        return DB::transaction(function () use (
            $request,
            $inventoryItem,
            $validated
        ): JsonResponse {
            // Lock the inventory row to prevent competing status changes.
            $item = InventoryItem::query()
                ->whereKey($inventoryItem->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Do not create duplicate history entries.
            if (! $item->is_active) {
                return response()->json([
                    'message' => 'Inventory item is already inactive.',
                ], 409);
            }

            $now = now();

            // Deactivate the item without changing its stock or cost.
            $item->is_active = false;
            $item->save();

            // Record the administrative change separately from stock movements.
            $history = new InventoryItemStatusHistory();

            $history->inventoryItem()->associate($item);
            $history->changedBy()->associate($request->user());

            $history->from_status = 'active';
            $history->to_status = 'inactive';
            $history->remarks = $validated['remarks'] ?? null;
            $history->changed_at = $now;
            $history->save();

            $item->refresh();
            $history->refresh();

            return response()->json([
                'message' => 'Inventory item deactivated successfully.',
                'data' => [
                    'inventory_item' => [
                        'id' => $item->id,
                        'stock_no' => $item->stock_no,
                        'name' => $item->name,
                        'is_active' => $item->is_active,
                        'quantity_on_hand' =>
                            (string) $item->quantity_on_hand,
                        'average_unit_cost' =>
                            (string) $item->average_unit_cost,
                    ],
                    'status_history' => [
                        'id' => $history->id,
                        'from_status' => $history->from_status,
                        'to_status' => $history->to_status,
                        'remarks' => $history->remarks,
                        'changed_at' =>
                            $history->changed_at?->toISOString(),
                        'changed_by_id' => $history->changed_by_id,
                    ],
                ],
            ]);
        });
    }

    /**
     * Round a non-negative decimal value to the requested number of places.
     *
     * BCMath normally truncates results at the requested scale. This helper
     * implements half-up rounding without converting the value to a float.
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
    /**
     * Record a stock disposal and reduce the inventory balance.
     *
     * The average unit cost remains unchanged. The inventory movement
     * preserves the current average cost as its cost snapshot.
     */
    public function dispose(
        Request $request,
        InventoryItem $inventoryItem
    ): JsonResponse {
        $validated = $request->validate([
            'quantity_disposed' => [
                'required',
                'numeric',
                'decimal:0,2',
                'gt:0',
                'max:9999999999.99',
            ],
            'remarks' => [
                'required',
                'string',
                'max:2000',
            ],
        ]);

        return DB::transaction(function () use (
            $request,
            $inventoryItem,
            $validated
        ): JsonResponse {
            // Lock the inventory row while checking and updating its balance.
            $item = InventoryItem::query()
                ->whereKey($inventoryItem->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $quantityToDispose = (string) $validated['quantity_disposed'];
            $currentQuantity = (string) $item->quantity_on_hand;
            $unitCost = (string) $item->average_unit_cost;

            // Do not allow the disposal to create negative inventory.
            if (bccomp($currentQuantity, $quantityToDispose, 2) < 0) {
                return response()->json([
                    'message' => 'The disposal quantity exceeds the current stock. No inventory was changed.',
                ], 409);
            }

            // Value the disposal using the current average unit cost.
            // The average unit cost itself will not be changed.
            $totalCost = self::roundDecimal(
                bcmul($quantityToDispose, $unitCost, 6),
                2
            );

            // inventory_movements.total_cost is DECIMAL(14,2).
            if (
                bccomp(
                    $totalCost,
                    '999999999999.99',
                    2
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'quantity_disposed' =>
                        'The total disposal value exceeds the supported limit.',
                ]);
            }

            $newQuantity = bcsub(
                $currentQuantity,
                $quantityToDispose,
                2
            );

            $now = now();

            // Update only the quantity. Keep the average unit cost unchanged.
            $item->quantity_on_hand = $newQuantity;
            $item->save();

            // Record the disposal so the inventory history remains auditable.
            $movement = new InventoryMovement();

            $movement->inventoryItem()->associate($item);
            $movement->performedBy()->associate($request->user());

            $movement->movement_type = 'disposal';
            $movement->quantity = $quantityToDispose;
            $movement->unit_cost = $unitCost;
            $movement->total_cost = $totalCost;
            $movement->occurred_at = $now;
            $movement->remarks = $validated['remarks'];
            $movement->save();

            $item->refresh();
            $movement->refresh();

            return response()->json([
                'message' => 'Inventory disposal recorded successfully.',
                'data' => [
                    'inventory_item' => [
                        'id' => $item->id,
                        'stock_no' => $item->stock_no,
                        'name' => $item->name,
                        'quantity_on_hand' => $item->quantity_on_hand,
                        'average_unit_cost' => $item->average_unit_cost,
                    ],
                    'movement' => [
                        'id' => $movement->id,
                        'movement_type' => $movement->movement_type,
                        'quantity' => $movement->quantity,
                        'unit_cost' => $movement->unit_cost,
                        'total_cost' => $movement->total_cost,
                        'occurred_at' => $movement->occurred_at?->toISOString(),
                        'remarks' => $movement->remarks,
                    ],
                ],
            ], 201);
        });
    }}
