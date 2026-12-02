<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');

    Route::livewire('booker', 'pages::booker.index')->name('booker');
    Route::livewire('booker/create', 'pages::booker.create')->name('booker.create');

    Route::livewire('approver', 'pages::approver.index')->name('approver');
    Route::livewire('approver/schedules', 'pages::approver.schedules')
        ->middleware('can:review-vehicle-schedules')
        ->name('approver.schedules');

    Route::livewire('driver', 'pages::driver.index')->name('driver');
});

require __DIR__.'/settings.php';
require __DIR__.'/admin.php';
