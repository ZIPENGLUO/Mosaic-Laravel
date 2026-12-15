<?php

use App\Http\Controllers\BudgetController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->group(function () {
    Route::get('/ledgers/{id}/budgets', [BudgetController::class, 'index']);
    Route::post('/ledgers/{id}/budgets', [BudgetController::class, 'upsert']);
    Route::delete('/ledgers/{id}/budgets/{budgetId}', [BudgetController::class, 'destroy']);
});
