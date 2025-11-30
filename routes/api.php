<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

use App\Http\Controllers\Api\FlashSaleController;

Route::get('/products/{id}', [FlashSaleController::class, 'show']);
Route::post('/holds', [FlashSaleController::class, 'store']);
Route::post('/orders', [FlashSaleController::class, 'storeOrder']);
use App\Http\Controllers\Api\PaymentWebhookController;
Route::post('/payments/webhook', [PaymentWebhookController::class, 'handle']);
