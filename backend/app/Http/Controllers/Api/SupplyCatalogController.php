<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use Illuminate\Http\JsonResponse;

class SupplyCatalogController extends Controller
{
    /**
     * Display active supplies available in the catalog.
     */
    public function index(): JsonResponse
    {
        $items = InventoryItem::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get([
                'id',
                'stock_no',
                'name',
                'description',
                'unit_of_measure',
                'quantity_on_hand',
            ])
            ->map(function (InventoryItem $item): array {
                return [
                    'id' => $item->id,
                    'stock_no' => $item->stock_no,
                    'name' => $item->name,
                    'description' => $item->description,
                    'unit_of_measure' => $item->unit_of_measure,
                    'is_available' => (float) $item->quantity_on_hand > 0,
                ];
            });

        return response()->json([
            'data' => $items,
        ]);
    }
}
