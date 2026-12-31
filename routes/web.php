<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\SimulatorController;
use App\Http\Middleware\EnsureAdministrator;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

if (app()->environment('local', 'testing')) {
    Route::post('/simulator', SimulatorController::class)->middleware('throttle:100,1')->block();
}

Route::view('/admin/login', 'admin-login')->name('admin.login');
Route::post('/admin/login', [AdminController::class, 'login'])->middleware('throttle:5,1,admin-login');

Route::middleware(EnsureAdministrator::class)->group(function () {
    Route::get('/admin', [AdminController::class, 'index'])->name('admin.index');
    Route::post('/admin/logout', [AdminController::class, 'logout'])->name('admin.logout');
    Route::post('/admin/redemptions/{id}', [AdminController::class, 'resolve'])
        ->whereNumber('id')->name('admin.resolve');
});
