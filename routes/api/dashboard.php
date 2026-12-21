<?php
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CalendarEventController;
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->group(function () {
    Route::get('/ledgers/{id}/dashboard', [DashboardController::class, 'show']);
    Route::get('/ledgers/{id}/calendar', [CalendarController::class, 'show']);
    Route::post('/ledgers/{id}/calendar/events', [CalendarEventController::class, 'store']);
    Route::put('/ledgers/{id}/calendar/events/{eventId}', [CalendarEventController::class, 'update']);
    Route::delete('/ledgers/{id}/calendar/events/{eventId}', [CalendarEventController::class, 'destroy']);
    Route::get('/ledgers/{id}/analytics', [AnalyticsController::class, 'show']);
});
