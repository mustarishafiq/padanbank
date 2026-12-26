<?php

use App\Http\Controllers\AccuracyController;
use App\Http\Controllers\ColumnsController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\ReminderController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TeamController;
use App\Http\Middleware\UseCompany;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:10,1');
});

Route::middleware(['auth', UseCompany::class])->group(function () {
    Route::post('/logout', [SessionController::class, 'destroy']);

    Route::get('/', DashboardController::class);
    Route::get('/review', [ReviewController::class, 'index']);
    Route::get('/open-invoices', [ReviewController::class, 'openInvoices']);
    Route::get('/approvals', [ReviewController::class, 'approvals']);
    Route::get('/accuracy', AccuracyController::class);
    Route::get('/names', [ReviewController::class, 'aliases']);
    Route::get('/history', [ReviewController::class, 'history']);
    Route::get('/export', [ReviewController::class, 'export']);

    Route::get('/upload', [ImportController::class, 'index']);
    Route::post('/upload', [ImportController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/upload/{import}/columns', [ColumnsController::class, 'show']);
    Route::post('/upload/{import}/columns', [ColumnsController::class, 'store']);
    Route::post('/upload/{import}/discard', [ColumnsController::class, 'discard']);
    Route::post('/formats/{format}/forget', [ColumnsController::class, 'forget']);

    Route::post('/matches/confirm-all', [LedgerController::class, 'confirmAll']);
    // Two people may act on the same row; an id that is gone is treated as a conflict, not a 404.
    Route::post('/matches/{id}/confirm', [LedgerController::class, 'confirm'])->whereNumber('id');
    Route::post('/matches/{id}/reject', [LedgerController::class, 'reject'])->whereNumber('id');
    Route::post('/matches/{id}/undo', [LedgerController::class, 'undo'])->whereNumber('id');
    Route::post('/matches/{id}/close-balance', [LedgerController::class, 'closeBalance'])->whereNumber('id');
    Route::post('/matches/{id}/approve', [LedgerController::class, 'approve'])->whereNumber('id');
    Route::post('/matches/{id}/send-back', [LedgerController::class, 'sendBack'])->whereNumber('id');
    Route::post('/matches/{id}/withdraw', [LedgerController::class, 'withdraw'])->whereNumber('id');
    Route::post('/splits/{id}/check', [LedgerController::class, 'checkSplit'])->whereNumber('id');
    Route::post('/payments/{transaction}/set-aside', [LedgerController::class, 'setAside'])->whereNumber('transaction');
    Route::post('/payments/{transaction}/restore', [LedgerController::class, 'restore'])->whereNumber('transaction');
    Route::post('/payments/{transaction}/match', [LedgerController::class, 'pair'])->whereNumber('transaction');

    Route::get('/reminders', [ReminderController::class, 'index']);
    Route::post('/reminders', [ReminderController::class, 'sent']);
    Route::post('/reminders/pause', [ReminderController::class, 'pause']);
    Route::post('/reminders/resume', [ReminderController::class, 'resume']);
    Route::post('/reminders/contact', [ReminderController::class, 'contact']);

    Route::get('/companies', [CompanyController::class, 'index']);
    Route::post('/companies/new', [CompanyController::class, 'store'])->middleware('throttle:10,1');
    Route::post('/companies/{id}/choose', [CompanyController::class, 'choose'])->whereNumber('id');

    Route::get('/password', [TeamController::class, 'editPassword']);
    Route::post('/password', [TeamController::class, 'changePassword'])->middleware('throttle:10,1');
    Route::middleware('can:manage-team')->group(function () {
        Route::get('/integrations', [IntegrationController::class, 'index']);
        Route::post('/integrations/keys', [IntegrationController::class, 'createToken']);
        Route::post('/integrations/keys/{id}/revoke', [IntegrationController::class, 'revokeToken'])->whereNumber('id');
        Route::post('/integrations/webhook', [IntegrationController::class, 'saveWebhook']);
        Route::post('/integrations/webhook/stop', [IntegrationController::class, 'stopWebhook']);
        Route::post('/integrations/webhook/test', [IntegrationController::class, 'testWebhook'])->middleware('throttle:10,1');
        Route::post('/integrations/deliveries/{id}/retry', [IntegrationController::class, 'retry'])->whereNumber('id');

        Route::get('/settings', [SettingsController::class, 'index']);
        Route::post('/settings', [SettingsController::class, 'save']);

        Route::get('/people', [TeamController::class, 'index']);
        Route::post('/people', [TeamController::class, 'store']);
        Route::post('/people/{user}', [TeamController::class, 'update'])->whereNumber('user');
        Route::post('/people/{user}/password', [TeamController::class, 'resetPassword'])->whereNumber('user');
    });
});
