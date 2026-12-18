<?php

use Illuminate\Support\Facades\Route;

// Tidebox has no landing page: the root address leads to the file manager
// (and from there to the sign-in form for a guest, which then returns to
// /files). Route::get on purpose, not Route::redirect: the latter registers
// every verb, OPTIONS included, and would answer the WebDAV root probe
// (OPTIONS /) with a redirect once routes are cached.
Route::get('/', fn () => redirect('/files'))->name('home');
