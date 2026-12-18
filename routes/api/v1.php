<?php

use App\Http\Controllers\Api\V1\AlbumsController;
use App\Http\Controllers\Api\V1\AppearanceController;
use App\Http\Controllers\Api\V1\AppUpdatesController;
use App\Http\Controllers\Api\V1\CapabilitiesController;
use App\Http\Controllers\Api\V1\ChangesController;
use App\Http\Controllers\Api\V1\ContentController;
use App\Http\Controllers\Api\V1\DevicePairingController;
use App\Http\Controllers\Api\V1\DeviceSettingsController;
use App\Http\Controllers\Api\V1\FilesController;
use App\Http\Controllers\Api\V1\FoldersController;
use App\Http\Controllers\Api\V1\LinksController;
use App\Http\Controllers\Api\V1\LoginRequestsController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\NotFoundController;
use App\Http\Controllers\Api\V1\PeopleController;
use App\Http\Controllers\Api\V1\PhotoCleanupController;
use App\Http\Controllers\Api\V1\PhotoIntelController;
use App\Http\Controllers\Api\V1\PhotosController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SharedController;
use App\Http\Controllers\Api\V1\SharesController;
use App\Http\Controllers\Api\V1\StorageController;
use App\Http\Controllers\Api\V1\TrashController;
use App\Http\Controllers\Api\V1\TreeController;
use App\Http\Controllers\Api\V1\UploadsController;
use App\Http\Controllers\Api\V1\VersionsController;
use App\Http\Middleware\AuthenticateDevice;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mobile API, version 1
|--------------------------------------------------------------------------
|
| Loaded by App\Providers\ApiRouteServiceProvider under the prefix /api/v1
| and the name prefix "api.v1.", outside the web group: no session, no
| cookies, no CSRF. Every answer is JSON (errors through
| App\Support\ApiErrors), except the bytes of the byte endpoints. The
| contract for the app is docs/mobile-api.md; keep the two in step.
|
| JSON calls count against "device-api" (120 per minute per device), the
| byte endpoints against "device-transfer" (1200 per minute per device).
|
*/

Route::post('devices/pair', [DevicePairingController::class, 'store'])
    ->middleware('throttle:device-pair')
    ->name('devices.pair');

// No token: the app reads it before pairing. With a token the answer is
// the same (the token is not even looked at).
Route::get('capabilities', CapabilitiesController::class)
    ->middleware('throttle:capabilities')
    ->name('capabilities');

// A signed link (POST files/{file}/links) works without the token.
Route::get('signed/files/{file}/content', [ContentController::class, 'signed'])
    ->whereUuid('file')
    ->middleware(['signed:relative', 'throttle:device-signed'])
    ->name('signed.content');

