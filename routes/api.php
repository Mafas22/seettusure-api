<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\ContributionController;
use App\Http\Controllers\SettlementController;
use App\Http\Controllers\SimulationController;

Route::get('/v1/health', fn () => ['status' => 'ok']);

Route::post('/v1/verify-signature', function (Request $request) {
    $publicKey = base64_decode($request->input('public_key'));
    $message = $request->input('message');
    $signature = base64_decode($request->input('signature'));
    $isValid = sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
    return response()->json(['valid' => $isValid, 'received_message' => $message]);
});

Route::post('/v1/register', [AuthController::class, 'register']);
Route::post('/v1/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/v1/user', function (Request $request) {
        return $request->user();
    });
    
    Route::get('/v1/groups', [GroupController::class, 'index']);
    Route::post('/v1/groups', [GroupController::class, 'store']);
    Route::post('/v1/groups/join', [GroupController::class, 'join']); // NEW ROUTE
    Route::get('/v1/groups/{id}', [GroupController::class, 'show']);
    
    Route::post('/v1/groups/{id}/contributions', [ContributionController::class, 'store']);
    Route::get('/v1/groups/{id}/settle', [SettlementController::class, 'calculate']);
    Route::post('/v1/groups/{id}/simulate', [SimulationController::class, 'simulate']);
        // PDF Report Route
    Route::get('/v1/groups/{id}/report', [\App\Http\Controllers\ReportController::class, 'generatePdf']);
});