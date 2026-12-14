<?php

use App\Http\Controllers\Api\AttendanceWebhookController;
use App\Http\Controllers\Api\HrEntitlementController;
use App\Http\Middleware\EnsureHrApiSecret;
use Illuminate\Support\Facades\Route;

Route::get('/attendance-webhook', [AttendanceWebhookController::class, 'status'])
    ->name('api.attendance-webhook.status');

Route::post('/attendance-webhook', [AttendanceWebhookController::class, 'handle'])
    ->name('api.attendance-webhook');

// Pulled by the HR system; requires HR_API_SECRET
Route::get('/hr/entitlements', [HrEntitlementController::class, 'index'])
    ->middleware(['throttle:60,1', EnsureHrApiSecret::class])
    ->name('api.hr.entitlements');
