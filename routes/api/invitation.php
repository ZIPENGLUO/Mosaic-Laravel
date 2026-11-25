<?php
use App\Http\Controllers\InvitationController;
use Illuminate\Support\Facades\Route;
Route::middleware('auth:api')->group(function () {
    Route::post('/ledgers/{id}/invitations', [InvitationController::class, 'store']);
    Route::post('/invitations/{id}/respond', [InvitationController::class, 'respond']);
    Route::get('/notifications', [InvitationController::class, 'notifications']);
    Route::post('/notifications/{id}/handle', [InvitationController::class, 'handle']);
    Route::put('/ledgers/{id}/members/{memberId}/role', [InvitationController::class, 'role']);
});
