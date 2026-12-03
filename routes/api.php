<?php

use App\Http\Controllers\Master\ProductController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| API v1 (Sanctum token) untuk scanner mobile & integrasi. Setiap endpoint wajib memeriksa permission.
*/
Route::prefix('v1')->middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
    Route::get('me', fn (Request $request) => $request->user()->only(['id', 'name', 'email']) + ['permissions' => $request->user()->permissionNames()]);
    Route::get('products/lookup', [ProductController::class, 'lookup']);
});
