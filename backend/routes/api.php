<?php

use App\Http\Controllers\CismController;
use Illuminate\Support\Facades\Route;

Route::post('/login',[CismController::class,'login'])->middleware('throttle:login');
Route::middleware('auth:sanctum')->group(function(){
    Route::post('/logout',[CismController::class,'logout']); Route::get('/profile',[CismController::class,'profile']); Route::get('/dashboard',[CismController::class,'dashboard']);
    Route::get('/requests',[CismController::class,'requests']); Route::post('/requests',[CismController::class,'requestMaterial']); Route::get('/requests/{id}',[CismController::class,'detail']); Route::post('/requests/{id}/decision',[CismController::class,'decide']); Route::post('/requests/{id}/issue',[CismController::class,'issue']);
    Route::get('/{table}',[CismController::class,'index'])->whereIn('table',['materials','suppliers','material_requests','movements','documents','audit_logs','users']);
    Route::post('/{table}',[CismController::class,'store'])->whereIn('table',['materials','suppliers','users']); Route::put('/{table}/{id}',[CismController::class,'update'])->whereIn('table',['materials','suppliers','users']); Route::delete('/{table}/{id}',[CismController::class,'destroy'])->whereIn('table',['materials','suppliers','users']);
    Route::post('/movements',[CismController::class,'movement']); Route::post('/documents',[CismController::class,'upload']); Route::get('/documents/{id}/download',[CismController::class,'download']); Route::delete('/documents/{id}',[CismController::class,'removeDocument']); Route::get('/reports/inventory',[CismController::class,'report']);
});

if (config('app.training_routes_enabled') && ! app()->environment('production')) {
    require __DIR__.'/api-training.php';
}
