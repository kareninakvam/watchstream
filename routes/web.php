<?php

use App\Http\Controllers\SimulatorController;
use App\Http\Middleware\EnsureAdministrator;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

if (app()->environment('local', 'testing')) {
    Route::post('/simulator', SimulatorController::class)->middleware('throttle:100,1')->block();
}

Route::get('/admin', function () {
    return response()->json(['application' => config('app.name')]);
})->middleware(EnsureAdministrator::class)->name('admin.index');
