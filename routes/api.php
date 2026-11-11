<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/v1/health', fn () => ['status' => 'ok']);

Route::post('/v1/verify-signature', function (Request $request) {
    $publicKey = base64_decode($request->input('public_key'));
    $message = $request->input('message');
    $signature = base64_decode($request->input('signature'));

    // PHP has libsodium built-in. Verify the detached signature.
    $isValid = sodium_crypto_sign_verify_detached($signature, $message, $publicKey);

    return response()->json([
        'valid' => $isValid,
        'received_message' => $message,
    ]);
});

use App\Http\Controllers\AuthController;
use App\Http\Controllers\GroupController;

// Public routes
Route::post('/v1/register', [AuthController::class, 'register']);
Route::post('/v1/login', [AuthController::class, 'login']);

// Protected routes (Requires Login)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/v1/user', function (Request $request) {
        return $request->user();
    });
    
    Route::post('/v1/groups', [GroupController::class, 'store']);
});