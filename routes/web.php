<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/masuk', [SessionController::class, 'create'])->name('login');
    Route::post('/masuk', [SessionController::class, 'store'])->middleware('throttle:10,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/keluar', [SessionController::class, 'destroy']);

    Route::get('/', DashboardController::class);
    Route::get('/semakan', [ReviewController::class, 'index']);
    Route::get('/invois-terbuka', [ReviewController::class, 'openInvoices']);
    Route::get('/kamus-nama', [ReviewController::class, 'aliases']);
    Route::get('/sejarah', [ReviewController::class, 'history']);
    Route::get('/export', [ReviewController::class, 'export']);

    Route::get('/muat-naik', [ImportController::class, 'index']);
    Route::post('/muat-naik', [ImportController::class, 'store'])->middleware('throttle:20,1');

    Route::post('/padanan/sahkan-hijau', [LedgerController::class, 'confirmAll']);
    // Dua orang mungkin bertindak pada baris sama; id yang dah tiada dilayan sebagai konflik, bukan 404.
    Route::post('/padanan/{id}/sahkan', [LedgerController::class, 'confirm'])->whereNumber('id');
    Route::post('/padanan/{id}/tolak', [LedgerController::class, 'reject'])->whereNumber('id');
    Route::post('/padanan/{id}/batal', [LedgerController::class, 'undo'])->whereNumber('id');
    Route::post('/padanan/{id}/tutup-baki', [LedgerController::class, 'closeBalance'])->whereNumber('id');
    Route::post('/bayaran/{transaction}/asingkan', [LedgerController::class, 'setAside'])->whereNumber('transaction');
    Route::post('/bayaran/{transaction}/kembalikan', [LedgerController::class, 'restore'])->whereNumber('transaction');
    Route::post('/bayaran/{transaction}/padan', [LedgerController::class, 'pair'])->whereNumber('transaction');
});
