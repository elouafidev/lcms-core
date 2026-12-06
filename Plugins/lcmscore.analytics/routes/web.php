<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Plugins\Analytics\Http\Controllers\AdminAnalyticsController;

// Admin Analytics Routes
Route::prefix('admin/analytics')->middleware(['web', 'auth', 'admin.access'])->group(function (): void {
    Route::get('/', [AdminAnalyticsController::class, 'index'])->middleware('permission:analytics.view')->name('admin.analytics.index');
    Route::post('/clear', [AdminAnalyticsController::class, 'clear'])->middleware('permission:analytics.reset')->name('admin.analytics.clear');
});
