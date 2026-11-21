<?php

use App\Http\Controllers\Api\SupplyCatalogController;
use App\Http\Controllers\Api\SupplyRequestController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/catalog', [SupplyCatalogController::class, 'index'])
    ->middleware('auth:sanctum')
    ->name('catalog.index');

Route::post('/requests', [SupplyRequestController::class, 'store'])
    ->middleware(['auth:sanctum', 'role:requester'])
    ->name('requests.store');
