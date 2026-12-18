<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Appearance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET|PUT /api/v1/appearance (appearance_sync): the theme of the account,
 * the same one the web app uses. "system" means each device follows its
 * own dark mode setting.
 */
class AppearanceController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['appearance' => Appearance::of($user) ?? 'system']);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(Appearance::rules());

        /** @var User $user */
        $user = $request->user();
        Appearance::save($user, $data['appearance']);

        return response()->json(['appearance' => $data['appearance']]);
    }
}
