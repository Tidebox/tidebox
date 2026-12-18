<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Models\Device;
use App\Models\LoginRequest;
use App\Models\User;
use App\Services\DevicePairingCodes;
use App\Services\QuickLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * GET /api/v1/me: who the token belongs to, which device it is, and what
 * the server offers. The app calls it at start-up to check its token.
 */
class MeController extends Controller
{
    /** Version of this API; bumped only for incompatible changes. */
    public const API_VERSION = 1;

    /**
     * Additive revision of version 1: 1 = pairing, me and quick sign-in;
     * 2 = the file API, uploads with the device token, the changes feed,
     * shares, albums, device settings and capabilities; 3 = people and
     * photo cleanup (bursts).
     */
    public const API_REVISION = 3;

    /** Version of the resumable upload protocol (POST/PATCH /uploads). */
    public const UPLOAD_PROTOCOL_VERSION = 1;

    public function __invoke(Request $request): JsonResponse
    {
        $device = AuthenticateDevice::device($request);

        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'user' => self::user($user),
            'device' => self::device($device),
            'server' => self::capabilities(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function user(User $user): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function device(Device $device): array
    {
        return $device->toSummary() + [
            'webdav_password' => $device->app_password_id !== null,
            'settings' => DeviceSettingsController::present($device)['settings'],
        ];
    }

    /**
     * What the server offers, so the app can adapt to older or newer
     * servers without guessing.
     *
     * @return array<string, mixed>
     */
    public static function capabilities(): array
    {
        $davUrl = url('/dav');

        return [
            'name' => (string) config('app.name'),
            'base_url' => rtrim(url('/'), '/'),
            'api_version' => self::API_VERSION,
            'api_revision' => self::API_REVISION,
            'capabilities_url' => route('api.v1.capabilities', [], false),
            'webdav' => [
                'url' => $davUrl,
                'enabled' => (bool) config('tidebox.dav.enabled', true) && Route::has('dav'),
            ],
            'uploads' => [
                'protocol_version' => self::UPLOAD_PROTOCOL_VERSION,
                'url' => url('/api/v1/uploads'),
                'available' => Route::has('api.v1.uploads.store'),
                // The protocol accepts the device token (from revision 2).
                'device_token' => true,
                'chunk_size' => (int) config('tidebox.upload_chunk_size', 16 * 1024 * 1024),
                'max_chunk_size' => (int) config('tidebox.upload_max_chunk', 32 * 1024 * 1024),
            ],
            'quick_login' => [
                'enabled' => QuickLogin::enabled(),
                'ttl_seconds' => LoginRequest::TTL,
            ],
            'pairing' => [
                'code_ttl_seconds' => DevicePairingCodes::TTL,
            ],
        ];
    }
}
