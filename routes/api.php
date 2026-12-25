<?php

use App\Http\Controllers\Api\InvoiceController;
use App\Http\Middleware\UseApiToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware([UseApiToken::class, 'throttle:api-key'])->group(function () {
    Route::get('/invoices', [InvoiceController::class, 'index']);
    Route::post('/invoices', [InvoiceController::class, 'store']);
    Route::get('/invoices/{number}', [InvoiceController::class, 'show'])->where('number', '.+'); // INV/2026/001
});
