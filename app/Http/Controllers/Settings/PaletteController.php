<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Palette;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Settings > Appearance > Colours: the palette of the whole app, on the account. */
class PaletteController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(Palette::rules());

        $request->user()->forceFill([
            'palette' => Palette::normalize($data['palette'] ?? null),
        ])->save();

        return back();
    }
}
