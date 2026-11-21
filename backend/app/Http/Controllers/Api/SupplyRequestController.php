<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\RequestStatusHistory;
use App\Models\SupplyRequest;
use App\Models\SupplyRequestItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplyRequestController extends Controller
{
    /**
     * Store a new supply request submitted by the authenticated requester.
     *
     * This operation records the request only. It does not approve the
     * request or deduct inventory; those actions belong to the release
     * workflow handled by the Inventory Custodian.
     */
    public function store(Request $request): JsonResponse
    {
        // Validate the structure and technical limits of the submitted data.
        // These rules do not judge whether the stated purpose is reasonable.
        $validated = $request->validate([
            'purpose' => [
                'required',
                'string',
                'max:2000',
            ],

            'items' => [
                'required',
                'array',
                'min:1',
            ],

            'items.*.inventory_item_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('inventory_items', 'id')
                    ->where('is_active', true),
            ],

            'items.*.quantity_requested' => [
                'required',
                'numeric',
                'gt:0',
                'max:9999999999.99',
            ],

            'items.*.remarks' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        $submittedItems = collect($validated['items']);

        $itemIds = $submittedItems
            ->pluck('inventory_item_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values();

        // Keep the request header, its items, and its initial status history
        // together. If an exception occurs, the database rolls back the writes.
        return DB::transaction(function () use (
            $request,
            $validated,
            $submittedItems,
            $itemIds
        ): JsonResponse {
            // Lock the selected inventory rows while checking their current
            // status, preventing conflicting changes during this transaction.
            $inventoryItems = InventoryItem::query()
                ->whereIn('id', $itemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if (
                $inventoryItems->count() !== $itemIds->count()
                || $inventoryItems->contains(
                    static fn (InventoryItem $item): bool => ! $item->is_active
                )
            ) {
                throw ValidationException::withMessages([
                    'items' => 'One or more selected supplies no longer exist or are inactive.',
                ]);
            }

            // Create the header. The requester identity and workflow status
            // are assigned by trusted server-side code, not client input.
            $supplyRequest = new SupplyRequest();

            $supplyRequest->request_number = 'SIRIS-'
                . now()->format('Ymd')
                . '-'
                . strtoupper(Str::random(8));

            $supplyRequest->requester()->associate($request->user());
            $supplyRequest->purpose = $validated['purpose'];
            $supplyRequest->status = 'pending';
            $supplyRequest->save();

            // Create each line item and preserve a snapshot of the catalog
            // details as they were when the request was submitted.
            foreach ($submittedItems as $submittedItem) {
                $inventoryItem = $inventoryItems->get(
                    (int) $submittedItem['inventory_item_id']
                );

                $requestItem = new SupplyRequestItem();

                $requestItem->supplyRequest()->associate($supplyRequest);
                $requestItem->inventoryItem()->associate($inventoryItem);

                $requestItem->quantity_requested =
                    $submittedItem['quantity_requested'];

                $requestItem->remarks = $submittedItem['remarks'] ?? null;
                $requestItem->stock_no_snapshot = $inventoryItem->stock_no;

                $description = $inventoryItem->name;

                if (
                    $inventoryItem->description !== null
                    && $inventoryItem->description !== ''
                ) {
                    $description .= ' — ' . $inventoryItem->description;
                }

                $requestItem->item_description_snapshot = Str::limit(
                    $description,
                    255,
                    ''
                );

                $requestItem->unit_of_measure_snapshot =
                    $inventoryItem->unit_of_measure;

                $requestItem->save();
            }

            // Record the initial status event for the audit trail.
            $statusHistory = new RequestStatusHistory();

            $statusHistory->supplyRequest()->associate($supplyRequest);
            $statusHistory->from_status = null;
            $statusHistory->to_status = 'pending';
            $statusHistory->changedBy()->associate($request->user());
            $statusHistory->remarks = 'Request submitted.';
            $statusHistory->changed_at = now();
            $statusHistory->save();

            // Load saved line items for the response.
            $supplyRequest->load('items');

            return response()->json([
                'message' => 'Supply request submitted successfully.',
                'data' => [
                    'id' => $supplyRequest->id,
                    'request_number' => $supplyRequest->request_number,
                    'purpose' => $supplyRequest->purpose,
                    'status' => $supplyRequest->status,
                    'submitted_at' => $supplyRequest->created_at?->toISOString(),

                    'items' => $supplyRequest->items
                        ->map(static fn (SupplyRequestItem $item): array => [
                            'inventory_item_id' => $item->inventory_item_id,
                            'stock_no' => $item->stock_no_snapshot,
                            'description' => $item->item_description_snapshot,
                            'unit_of_measure' => $item->unit_of_measure_snapshot,
                            'quantity_requested' => (float) $item->quantity_requested,
                            'remarks' => $item->remarks,
                        ])
                        ->values(),
                ],
            ], 201);
        });
    }
}
