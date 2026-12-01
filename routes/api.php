<?php

use App\Http\Controllers\Api\AttendanceWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/attendance-webhook', [AttendanceWebhookController::class, 'status'])
    ->name('api.attendance-webhook.status');

Route::post('/attendance-webhook', [AttendanceWebhookController::class, 'handle'])
    ->name('api.attendance-webhook');
