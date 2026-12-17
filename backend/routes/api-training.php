<?php

use App\Http\Controllers\TrainingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/sessions', fn (Request $request) => (new TrainingController)->run($request, 'authentication'))->middleware('throttle:20,1');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/reports/inventory/preview', fn (Request $request) => (new TrainingController)->run($request, 'report'));
    Route::post('/suppliers/notes', fn (Request $request) => (new TrainingController)->run($request, 'supplier'));
    Route::post('/requests/inspection', fn (Request $request) => (new TrainingController)->run($request, 'request'));
    Route::post('/users/access', fn (Request $request) => (new TrainingController)->run($request, 'privilege'));
    Route::post('/documents/check', fn (Request $request) => (new TrainingController)->run($request, 'upload'));
    Route::post('/requests/approval', fn (Request $request) => (new TrainingController)->run($request, 'workflow'));
    Route::post('/materials/update-stock', fn (Request $request) => (new TrainingController)->run($request, 'material'));
    Route::post('/inventory/reservations', fn (Request $request) => (new TrainingController)->run($request, 'race'));
    Route::post('/audit-logs/events', fn (Request $request) => (new TrainingController)->run($request, 'logging'));
    Route::post('/admin/fixtures/reset', fn () => (new TrainingController)->reset());
});
