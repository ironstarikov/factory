<?php

use App\Http\Controllers\FactoryRequestIntakeController;
use App\Http\Controllers\FactoryRequestStatusController;
use App\Http\Middleware\AuthenticateIntake;
use Illuminate\Support\Facades\Route;

Route::post('factory-requests', [FactoryRequestIntakeController::class, 'store'])
    ->middleware(AuthenticateIntake::class)
    ->name('factory-requests.store');

// Read-only status of one request, behind the same shared secret as intake.
Route::get('factory-requests/{factoryRequest}', [FactoryRequestStatusController::class, 'show'])
    ->middleware(AuthenticateIntake::class)
    ->name('factory-requests.show');
