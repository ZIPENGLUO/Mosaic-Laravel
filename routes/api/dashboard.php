<?php
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;
Route::get('/ledgers/{id}/dashboard', [DashboardController::class, 'show'])->middleware('auth:api');
