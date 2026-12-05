<?php

use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\PinController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\TwoFactorAuthenticationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::get('/settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/settings/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::get('/settings/password', [PasswordController::class, 'edit'])->name('user-password.edit');
    Route::put('/settings/password', [PasswordController::class, 'update'])
        ->middleware('throttle:6,1')->name('user-password.update');
});

Route::middleware('auth')->group(function () {
    // Keamanan (D-10): the page itself asks for the password first, so every 2FA action that follows
    // runs inside the 3-hour confirmation window.
    Route::get('/settings/two-factor', [TwoFactorAuthenticationController::class, 'show'])
        ->middleware('password.confirm')->name('two-factor.show');

    Route::middleware('perm:approvals.give')->group(function () {
        Route::get('/settings/pin', [PinController::class, 'edit'])->name('pin.edit');
        Route::put('/settings/pin', [PinController::class, 'update'])->middleware('throttle:6,1')->name('pin.update');
    });
});