Route::middleware([AuthenticateDevice::class, 'throttle:device-api'])->group(function () {
    Route::get('me', MeController::class)->name('me');

    Route::get('login-requests/pending', [LoginRequestsController::class, 'pending'])
        ->name('login-requests.pending');

    // Only by secret: the answer includes the match number.
    Route::get('login-requests/{loginRequest}', [LoginRequestsController::class, 'show'])
        ->where('loginRequest', '[A-Za-z0-9_-]{43}')
        ->name('login-requests.show');

    // {loginRequest} is the secret from the QR code or the request id.
    Route::post('login-requests/{loginRequest}/approve', [LoginRequestsController::class, 'approve'])
        ->where('loginRequest', '[A-Za-z0-9_-]{36,43}')
        ->middleware('throttle:device-approve')
        ->name('login-requests.approve');

    Route::post('login-requests/{loginRequest}/deny', [LoginRequestsController::class, 'deny'])
        ->where('loginRequest', '[A-Za-z0-9_-]{36,43}')
        ->middleware('throttle:device-approve')
        ->name('login-requests.deny');

    // ── The device ──────────────────────────────────────────────────────

    Route::patch('devices/current', [DevicePairingController::class, 'update'])
        ->name('devices.current.update');

    Route::delete('devices/current', [DevicePairingController::class, 'destroy'])
        ->name('devices.current.destroy');

    Route::get('devices/current/settings', [DeviceSettingsController::class, 'show'])
        ->name('devices.current.settings');

    Route::patch('devices/current/settings', [DeviceSettingsController::class, 'update'])
        ->name('devices.current.settings.update');

    Route::get('storage', StorageController::class)->name('storage');

    // ── Folders and files ───────────────────────────────────────────────

    Route::get('folders/{folder}/children', [FoldersController::class, 'children'])
        ->where('folder', 'root|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}')
        ->name('folders.children');

    Route::post('folders', [FoldersController::class, 'store'])->name('folders.store');
    Route::post('folders/ensure', [FoldersController::class, 'ensure'])->name('folders.ensure');

    // Literal paths before files/{file}: {file} only matches a uuid anyway.
    Route::post('files/move', [TreeController::class, 'move'])->name('files.move');
    Route::post('files/copy', [TreeController::class, 'copy'])->name('files.copy');
    Route::post('files/trash', [TrashController::class, 'trash'])->name('files.trash');
    Route::post('files/lookup', LookupController::class)->name('files.lookup');

    Route::get('files/{file}', [FilesController::class, 'show'])->whereUuid('file')->name('files.show');
    Route::get('files/{file}/text', [PhotoIntelController::class, 'text'])->whereUuid('file')->name('files.text');
    Route::patch('files/{file}', [FilesController::class, 'update'])->whereUuid('file')->name('files.update');
    Route::get('files/{file}/path', [FilesController::class, 'path'])->whereUuid('file')->name('files.path');

    Route::post('files/{file}/links', [LinksController::class, 'store'])->whereUuid('file')->name('files.links');

    Route::get('files/{file}/versions', [VersionsController::class, 'index'])->whereUuid('file')->name('files.versions');
    Route::post('files/{file}/versions/{version}/restore', [VersionsController::class, 'restore'])
        ->whereUuid(['file', 'version'])
        ->name('files.versions.restore');

    Route::get('files/{file}/shares', [SharesController::class, 'forFile'])->whereUuid('file')->name('files.shares');

    Route::get('copy-jobs', [TreeController::class, 'jobs'])->name('copy-jobs');
    Route::delete('copy-jobs/{job}', [TreeController::class, 'dismissJob'])->whereUuid('job')->name('copy-jobs.dismiss');

    // People sharing: what other accounts of the server shared with the user.
    Route::get('shared', [SharedController::class, 'index'])->name('shared');

    Route::get('search', [SearchController::class, 'search'])->name('search');
    Route::get('recent', [SearchController::class, 'recent'])->name('recent');
    Route::get('starred', [SearchController::class, 'starred'])->name('starred');

    Route::get('trash', [TrashController::class, 'index'])->name('trash');
    Route::delete('trash', [TrashController::class, 'empty'])->name('trash.empty');
    Route::post('trash/restore', [TrashController::class, 'restore'])->name('trash.restore');
    Route::post('trash/delete', [TrashController::class, 'delete'])->name('trash.delete');

    Route::get('changes', ChangesController::class)->name('changes');

    // The theme of the account (appearance_sync), shared with the web app.
    Route::get('appearance', [AppearanceController::class, 'show'])->name('appearance.show');
    Route::put('appearance', [AppearanceController::class, 'update'])->name('appearance.update');

    // ── Uploads (opening, checking, finishing, chunks and HEADs are in the
    // transfer group below: a camera backup opens one session per photo) ──

    Route::get('uploads/{upload}', [UploadsController::class, 'show'])->whereUuid('upload')->name('uploads.show');
    Route::delete('uploads/{upload}', [UploadsController::class, 'destroy'])->whereUuid('upload')->name('uploads.destroy');

    // ── Shares, photos, albums ──────────────────────────────────────────

    Route::get('shares', [SharesController::class, 'index'])->name('shares');
    Route::post('shares', [SharesController::class, 'store'])->name('shares.store');
    Route::patch('shares/{share}', [SharesController::class, 'update'])->whereUuid('share')->name('shares.update');
    Route::delete('shares/{share}', [SharesController::class, 'destroy'])->whereUuid('share')->name('shares.destroy');

    Route::get('photos', PhotosController::class)->name('photos');
    Route::get('photos/places', [PhotoIntelController::class, 'places'])->name('photos.places');
    Route::get('photos/map', [PhotoIntelController::class, 'map'])->name('photos.map');
    Route::get('photos/search', [PhotoIntelController::class, 'search'])->name('photos.search');
    Route::get('photos/auto-albums', [PhotoIntelController::class, 'autoAlbums'])->name('photos.auto');
    Route::get('photos/auto-albums/{key}/items', [PhotoIntelController::class, 'autoAlbumItems'])
        ->where('key', '[a-z]+_[A-Za-z0-9_\-]+')
        ->name('photos.auto.items');

    // Photo cleanup: bursts and similar shots (trashing goes through files/trash).
    Route::get('photos/bursts', [PhotoCleanupController::class, 'index'])->name('photos.bursts');
    Route::post('photos/bursts/dismiss', [PhotoCleanupController::class, 'dismiss'])->name('photos.bursts.dismiss');
    Route::post('photos/bursts/undismiss', [PhotoCleanupController::class, 'undismiss'])->name('photos.bursts.undismiss');

    // ── People (ML task "faces"; face pictures are in the transfer group) ─

    Route::get('people', [PeopleController::class, 'index'])->name('people');
    Route::post('people/merge', [PeopleController::class, 'merge'])->name('people.merge');
    Route::post('people/hide', [PeopleController::class, 'hide'])->name('people.hide');
    Route::get('people/{person}', [PeopleController::class, 'show'])->whereNumber('person')->name('people.show');
    Route::patch('people/{person}', [PeopleController::class, 'update'])->whereNumber('person')->name('people.update');
    Route::get('people/{person}/photos', [PeopleController::class, 'photos'])->whereNumber('person')->name('people.photos');
    Route::get('people/{person}/faces', [PeopleController::class, 'faces'])->whereNumber('person')->name('people.faces');
    Route::post('people/{person}/faces/move', [PeopleController::class, 'moveFaces'])->whereNumber('person')->name('people.faces.move');

    // ── App updates (the APK itself is in the transfer group below) ─────

    Route::get('app/android/latest', [AppUpdatesController::class, 'latest'])->name('app.android.latest');

    Route::get('albums', [AlbumsController::class, 'index'])->name('albums');
    Route::post('albums', [AlbumsController::class, 'store'])->name('albums.store');
    Route::patch('albums/{album}', [AlbumsController::class, 'update'])->whereUuid('album')->name('albums.update');
    Route::delete('albums/{album}', [AlbumsController::class, 'destroy'])->whereUuid('album')->name('albums.destroy');
    Route::get('albums/{album}/items', [AlbumsController::class, 'items'])->whereUuid('album')->name('albums.items');
    Route::post('albums/{album}/items', [AlbumsController::class, 'addItems'])->whereUuid('album')->name('albums.items.add');
    Route::post('albums/{album}/items/remove', [AlbumsController::class, 'removeItems'])->whereUuid('album')->name('albums.items.remove');
});

