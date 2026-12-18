<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Changelog;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > About: version, credits and the changelog. */
class AboutController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('settings/About', [
            'version' => config('app.version'),
            'releases' => Changelog::releases(),
        ]);
    }
}
