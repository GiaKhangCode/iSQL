<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\AuthController;

Route::post('/login', [AuthController::class, 'login'])->name('login')->middleware('throttle:login');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:otp-send');
Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-check');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:otp-check');

// Không đặt auth:sanctum: token đã hết hạn hay bị thu hồi vẫn đăng xuất được, để cookie luôn được xóa.
Route::post('/logout', [AuthController::class, 'logout']);
// Không cần 'active': tài khoản bị khóa vẫn tự thu hồi được các phiên của mình.
Route::post('/logout-all', [AuthController::class, 'logoutAll'])->middleware('auth:sanctum');

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::patch('/me', [AuthController::class, 'updateMe']);
    Route::get('/permissions', \App\Http\Controllers\Auth\MyPermissionsController::class);
});
