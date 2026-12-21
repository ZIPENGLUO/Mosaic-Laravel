<?php

use App\Http\Controllers\RecurringRuleController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->group(function () {
    Route::get('/ledgers/{id}/recurring-rules', [RecurringRuleController::class, 'index']);
    Route::post('/ledgers/{id}/recurring-rules', [RecurringRuleController::class, 'store']);
    Route::put('/ledgers/{id}/recurring-rules/{ruleId}', [RecurringRuleController::class, 'update']);
    Route::delete('/ledgers/{id}/recurring-rules/{ruleId}', [RecurringRuleController::class, 'destroy']);
    Route::post('/ledgers/{id}/recurring-rules/{ruleId}/run-now', [RecurringRuleController::class, 'runNow']);
});
