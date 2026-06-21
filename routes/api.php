<?php

use App\Http\Controllers\OrderController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Order Service — RESTful API Routes
|--------------------------------------------------------------------------
|
| Base URL: http://<IP_LAPTOP_3>:8003/api
|
| Hasura GraphQL tersedia di: http://<IP_LAPTOP_3>:8080/v1/graphql
|
*/

Route::get('/health', [HealthController::class, 'check']);

Route::prefix('orders')->group(function () {
    Route::get('/',           [OrderController::class, 'index']);
    Route::post('/',          [OrderController::class, 'store']);
    Route::get('/{id}',       [OrderController::class, 'show']);
    Route::put('/{id}/status',[OrderController::class, 'updateStatus']);
    Route::delete('/{id}',    [OrderController::class, 'cancel']);
});
