<?php

use App\Http\Controllers\Api\AnalysisController;
use App\Http\Controllers\Api\AnalyzeServiceRequestController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\ServiceRequestController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\RequestAttachmentController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])
    ->middleware('throttle:api-register');

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:api-login');

Route::middleware(['auth:sanctum', 'student'])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);
    Route::patch('/user', [AuthController::class, 'updateProfile'])
        ->middleware('throttle:api-profile-update');
    Route::put('/user/password', [AuthController::class, 'updatePassword'])
        ->middleware('throttle:api-password-update');
    Route::post('/uploads', [UploadController::class, 'store'])
        ->middleware('throttle:attachment-upload');
    Route::get('/departments', [DepartmentController::class, 'index']);
    Route::get('/requests', [ServiceRequestController::class, 'index']);
    Route::post('/requests/analyze', [AnalyzeServiceRequestController::class, 'store'])
        ->middleware('throttle:request-analyze');
    Route::post('/analyses/{id}/solved', [AnalysisController::class, 'solved'])
        ->whereNumber('id')
        ->middleware('throttle:analysis-solved');
    Route::get('/requests/{id}/attachment', [RequestAttachmentController::class, 'showForStudent'])
        ->whereNumber('id');
    Route::get('/requests/{id}', [ServiceRequestController::class, 'show'])
        ->whereNumber('id');
    Route::post('/requests', [ServiceRequestController::class, 'store'])
        ->middleware('throttle:service-request-create');
});
