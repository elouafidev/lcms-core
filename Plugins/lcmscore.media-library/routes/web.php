<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Plugins\MediaLibrary\Http\Controllers\MediaController;

Route::middleware(['web', 'auth', 'admin.access', 'permission:media.manage'])->prefix('admin/media')->group(function (): void {
    Route::get('/', [MediaController::class, 'index'])->name('admin.media.index');
    Route::post('/', [MediaController::class, 'upload'])->name('admin.media.store');
    Route::post('/upload', [MediaController::class, 'upload'])->name('admin.media.upload');
    Route::get('/{id}', [MediaController::class, 'show'])->name('admin.media.show');
    Route::put('/{id}', [MediaController::class, 'update'])->name('admin.media.update');
    Route::delete('/{id}', [MediaController::class, 'destroy'])->name('admin.media.destroy');
});
