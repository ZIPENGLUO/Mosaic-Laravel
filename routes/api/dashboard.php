<?php
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->group(function () {
    Route::get('/ledgers/{id}/dashboard', [DashboardController::class, 'show']);
    Route::get('/ledgers/{id}/calendar', [CalendarController::class, 'show']);
    Route::get('/ledgers/{id}/analytics', [AnalyticsController::class, 'show']);
});
