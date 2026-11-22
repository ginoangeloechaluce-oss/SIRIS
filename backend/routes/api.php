<?php

use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\SupplyCatalogController;
use App\Http\Controllers\Api\SupplyRequestController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware(['auth:sanctum', 'active']);

Route::get('/catalog', [SupplyCatalogController::class, 'index'])
    ->middleware(['auth:sanctum', 'active'])
    ->name('catalog.index');

Route::post('/requests', [SupplyRequestController::class, 'store'])
    ->middleware(['auth:sanctum', 'active', 'role:requester'])
    ->name('requests.store');

Route::patch('/requests/{supplyRequest}', [
    SupplyRequestController::class,
    'revise',
])
    ->middleware(['auth:sanctum', 'active', 'role:requester'])
    ->name('requests.revise');

Route::get('/requests/mine', [
    SupplyRequestController::class,
    'mine',
])
    ->middleware(['auth:sanctum', 'active', 'role:requester'])
    ->name('requests.mine');

Route::get('/requests/pending', [
    SupplyRequestController::class,
    'pending',
])
    ->middleware(['auth:sanctum', 'active', 'role:inventory_custodian'])
    ->name('requests.pending');

Route::get('/requests/{supplyRequest}', [
    SupplyRequestController::class,
    'show',
])
    ->middleware([
        'auth:sanctum',
        'active',
        'role:requester,inventory_custodian',
    ])
    ->name('requests.show');

Route::patch('/requests/{supplyRequest}/decision', [
    SupplyRequestController::class,
    'decide',
])
    ->middleware(['auth:sanctum', 'active', 'role:inventory_custodian'])
    ->name('requests.decision');

Route::get('/inventory-items', [
    InventoryController::class,
    'index',
])
    ->middleware(['auth:sanctum', 'active', 'role:inventory_custodian'])
    ->name('inventory-items.index');

Route::post('/inventory-items', [
    InventoryController::class,
    'store',
])
    ->middleware(['auth:sanctum', 'active', 'role:inventory_custodian'])
    ->name('inventory-items.store');

Route::patch('/inventory-items/{inventoryItem}', [
    InventoryController::class,
    'update',
])
    ->middleware(['auth:sanctum', 'active', 'role:inventory_custodian'])
    ->name('inventory-items.update');

Route::delete('/inventory-items/{inventoryItem}', [
    InventoryController::class,
    'deactivate',
])
    ->middleware(['auth:sanctum', 'active', 'role:inventory_custodian'])
    ->name('inventory-items.deactivate');

Route::post('/inventory-items/{inventoryItem}/restocks', [
    InventoryController::class,
    'restock',
])
    ->middleware(['auth:sanctum', 'active', 'role:inventory_custodian'])
    ->name('inventory-items.restocks.store');

Route::post('/inventory-items/{inventoryItem}/disposals', [
    InventoryController::class,
    'dispose',
])
    ->middleware(['auth:sanctum', 'active', 'role:inventory_custodian'])
    ->name('inventory-items.disposals.store');

Route::get('/reports/monthly', [
    ReportController::class,
    'monthly',
])
    ->middleware(['auth:sanctum', 'active', 'role:inventory_custodian'])
    ->name('reports.monthly');
