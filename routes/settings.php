<?php

use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::get('settings/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('settings/password', [PasswordController::class, 'update'])->name('password.update');

    Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');
    Route::post('settings/security/2fa/start', [SecurityController::class, 'startTwoFactor'])->middleware('throttle:6,1')->name('security.2fa.start');
    Route::post('settings/security/2fa/confirm', [SecurityController::class, 'confirmTwoFactor'])->middleware('throttle:6,1')->name('security.2fa.confirm');
    Route::delete('settings/security/2fa', [SecurityController::class, 'disableTwoFactor'])->middleware('throttle:6,1')->name('security.2fa.disable');
    Route::post('settings/security/logout-others', [SecurityController::class, 'logoutOtherDevices'])->middleware('throttle:6,1')->name('security.logout-others');

    Route::get('settings/appearance', function () {
        return Inertia::render('settings/appearance');
    })->name('appearance');
});
