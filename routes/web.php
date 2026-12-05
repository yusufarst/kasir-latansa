<?php

/*
 * Route registry of contracts/actions.json. Each route carries its contract
 * permission string through the perm middleware (or auth/guest/public);
 * FT-CONTRACT-01 compares this file's result with the contract.
 */

use App\Http\Controllers\Auth\RequiredPasswordController;
use App\Http\Controllers\BrandLogoController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\VersionController;
use Illuminate\Support\Facades\Route;

Route::get('/version', VersionController::class)->name('version');
Route::get('/media/brand/{variant}', BrandLogoController::class)
    ->whereIn('variant', ['lockup', 'mark'])->withoutMiddleware(['web'])->name('brand.logo');

Route::middleware('auth')->group(function () {
    Route::get('/', LandingController::class)->name('landing');

    Route::get('/password/required', [RequiredPasswordController::class, 'edit'])->name('password.required.edit');
    Route::put('/password/required', [RequiredPasswordController::class, 'update'])
        ->middleware('throttle:6,1')->name('password.required.update');

    Route::get('/search', SearchController::class)->middleware('throttle:search')->name('search');
});

require __DIR__.'/auth.php';
require __DIR__.'/settings.php';
