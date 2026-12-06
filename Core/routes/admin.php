<?php

declare(strict_types=1);

use Core\Http\Controllers\Admin\AdminThemeController;
use Core\Http\Controllers\Admin\AppearanceCustomizerController;
use Core\Http\Controllers\Admin\CoreUpdateController;
use Core\Http\Controllers\Admin\GeneralSettingsController;
use Core\Http\Controllers\Admin\PluginController;
use Core\Http\Controllers\Admin\RoleController;
use Core\Http\Controllers\Admin\SiteSettingsController;
use Core\Http\Controllers\Admin\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Administration Routes (ADR-0007)
|--------------------------------------------------------------------------
|
| Every route requires:
|   1. "auth"         : an authenticated session;
|   2. "admin.access" : an active account holding at least one RBAC permission;
|   3. "permission:*" : the fine-grained permission of the action.
| Code-executing operations (ZIP imports, Core update) additionally require
| the "super_admin" role.
|
*/

Route::middleware(['web', 'auth', 'admin.access'])->prefix('admin')->name('admin.')->group(function (): void {
    // Dashboard: redirects to the first area the user is allowed to see.
    Route::get('/', [PluginController::class, 'dashboard'])->name('dashboard');

    // Plugins management
    Route::middleware('permission:plugins.view')->group(function (): void {
        Route::get('/plugins', [PluginController::class, 'index'])->name('plugins.index');
        Route::get('/plugins/{id}', [PluginController::class, 'show'])->name('plugins.show');
    });
    Route::middleware('permission:plugins.manage')->group(function (): void {
        Route::post('/plugins/upload', [PluginController::class, 'upload'])->middleware('super_admin')->name('plugins.upload');
        Route::post('/plugins/{id}/enable', [PluginController::class, 'enable'])->name('plugins.enable');
        Route::post('/plugins/{id}/disable', [PluginController::class, 'disable'])->name('plugins.disable');
        Route::post('/plugins/{id}/install', [PluginController::class, 'install'])->name('plugins.install');
        Route::post('/plugins/{id}/uninstall', [PluginController::class, 'uninstall'])->name('plugins.uninstall');
        Route::post('/plugins/{id}/delete', [PluginController::class, 'delete'])->name('plugins.delete');
    });

    // Themes management
    Route::get('/themes', [AdminThemeController::class, 'index'])->middleware('permission:themes.view')->name('themes.index');
    Route::middleware('permission:themes.manage')->group(function (): void {
        Route::post('/themes/upload', [AdminThemeController::class, 'upload'])->middleware('super_admin')->name('themes.upload');
        Route::post('/themes/publish-all-assets', [AdminThemeController::class, 'publishAllAssets'])->name('themes.publish-all-assets');
        Route::post('/themes/{id}/activate', [AdminThemeController::class, 'activate'])->name('themes.activate');
        Route::post('/themes/deactivate', [AdminThemeController::class, 'deactivate'])->name('themes.deactivate');
        Route::post('/themes/{id}/publish-assets', [AdminThemeController::class, 'publishAssets'])->name('themes.publish-assets');
        Route::post('/themes/{id}/delete', [AdminThemeController::class, 'delete'])->name('themes.delete');
    });

    // Appearance customization (public CSS / JS / head tags)
    Route::prefix('appearance')->name('appearance.')->middleware('permission:appearance.customize')->group(function (): void {
        Route::get('/customize', [AppearanceCustomizerController::class, 'index'])->name('customize');
        Route::post('/customize', [AppearanceCustomizerController::class, 'update'])->name('customize.update');
    });

    // 1. General Settings (Profile & 2FA of the connected account)
    Route::prefix('settings/general')->name('settings.general')->group(function (): void {
        Route::get('/', [GeneralSettingsController::class, 'index'])->middleware('permission:settings.general.view');
        Route::middleware('permission:settings.general.manage')->group(function (): void {
            Route::put('/profile', [GeneralSettingsController::class, 'updateProfile'])->name('.profile');
            Route::put('/password', [GeneralSettingsController::class, 'updatePassword'])->name('.password');
            Route::post('/2fa/setup', [GeneralSettingsController::class, 'setup2fa'])->name('.2fa.setup');
            Route::post('/2fa/confirm', [GeneralSettingsController::class, 'confirm2fa'])->name('.2fa.confirm');
            Route::post('/2fa/disable', [GeneralSettingsController::class, 'disable2fa'])->name('.2fa.disable');
            Route::post('/sessions/logout-others', [GeneralSettingsController::class, 'logoutOtherDevices'])->name('.sessions.logout-others');
        });
    });

    // 2. Site Settings, Storage, Cache & SMTP
    Route::prefix('settings/site')->name('settings.site')->group(function (): void {
        Route::get('/', [SiteSettingsController::class, 'index'])->middleware('permission:settings.site.view');
        Route::middleware('permission:settings.site.manage')->group(function (): void {
            Route::post('/general', [SiteSettingsController::class, 'updateGeneral'])->name('.general');
            Route::post('/smtp', [SiteSettingsController::class, 'updateSmtp'])->name('.smtp');
            Route::post('/smtp/test', [SiteSettingsController::class, 'testSmtp'])->name('.smtp.test');
            Route::post('/storage/link', [SiteSettingsController::class, 'linkStorage'])->name('.storage.link');
            Route::post('/cache/clear', [SiteSettingsController::class, 'clearCache'])->name('.cache.clear');
        });
    });

    // 3. Roles & Permissions Management (RBAC)
    Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:settings.roles.view')->name('roles.index');
    Route::resource('roles', RoleController::class)->except(['index', 'show'])->middleware('permission:settings.roles.manage');

    // 4. Accounts / Users Management
    Route::get('/users', [UserController::class, 'index'])->middleware('permission:settings.users.view')->name('users.index');
    Route::resource('users', UserController::class)->except(['index', 'show', 'destroy'])->middleware('permission:settings.users.manage');
    Route::middleware('permission:settings.users.manage')->group(function (): void {
        Route::post('/users/{user}/toggle', [UserController::class, 'toggleStatus'])->name('users.toggle');
        Route::post('/users/{user}/revoke-sessions', [UserController::class, 'revokeSessions'])->name('users.revoke-sessions');
        Route::post('/users/{user}/reset-2fa', [UserController::class, 'reset2fa'])->name('users.reset-2fa');
    });

    // 5. Core ZIP Update Management
    Route::prefix('settings/update')->name('settings.update')->group(function (): void {
        Route::get('/', [CoreUpdateController::class, 'index'])->middleware('permission:settings.update.view');
        Route::post('/upload', [CoreUpdateController::class, 'upload'])
            ->middleware(['permission:settings.update.manage', 'super_admin'])
            ->name('.upload');
    });
});
