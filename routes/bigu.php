<?php

use App\Http\Controllers\BiguApiController;
use App\Http\Controllers\BiguConnectionController;
use App\Http\Middleware\AuthenticateBiguConnection;
use Illuminate\Support\Facades\Route;

Route::prefix('integrations/bigu')->group(function () {
    Route::middleware(['auth:sanctum', 'active.user', 'throttle:20,1'])->group(function () {
        Route::get('connections', [BiguConnectionController::class, 'index']);
        Route::post('connections', [BiguConnectionController::class, 'store']);
        Route::delete('connections/{connection}', [BiguConnectionController::class, 'destroy'])->whereUuid('connection');
    });
    Route::prefix('v1')->middleware([AuthenticateBiguConnection::class, 'throttle:60,1'])->group(function () {
        Route::get('me', [BiguApiController::class, 'identity']);
        Route::get('properties', [BiguApiController::class, 'properties']);
        Route::get('properties/{property}', [BiguApiController::class, 'property'])->whereNumber('property');
        Route::post('leads', [BiguApiController::class, 'lead'])->middleware('throttle:20,1');
    });
});