// Bytes: their own limiter. Registered after the JSON group: the HEAD
// route of an upload replaces the HEAD the GET route above would answer,
// so a HEAD is counted as a transfer.
Route::middleware([AuthenticateDevice::class, 'throttle:device-transfer'])->group(function () {
    Route::get('files/{file}/content', [ContentController::class, 'content'])
        ->whereUuid('file')
        ->name('files.content');

    Route::get('files/{file}/thumbnail', [ContentController::class, 'thumbnail'])
        ->whereUuid('file')
        ->name('files.thumbnail');

    Route::get('files/{file}/preview', [ContentController::class, 'preview'])
        ->whereUuid('file')
        ->name('files.preview');

    Route::get('files/{file}/versions/{version}/content', [VersionsController::class, 'content'])
        ->whereUuid(['file', 'version'])
        ->name('files.versions.content');

    Route::get('faces/{face}/picture', [PeopleController::class, 'picture'])
        ->whereNumber('face')
        ->name('faces.picture');

    Route::get('app/android/releases/{versionCode}/apk', [AppUpdatesController::class, 'apk'])
        ->where('versionCode', '[1-9][0-9]{0,9}')
        ->name('app.android.apk');

    // Opening a session per photo is part of a transfer: under the JSON
    // limit a camera backup of small photos was refused with 429 after
    // about 60 photos a minute.
    Route::post('uploads/check', [UploadsController::class, 'check'])->name('uploads.check');
    Route::post('uploads', [UploadsController::class, 'store'])->name('uploads.store');
    Route::post('uploads/{upload}/finalize', [UploadsController::class, 'finalize'])->whereUuid('upload')->name('uploads.finalize');

    Route::patch('uploads/{upload}', [UploadsController::class, 'append'])
        ->whereUuid('upload')
        ->name('uploads.append');

    Route::match(['HEAD'], 'uploads/{upload}', [UploadsController::class, 'head'])
        ->whereUuid('upload')
        ->name('uploads.head');
});

// Any other address under /api/v1: a JSON 404 with the usual shape, not
// the HTML "not found" page of the web application.
// A path that exists with other methods is a 405 with an Allow header.
Route::any('{path}', NotFoundController::class)->where('path', '.*')->name('not-found');
