<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TransferController;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/transfers', [TransferController::class, 'store']);
Route::get('/stations/{station_id}/summary', [TransferController::class, 'summary']);