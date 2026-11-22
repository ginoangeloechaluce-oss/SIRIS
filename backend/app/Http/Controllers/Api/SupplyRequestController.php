<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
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
    /**
     * Revise and resubmit a supply request returned for revision.
     *
     * Only the original requester may revise their request, and only while
     * its status is returned_for_revision. Request changes, item changes,
     * and status history are saved in one database transaction.
     *
     * This operation does not deduct or otherwise change inventory.
     */
    public function revise(
        Request $request,
        SupplyRequest $supplyRequest
    ): JsonResponse {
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
                'decimal:0,2',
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

        return DB::transaction(function () use (
            $request,
            $supplyRequest,
            $validated,
            $submittedItems,
            $itemIds
        ): JsonResponse {
            // Lock the request to protect its workflow state from
            // concurrent processing or revision attempts.
            $lockedRequest = SupplyRequest::query()
                ->whereKey($supplyRequest->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Hide another user's request rather than revealing its status.
            if (
                (int) $lockedRequest->requester_id
                !== (int) $request->user()->id
            ) {
                return response()->json([
                    'message' => 'Supply request not found.',
                ], 404);
            }

            // Only requests explicitly returned for revision are editable.
            if ($lockedRequest->status !== 'returned_for_revision') {
                return response()->json([
                    'message' =>
                        'Only requests returned for revision can be revised.',
                ], 409);
            }

            // Lock the selected inventory records and recheck their status.
            $inventoryItems = InventoryItem::query()
                ->whereIn('id', $itemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if (
                $inventoryItems->count() !== $itemIds->count()
                || $inventoryItems->contains(
                    static fn (InventoryItem $item): bool =>
                        ! $item->is_active
                )
            ) {
                throw ValidationException::withMessages([
                    'items' =>
                        'One or more selected supplies no longer exist or are inactive.',
                ]);
            }

            // Lock the existing request lines before updating them.
            $existingItems = SupplyRequestItem::query()
                ->where('supply_request_id', $lockedRequest->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('inventory_item_id');

            if ($existingItems->isEmpty()) {
                return response()->json([
                    'message' =>
                        'The request has no items to revise.',
                ], 409);
            }

            // Update the request header. Its ID, request number, and owner
            // remain unchanged.
            $lockedRequest->purpose = $validated['purpose'];

            $requestedInventoryIds = $itemIds->all();

            // Update existing lines, create newly selected lines, and refresh
            // the item snapshots using the current active inventory catalog.
            foreach ($submittedItems as $submittedItem) {
                $inventoryItem = $inventoryItems->get(
                    (int) $submittedItem['inventory_item_id']
                );

                $requestItem = $existingItems->get(
                    (int) $inventoryItem->id
                );

                if ($requestItem === null) {
                    $requestItem = new SupplyRequestItem();

                    $requestItem->supplyRequest()->associate(
                        $lockedRequest
                    );
                }

                $requestItem->inventoryItem()->associate($inventoryItem);

                $requestItem->quantity_requested =
                    $submittedItem['quantity_requested'];

                $requestItem->remarks =
                    $submittedItem['remarks'] ?? null;

                $requestItem->stock_no_snapshot =
                    $inventoryItem->stock_no;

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

            // Remove lines that the requester omitted from the revised list.
            // If a line has protected historical references, a database
            // constraint failure rolls back the entire transaction.
            foreach ($existingItems as $existingItem) {
                if (
                    ! in_array(
                        (int) $existingItem->inventory_item_id,
                        $requestedInventoryIds,
                        true
                    )
                ) {
                    $existingItem->delete();
                }
            }

            // Return the request to the custodian's pending queue.
            $lockedRequest->status = 'pending';
            $lockedRequest->save();

            // Preserve the previous status history and append a new event.
            $history = new RequestStatusHistory();

            $history->supplyRequest()->associate($lockedRequest);
            $history->from_status = 'returned_for_revision';
            $history->to_status = 'pending';
            $history->changedBy()->associate($request->user());
            $history->remarks = 'Request revised and resubmitted.';
            $history->changed_at = now();
            $history->save();

            $lockedRequest->load('items');

            return response()->json([
                'message' =>
                    'Supply request revised and resubmitted successfully.',
                'data' => [
                    'id' => $lockedRequest->id,
                    'request_number' => $lockedRequest->request_number,
                    'purpose' => $lockedRequest->purpose,
                    'status' => $lockedRequest->status,
                    'submitted_at' =>
                        $lockedRequest->created_at?->toISOString(),

                    'items' => $lockedRequest->items
                        ->map(static fn (
                            SupplyRequestItem $item
                        ): array => [
                            'inventory_item_id' =>
                                $item->inventory_item_id,
                            'stock_no' => $item->stock_no_snapshot,
                            'description' =>
                                $item->item_description_snapshot,
                            'unit_of_measure' =>
                                $item->unit_of_measure_snapshot,
                            'quantity_requested' =>
                                (float) $item->quantity_requested,
                            'remarks' => $item->remarks,
                        ])
                        ->values(),
                ],
            ]);
        });
    }

    /**
     * Process a pending supply request as an Inventory Custodian.
     *
     * A release deducts all requested quantities and records inventory
     * movements. Rejection and return for revision do not change stock.
     */
    public function decide(
        Request $request,
        SupplyRequest $supplyRequest
    ): JsonResponse {
        $decision = $request->input('decision');

        $remarksRules = in_array(
            $decision,
            ['reject', 'return_for_revision'],
            true
        )
            ? ['required', 'string', 'max:2000']
            : ['nullable', 'string', 'max:2000'];

        $validated = $request->validate([
            'decision' => [
                'required',
                'string',
                Rule::in([
                    'release',
                    'reject',
                    'return_for_revision',
                ]),
            ],
            'remarks' => $remarksRules,
        ]);

        return DB::transaction(function () use (
            $request,
            $supplyRequest,
            $validated
        ): JsonResponse {
            // Reload and lock the request so concurrent processing attempts
            // cannot both process the same pending request.
            $lockedRequest = SupplyRequest::query()
                ->whereKey($supplyRequest->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRequest->status !== 'pending') {
                return response()->json([
                    'message' => 'This request has already been processed and can no longer be changed.',
                ], 409);
            }

            $requestItems = SupplyRequestItem::query()
                ->where('supply_request_id', $lockedRequest->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($requestItems->isEmpty()) {
                return response()->json([
                    'message' => 'The request has no items to process.',
                ], 409);
            }

            $decision = $validated['decision'];
            $inventoryItems = collect();

            // Check every inventory balance before making any changes.
            // If one line cannot be fulfilled, nothing will be deducted.
            if ($decision === 'release') {
                $inventoryIds = $requestItems
                    ->pluck('inventory_item_id')
                    ->unique()
                    ->sort()
                    ->values();

                $inventoryItems = InventoryItem::query()
                    ->whereIn('id', $inventoryIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $unavailableItems = [];

                foreach ($requestItems as $requestItem) {
                    $inventoryItem = $inventoryItems->get(
                        (int) $requestItem->inventory_item_id
                    );

                    if (
                        $inventoryItem === null
                        || ! $inventoryItem->is_active
                    ) {
                        $unavailableItems[] = [
                            'stock_no' => $requestItem->stock_no_snapshot,
                            'description' => $requestItem->item_description_snapshot,
                            'reason' => $inventoryItem === null
                                ? 'inventory_item_missing'
                                : 'inventory_item_inactive',
                        ];

                        continue;
                    }

                    $available = (string) $inventoryItem->quantity_on_hand;
                    $requested = (string) $requestItem->quantity_requested;

                    if (bccomp($available, $requested, 2) < 0) {
                        $unavailableItems[] = [
                            'stock_no' => $requestItem->stock_no_snapshot,
                            'description' => $requestItem->item_description_snapshot,
                            'quantity_requested' => (float) $requested,
                            'quantity_available' => (float) $available,
                            'reason' => 'insufficient_stock',
                        ];
                    }
                }

                if ($unavailableItems !== []) {
                    return response()->json([
                        'message' => 'The request cannot be released because one or more items are unavailable or have insufficient stock. No inventory was changed.',
                        'errors' => [
                            'items' => $unavailableItems,
                        ],
                    ], 409);
                }
            }

            $now = now();

            // Only the release decision changes inventory quantities.
            if ($decision === 'release') {
                foreach ($requestItems as $requestItem) {
                    $inventoryItem = $inventoryItems->get(
                        (int) $requestItem->inventory_item_id
                    );

                    $quantity = (string) $requestItem->quantity_requested;
                    $unitCost = (string) $inventoryItem->average_unit_cost;

                    // Inventory balances are decimal values. BCMath avoids
                    // binary floating-point arithmetic for stock calculations.
                    $inventoryItem->quantity_on_hand = bcsub(
                        (string) $inventoryItem->quantity_on_hand,
                        $quantity,
                        2
                    );

                    $inventoryItem->save();

                    $requestItem->stock_available = true;
                    $requestItem->quantity_issued = $quantity;
                    $requestItem->save();

                    // Preserve an auditable record of this stock movement.
                    $movement = new InventoryMovement();
                    $movement->inventoryItem()->associate($inventoryItem);
                    $movement->supplyRequestItem()->associate($requestItem);
                    $movement->performedBy()->associate($request->user());

                    $movement->movement_type = 'release';
                    $movement->quantity = $quantity;
                    $movement->unit_cost = $unitCost;
                    $movement->total_cost = bcmul(
                        $quantity,
                        $unitCost,
                        2
                    );
                    $movement->occurred_at = $now;
                    $movement->remarks =
                        'Supply request ' . $lockedRequest->request_number
                        . ' released.';

                    $movement->save();
                }
            }

            $newStatus = match ($decision) {
                'release' => 'released',
                'reject' => 'rejected',
                'return_for_revision' => 'returned_for_revision',
            };

            $lockedRequest->status = $newStatus;

            if ($decision === 'release') {
                $lockedRequest->released_by_id = $request->user()->id;
                $lockedRequest->released_at = $now;
            }

            $lockedRequest->save();

            // Record who changed the status, when it happened, and why.
            $history = new RequestStatusHistory();
            $history->supplyRequest()->associate($lockedRequest);
            $history->from_status = 'pending';
            $history->to_status = $newStatus;
            $history->changedBy()->associate($request->user());
            $history->remarks = $validated['remarks']
                ?? 'Request released.';
            $history->changed_at = $now;
            $history->save();

            $lockedRequest->load('items');

            $message = match ($decision) {
                'release' => 'Supply request released successfully.',
                'reject' => 'Supply request rejected.',
                'return_for_revision' => 'Supply request returned for revision.',
            };

            return response()->json([
                'message' => $message,
                'data' => [
                    'id' => $lockedRequest->id,
                    'request_number' => $lockedRequest->request_number,
                    'status' => $lockedRequest->status,
                    'released_at' => $lockedRequest->released_at?->toISOString(),

                    'items' => $lockedRequest->items
                        ->map(static fn (
                            SupplyRequestItem $item
                        ): array => [
                            'id' => $item->id,
                            'stock_no' => $item->stock_no_snapshot,
                            'description' => $item->item_description_snapshot,
                            'quantity_requested' =>
                                (float) $item->quantity_requested,
                            'stock_available' => $item->stock_available,
                            'quantity_issued' => $item->quantity_issued === null
                                ? null
                                : (float) $item->quantity_issued,
                        ])
                        ->values(),
                ],
            ]);
        });
    }
    /**
     * List the authenticated requester's own supply requests.
     */
    public function mine(Request $request): JsonResponse
    {
        $requests = SupplyRequest::query()
            ->where('requester_id', $request->user()->id)
            ->with(['items', 'statusHistories'])
            ->orderByDesc('created_at')
            ->paginate(20);

        $data = $requests->getCollection()
            ->map(static function (SupplyRequest $supplyRequest): array {
                return [
                    'id' => $supplyRequest->id,
                    'request_number' => $supplyRequest->request_number,
                    'purpose' => $supplyRequest->purpose,
                    'status' => $supplyRequest->status,
                    'submitted_at' =>
                        $supplyRequest->created_at?->toISOString(),

                    'items' => $supplyRequest->items
                        ->map(static fn (
                            SupplyRequestItem $item
                        ): array => [
                            'stock_no' => $item->stock_no_snapshot,
                            'description' =>
                                $item->item_description_snapshot,
                            'unit_of_measure' =>
                                $item->unit_of_measure_snapshot,
                            'quantity_requested' =>
                                (float) $item->quantity_requested,
                            'quantity_issued' =>
                                $item->quantity_issued === null
                                    ? null
                                    : (float) $item->quantity_issued,
                            'remarks' => $item->remarks,
                        ])
                        ->values(),

                    'status_history' => $supplyRequest->statusHistories
                        ->sortBy('changed_at')
                        ->values()
                        ->map(static fn ($history): array => [
                            'from_status' => $history->from_status,
                            'to_status' => $history->to_status,
                            'remarks' => $history->remarks,
                            'changed_at' =>
                                $history->changed_at?->toISOString(),
                        ]),
                ];
            })
            ->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $requests->currentPage(),
                'last_page' => $requests->lastPage(),
                'per_page' => $requests->perPage(),
                'total' => $requests->total(),
            ],
        ]);
    }
    /**
     * List pending supply requests for the Inventory Custodian.
     */
    public function pending(): JsonResponse
    {
        $requests = SupplyRequest::query()
            ->where('status', 'pending')
            ->with([
                'requester:id,name',
                'items',
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate(20);

        $data = $requests->getCollection()
            ->map(static function (
                SupplyRequest $supplyRequest
            ): array {
                return [
                    'id' => $supplyRequest->id,
                    'request_number' => $supplyRequest->request_number,
                    'purpose' => $supplyRequest->purpose,
                    'status' => $supplyRequest->status,
                    'submitted_at' =>
                        $supplyRequest->created_at?->toISOString(),

                    'requester' => [
                        'id' => $supplyRequest->requester->id,
                        'name' => $supplyRequest->requester->name,
                    ],

                    'items' => $supplyRequest->items
                        ->map(static fn (
                            SupplyRequestItem $item
                        ): array => [
                            'stock_no' => $item->stock_no_snapshot,
                            'description' =>
                                $item->item_description_snapshot,
                            'unit_of_measure' =>
                                $item->unit_of_measure_snapshot,
                            'quantity_requested' =>
                                (float) $item->quantity_requested,
                            'remarks' => $item->remarks,
                        ])
                        ->values(),
                ];
            })
            ->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $requests->currentPage(),
                'last_page' => $requests->lastPage(),
                'per_page' => $requests->perPage(),
                'total' => $requests->total(),
            ],
        ]);
    }

    /**
     * Show a supply request to its owner or an Inventory Custodian.
     */
    public function show(
        Request $request,
        SupplyRequest $supplyRequest
    ): JsonResponse {
        $user = $request->user();

        // Requesters may view their own requests only.
        // Return 404 to avoid disclosing another user's request existence.
        if (
            $user->role === 'requester'
            && (int) $supplyRequest->requester_id !== (int) $user->id
        ) {
            return response()->json([
                'message' => 'Supply request not found.',
            ], 404);
        }

        // Load the related information needed by the details screen.
        $supplyRequest->load([
            'requester:id,name',
            'releasedBy:id,name',
            'items',
            'statusHistories.changedBy:id,name',
        ]);

        return response()->json([
            'data' => [
                'id' => $supplyRequest->id,
                'request_number' => $supplyRequest->request_number,
                'purpose' => $supplyRequest->purpose,
                'status' => $supplyRequest->status,
                'submitted_at' =>
                    $supplyRequest->created_at?->toISOString(),

                'requester' => [
                    'id' => $supplyRequest->requester->id,
                    'name' => $supplyRequest->requester->name,
                ],

                'released_by' => $supplyRequest->releasedBy === null
                    ? null
                    : [
                        'id' => $supplyRequest->releasedBy->id,
                        'name' => $supplyRequest->releasedBy->name,
                    ],

                'released_at' =>
                    $supplyRequest->released_at?->toISOString(),

                'items' => $supplyRequest->items
                    ->map(static fn (
                        SupplyRequestItem $item
                    ): array => [
                        'stock_no' => $item->stock_no_snapshot,
                        'description' =>
                            $item->item_description_snapshot,
                        'unit_of_measure' =>
                            $item->unit_of_measure_snapshot,
                        'quantity_requested' =>
                            (float) $item->quantity_requested,
                        'stock_available' => $item->stock_available,
                        'quantity_issued' =>
                            $item->quantity_issued === null
                                ? null
                                : (float) $item->quantity_issued,
                        'remarks' => $item->remarks,
                    ])
                    ->values(),

                'status_history' => $supplyRequest->statusHistories
                    ->sortBy('changed_at')
                    ->values()
                    ->map(static fn ($history): array => [
                        'from_status' => $history->from_status,
                        'to_status' => $history->to_status,

                        'changed_by' => $history->changedBy === null
                            ? null
                            : [
                                'id' => $history->changedBy->id,
                                'name' => $history->changedBy->name,
                            ],

                        'remarks' => $history->remarks,
                        'changed_at' =>
                            $history->changed_at?->toISOString(),
                    ]),
            ],
        ]);
    }
}
