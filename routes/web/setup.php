<?php

use App\Http\Controllers\Auth\SetupController;
use Illuminate\Support\Facades\Route;

/*
| First run: the owner account is created in the browser from the link the
| installer prints (install/install.sh). Gone as soon as an account exists.
*/

Route::middleware(['guest', 'throttle:10,1'])->group(function () {
    Route::get('setup', [SetupController::class, 'show'])->name('setup');
    Route::post('setup', [SetupController::class, 'store'])->name('setup.store');
});
