<?php

use App\Http\Controllers\FactoryRequestIntakeController;
use App\Http\Middleware\AuthenticateIntake;
use Illuminate\Support\Facades\Route;

Route::post('factory-requests', [FactoryRequestIntakeController::class, 'store'])
    ->middleware(AuthenticateIntake::class)
    ->name('factory-requests.store');
