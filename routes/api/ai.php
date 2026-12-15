<?php

use App\Http\Controllers\AiAdvisorController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->group(function () {
    Route::get('/ledgers/{id}/ai/insights', [AiAdvisorController::class, 'insights']);
});
