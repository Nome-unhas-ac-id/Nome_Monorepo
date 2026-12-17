<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AiKeyController;
use App\Http\Controllers\AiProviderController;
use App\Http\Controllers\LocalModelController;
use App\Http\Controllers\AudioProcessingController;
use App\Http\Controllers\MemoController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\AuthController;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Webhook dari Nome (tanpa login, diamankan middleware verify.webhook)
Route::post('/webhooks/nome-callback', [WebhookController::class, 'nomeCallback'])
    ->middleware('verify.webhook');

// Endpoint yang membutuhkan otentikasi (Sanctum)
Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('memos', MemoController::class);

    Route::post('/memos/{id}/upload-audio', [AudioProcessingController::class, 'upload']);
    Route::get('/memos/{id}/status', [AudioProcessingController::class, 'status']);
    Route::get('/ai/providers', [AiProviderController::class, 'index']);
    Route::get('/ai/keys', [AiKeyController::class, 'index']);
    Route::put('/ai/keys/{provider}', [AiKeyController::class, 'update'])->middleware('throttle:20,1');
    Route::delete('/ai/keys/{provider}', [AiKeyController::class, 'destroy']);
    Route::get('/ai/local-models', [LocalModelController::class, 'index']);
    Route::post('/ai/local-models', [LocalModelController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/memos/{id}/preview', [ExportController::class, 'preview']);
    Route::get('/memos/{id}/export/pdf', [ExportController::class, 'exportPdf']);
    Route::get('/memos/{id}/export/docx', [ExportController::class, 'exportDocx']);
    Route::get('/memos/{id}/export/md', [ExportController::class, 'exportMarkdown']);
    Route::get('/memos/{id}/export/txt', [ExportController::class, 'exportPlainText']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
    Route::put('/auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:password');
});

// Login (publik, dibatasi percobaannya)
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Registrasi (publik): dapat ditutup lewat .env, dan dibatasi per IP
Route::post('/auth/register', [AuthController::class, 'register'])->middleware(['registration.open', 'throttle:register']);