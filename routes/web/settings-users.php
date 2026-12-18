<?php

use App\Http\Controllers\Settings\UserInvitesController;
use App\Http\Controllers\Settings\UsersController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
| Settings > Users: the accounts of the installation, invites, password
| reset links, roles, quotas, disabling and deleting. Admins only
| (Gate "admin", checked again in the controllers). The page and every
| action that changes an account or makes a link ask for a recent password
| confirmation like Security (an expired one leads to the confirmation
| form and back to the page; the action is not carried out). The status
| poll and revoking an invite do not.
*/
Route::middleware(['auth', 'verified', 'can:admin'])->group(function () {
    Route::get('settings/users/status', [UsersController::class, 'status'])
        ->middleware('throttle:60,1')
        ->name('settings.users.status');

    Route::delete('settings/users/invites/{invite}', [UserInvitesController::class, 'destroy'])
        ->whereUuid('invite')
        ->name('settings.users.invites.destroy');
});

Route::middleware(['auth', 'verified', 'can:admin', RequirePassword::class])->group(function () {
    Route::get('settings/users', [UsersController::class, 'index'])
        ->name('settings.users');

    Route::post('settings/users/invites', [UserInvitesController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('settings.users.invites.store');

    Route::post('settings/users/invites/{invite}/renew', [UserInvitesController::class, 'renew'])
        ->whereUuid('invite')
        ->middleware('throttle:20,1')
        ->name('settings.users.invites.renew');

    Route::put('settings/users/{user}/role', [UsersController::class, 'updateRole'])
        ->whereNumber('user')
        ->name('settings.users.role');

    Route::put('settings/users/{user}/quota', [UsersController::class, 'updateQuota'])
        ->whereNumber('user')
        ->name('settings.users.quota');

    Route::post('settings/users/{user}/disable', [UsersController::class, 'disable'])
        ->whereNumber('user')
        ->name('settings.users.disable');

    Route::post('settings/users/{user}/enable', [UsersController::class, 'enable'])
        ->whereNumber('user')
        ->name('settings.users.enable');

    Route::post('settings/users/{user}/password-link', [UsersController::class, 'passwordLink'])
        ->whereNumber('user')
        ->middleware('throttle:20,1')
        ->name('settings.users.password-link');

    Route::delete('settings/users/{user}', [UsersController::class, 'destroy'])
        ->whereNumber('user')
        ->name('settings.users.destroy');
});
