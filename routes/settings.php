<?php

use App\Http\Controllers\DatabaseController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::livewire('settings/profile', 'pages::settings.profile')->name('profile.edit');
    Route::livewire('settings/appearance', 'pages::settings.appearance')->name('appearance.edit');
    Route::livewire('settings/security', 'pages::settings.security')->name('security.edit');
});

Route::middleware(['auth', 'can:manage-database'])->prefix('settings/database')
    ->controller(DatabaseController::class)->group(function () {
        Route::get('/', 'index')->name('database.index');
        Route::post('/', 'transfer')->middleware('throttle:10,1')->name('database.transfer');
    });
