<?php

use App\Http\Controllers\OcrController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->group(function () {
    Route::get('/ledgers/{id}/ocr/drafts', [OcrController::class, 'drafts']);
    Route::post('/ledgers/{id}/ocr/upload', [OcrController::class, 'upload']);
    Route::post('/ledgers/{id}/ocr/{attachmentId}/reparse', [OcrController::class, 'reparse']);
    Route::post('/ledgers/{id}/ocr/{attachmentId}/confirm', [OcrController::class, 'confirm']);
    Route::delete('/ledgers/{id}/ocr/{attachmentId}', [OcrController::class, 'destroy']);
    Route::get('/ledgers/{id}/attachments/{attachmentId}/file', [OcrController::class, 'file']);
});
