<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::delete('settings/profile', [ProfileController::class, 'destroy'])
    ->middleware(['auth', 'verified'])
    ->name('profile.destroy');

Route::middleware(['auth', 'verified.staff'])->group(function () {

    Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::post('settings/password/otp', [SecurityController::class, 'sendPasswordOtp'])
        ->middleware('throttle:password-otp')
        ->name('user-password.otp.send');

    Route::post('settings/password/otp/verify', [SecurityController::class, 'verifyPasswordOtp'])
        ->middleware('throttle:password-otp-verify')
        ->name('user-password.otp.verify');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');
});
