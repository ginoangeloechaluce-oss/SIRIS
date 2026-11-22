<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\RequestStatusHistory;
use App\Models\SupplyRequest;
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
     * Generate a monthly supply-request activity report.
     *
     * Submission counts are based on the request creation date.
     * Workflow activity is based on status-history timestamps.
     *
     * The current status of a request is reported as of report generation,
     * not as a historical month-end status.
     */
    public function monthlyRequests(Request $request): JsonResponse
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

        // Find requests originally submitted during the selected month.
        $submittedRequests = SupplyRequest::query()
            ->with('requester:id,name')
            ->where(
                'created_at',
                '>=',
                $periodStart->toDateTimeString()
            )
            ->where(
                'created_at',
                '<',
                $nextMonth->toDateTimeString()
            )
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Load every status-history event recorded during the selected month.
        // This includes activity on requests submitted in earlier months.
        $historyEvents = RequestStatusHistory::query()
            ->with([
                'supplyRequest:id,request_number,requester_id,status,created_at',
                'supplyRequest.requester:id,name',
                'changedBy:id,name',
            ])
            ->where(
                'changed_at',
                '>=',
                $periodStart->toDateTimeString()
            )
            ->where(
                'changed_at',
                '<',
                $nextMonth->toDateTimeString()
            )
            ->orderBy('changed_at')
            ->orderBy('id')
            ->get();

        // Count the current status of requests submitted in this month.
        $currentStatusCounts = [
            'pending' => 0,
            'released' => 0,
            'rejected' => 0,
            'returned_for_revision' => 0,
        ];

        foreach ($submittedRequests as $submittedRequest) {
            $status = (string) $submittedRequest->status;

            if (! array_key_exists($status, $currentStatusCounts)) {
                $currentStatusCounts[$status] = 0;
            }

            $currentStatusCounts[$status]++;
        }

        // Distinguish workflow transitions from initial submission events.
        $transitionCounts = [
            'released' => 0,
            'rejected' => 0,
            'returned_for_revision' => 0,
            'resubmitted_after_revision' => 0,
        ];

        $statusChangeCount = $historyEvents
            ->filter(
                static fn (RequestStatusHistory $event): bool =>
                    $event->from_status !== null
            )
            ->count();

        $statusHistoryPayload = $historyEvents->map(
            function (RequestStatusHistory $event) use (
                &$transitionCounts
            ): array {
                $fromStatus = $event->from_status;
                $toStatus = $event->to_status;

                if ($fromStatus === null && $toStatus === 'pending') {
                    // The initial submission creates the first pending event.
                    $eventType = 'submitted';
                } elseif (
                    $fromStatus === 'returned_for_revision'
                    && $toStatus === 'pending'
                ) {
                    $eventType = 'resubmitted_after_revision';
                    $transitionCounts['resubmitted_after_revision']++;
                } elseif (
                    in_array(
                        $toStatus,
                        ['released', 'rejected', 'returned_for_revision'],
                        true
                    )
                ) {
                    $eventType = $toStatus;
                    $transitionCounts[$toStatus]++;
                } else {
                    $eventType = 'status_changed';
                }

                $supplyRequest = $event->supplyRequest;
                $requester = $supplyRequest?->requester;
                $changedBy = $event->changedBy;

                return [
                    'id' => $event->id,
                    'event_type' => $eventType,
                    'request_id' => $event->supply_request_id,
                    'request_number' => $supplyRequest?->request_number,

                    'requester' => $requester === null
                        ? null
                        : [
                            'id' => $requester->id,
                            'name' => $requester->name,
                        ],

                    'from_status' => $fromStatus,
                    'to_status' => $toStatus,

                    'changed_by' => $changedBy === null
                        ? null
                        : [
                            'id' => $changedBy->id,
                            'name' => $changedBy->name,
                        ],

                    'remarks' => $event->remarks,
                    'changed_at' => $event->changed_at?->toISOString(),
                ];
            }
        )->values();

        $requestsPayload = $submittedRequests->map(
            static function (SupplyRequest $supplyRequest): array {
                $requester = $supplyRequest->requester;

                return [
                    'id' => $supplyRequest->id,
                    'request_number' => $supplyRequest->request_number,

                    'requester' => $requester === null
                        ? null
                        : [
                            'id' => $requester->id,
                            'name' => $requester->name,
                        ],

                    'purpose' => $supplyRequest->purpose,

                    // This is the current status when the report is generated.
                    'current_status' => $supplyRequest->status,

                    'submitted_at' => $supplyRequest->created_at?->toISOString(),
                    'released_at' => $supplyRequest->released_at?->toISOString(),
                ];
            }
        )->values();

        return response()->json([
            'message' => 'Monthly supply request report generated successfully.',

            'data' => [
                'month' => $validated['month'],
                'period_start' => $periodStart->toDateString(),
                'period_end' => $nextMonth
                    ->subDay()
                    ->toDateString(),
                'generated_at' => now()->toISOString(),

                'summary' => [
                    'submitted_requests' => $submittedRequests->count(),
                    'status_history_event_count' => $historyEvents->count(),
                    'status_change_count' => $statusChangeCount,

                    'workflow_transitions' => $transitionCounts,

                    'current_status_of_submitted_requests' => $currentStatusCounts,
                ],

                'requests_submitted' => $requestsPayload,
                'status_history_events' => $statusHistoryPayload,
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
