<?php

use App\Http\Controllers\CismController;
use App\Http\Controllers\TrainingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login', [CismController::class, 'login'])->middleware('throttle:20,1');

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::post('/logout', [CismController::class, 'logout']);
    Route::get('/profile', [CismController::class, 'profile']);
    Route::get('/dashboard', [CismController::class, 'dashboard']);

    Route::get('/requests', [CismController::class, 'requests']);
    Route::post('/requests', [CismController::class, 'requestMaterial']);
    Route::get('/requests/{id}', [CismController::class, 'detail'])->whereNumber('id');
    Route::post('/requests/{id}/decision', [CismController::class, 'decide'])->whereNumber('id');
    Route::post('/requests/{id}/issue', [CismController::class, 'issue'])->whereNumber('id');

    $tables = ['materials', 'suppliers', 'material_requests', 'movements', 'documents', 'audit_logs', 'users'];
    $writable = ['materials', 'suppliers', 'users'];
    Route::get('/{table}', [CismController::class, 'index'])->whereIn('table', $tables);
    Route::post('/{table}', [CismController::class, 'store'])->whereIn('table', $writable);
    Route::put('/{table}/{id}', [CismController::class, 'update'])->whereIn('table', $writable)->whereNumber('id');
    Route::delete('/{table}/{id}', [CismController::class, 'destroy'])->whereIn('table', $writable)->whereNumber('id');

    Route::post('/movements', [CismController::class, 'movement']);
    Route::post('/documents', [CismController::class, 'upload']);
    Route::get('/documents/{id}/download', [CismController::class, 'download'])->whereNumber('id');
    Route::delete('/documents/{id}', [CismController::class, 'removeDocument'])->whereNumber('id');
    Route::get('/reports/inventory', [CismController::class, 'report']);
});

// Training fixtures (deliberately isolated practice data). Disabled unless LAB_ENABLED=true.
if (config('cism.training_enabled')) {
    $lab = fn (string $case) => fn (Request $r) => (new TrainingController)->run($r, $case);

    Route::post('/sessions', $lab('authentication'))->middleware('throttle:5,1');
    Route::middleware(['auth:sanctum', 'active'])->group(function () use ($lab) {
        Route::post('/reports/inventory/preview', $lab('report'));
        Route::post('/suppliers/notes', $lab('supplier'));
        Route::post('/requests/inspection', $lab('request'));
        Route::post('/users/access', $lab('privilege'));
        Route::post('/documents/check', $lab('upload'));
        Route::post('/requests/approval', $lab('workflow'));
        Route::post('/materials/update-stock', $lab('material'));
        Route::post('/inventory/reservations', $lab('race'));
        Route::post('/audit-logs/events', $lab('logging'));
        Route::post('/admin/fixtures/reset', $lab('reset'));
    });
}
