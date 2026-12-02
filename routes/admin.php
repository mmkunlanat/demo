<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
|
| Organisation-wide administration of the vehicle booking system.
| Roles are mock data for now; add an authorization gate here once
| roles are stored in the database.
|
*/

Route::middleware(['auth', 'verified'])->prefix('admin')->name('admin.')->group(function () {
    Route::livewire('/', 'pages::admin.schedule')->name('schedule');
    Route::livewire('overview', 'pages::admin.dashboard')->name('dashboard');
    Route::livewire('bookings', 'pages::admin.bookings')->name('bookings');
    Route::livewire('vehicles', 'pages::admin.vehicles')->name('vehicles');
    Route::livewire('drivers', 'pages::admin.drivers')->name('drivers');
    Route::livewire('users', 'pages::admin.users')->name('users');
    Route::livewire('reports', 'pages::admin.reports')->name('reports');
    Route::livewire('settings', 'pages::admin.settings')->name('settings');
});
