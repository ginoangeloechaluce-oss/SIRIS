<?php

use App\Http\Controllers\Api\SupplyCatalogController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/catalog', [SupplyCatalogController::class, 'index'])
    ->middleware('auth:sanctum')
    ->name('catalog.index');
