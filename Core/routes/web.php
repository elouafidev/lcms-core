<?php

declare(strict_types=1);

use Core\Http\Controllers\Auth\TwoFactorAuthenticatedController;
use Core\Http\Controllers\Auth\TwoFactorSetupController;
use Core\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Public self-registration is disabled unless explicitly enabled (cms.auth.registration_enabled).
Auth::routes(['register' => (bool) config('cms.auth.registration_enabled', false)]);

// Two-Factor Authentication Challenge
Route::get('/login/2fa', [TwoFactorAuthenticatedController::class, 'create'])->name('2fa.challenge');
Route::post('/login/2fa', [TwoFactorAuthenticatedController::class, 'store'])->name('2fa.verify');

// Two-factor enrolment, where cms.auth.two_factor.required sends an account without 2FA (P9-T14).
// Kept under login/* so that maintenance mode never blocks it.
Route::get('/login/2fa/setup', [TwoFactorSetupController::class, 'create'])->name('2fa.setup');
Route::post('/login/2fa/setup', [TwoFactorSetupController::class, 'store'])->middleware('throttle:6,1')->name('2fa.setup.store');

Route::get('/admin/locale/{lang}', function (string $lang) {
    if (in_array($lang, ['fr', 'en'], true)) {
        session(['admin_locale' => $lang]);
    }

    return redirect()->back();
})->name('admin.locale');

Route::get('/locale/{lang}', function (string $lang) {
    if (in_array($lang, ['fr', 'en'], true)) {
        session(['admin_locale' => $lang]);
    }

    return redirect()->back();
})->name('locale.switch');

Route::get('/home', [HomeController::class, 'index'])->name('home');
