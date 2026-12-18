<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Appearance;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Settings > Appearance > Theme: saved on the account, followed by every client. */
class AppearanceController extends Controller
{
    public function update(Request $request): Response
    {
        $data = $request->validate(Appearance::rules());

        Appearance::save($request->user(), $data['appearance']);

        return response()->noContent();
    }
}
