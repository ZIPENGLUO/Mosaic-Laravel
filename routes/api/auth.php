<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login']);
    Route::post('register', [AuthController::class, 'register']);
    Route::post('email-code/send', [AuthController::class, 'sendEmailCode'])->middleware('throttle:email-code-send');
    Route::post('login-by-code', [AuthController::class, 'loginByCode'])->middleware('throttle:email-code-login');
    Route::post('password/send-code', [AuthController::class, 'sendResetPasswordCode'])->middleware('throttle:email-code-send');
    Route::post('password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:email-code-login');

    Route::middleware('auth:api')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::put('me', [AuthController::class, 'updateProfile']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('refresh', [AuthController::class, 'refresh']);
    });
});
