<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AppPassword;
use App\Models\Device;
use App\Models\User;
use App\Services\DevicePairingCodes;
use App\Support\QrCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings > Connections > Devices: the phones paired with the account,
 * pairing a new one with a QR code, and revoking.
 *
 * JSON endpoints used by the Devices section of the Connections page (the
 * page itself is rendered by AppPasswordsController). They sit behind the
 * same password confirmation as the page; when it has expired they answer
 * 423 and the page reloads into the confirmation form.
 */
class DevicesController extends Controller
{
    public function __construct(private readonly DevicePairingCodes $codes) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $devices = Device::query()
            ->where('user_id', $user->getKey())
            ->active()
            ->with('appPassword:id,user_id,name,hint,last_used_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Device $device): array => $device->toSummary() + [
                'camera_backup' => self::cameraBackup($device),
                'app_password' => $device->appPassword === null ? null : [
                    'id' => $device->appPassword->id,
                    'name' => $device->appPassword->name,
                    'hint' => $device->appPassword->hint,
                    'last_used_at' => $device->appPassword->last_used_at?->toIso8601String(),
                ],
            ])
            ->values()
            ->all();

        return response()->json([
            'devices' => $devices,
            'limit' => Device::MAX_PER_USER,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * A one-time pairing code for a new phone, as a QR code of
     * tidebox://pair?url=<this server>&code=<code>. Any earlier code of
     * the account stops working.
     */
    public function storePairing(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $active = Device::query()->where('user_id', $user->getKey())->active()->count();

        if ($active >= Device::MAX_PER_USER) {
            return response()->json([
                'code' => 'device_limit',
                'message' => 'The account already has the maximum number of paired devices.',
                'limit' => Device::MAX_PER_USER,
            ], 409);
        }

        if ($user->appPasswords()->count() >= AppPassword::MAX_PER_USER) {
            return response()->json([
                'code' => 'app_password_limit',
                'message' => 'The account already has the maximum number of app passwords; pairing creates one more.',
                'limit' => AppPassword::MAX_PER_USER,
            ], 409);
        }

        ['code' => $code, 'expires_at' => $expiresAt] = $this->codes->issue($user);

        $link = self::pairingLink($code);

        return response()->json([
            'code' => $code,
            'link' => $link,
            'server' => url('/'),
            // Cloudflare Access adds this header to every request it lets
            // through: the browser passed its sign-in, the app cannot.
            'behind_access' => $request->hasHeader('Cf-Access-Jwt-Assertion'),
            'qr' => QrCode::dataUri($link, 280),
            'expires_at' => date(DATE_ATOM, $expiresAt),
            'expires_in' => DevicePairingCodes::TTL,
        ], 201, ['Cache-Control' => 'no-store']);
    }

    /** The pairing dialog was closed: its code stops working. */
    public function destroyPairing(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->codes->revoke($user);

        return response()->json(['ok' => true]);
    }

    /** Revoke a device and the WebDAV app password issued with it. */
    public function destroy(Request $request, string $device): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $row = Device::query()
            ->whereKey($device)
            ->where('user_id', $user->getKey())
            ->active()
            ->first();

        if ($row === null) {
            return response()->json(['code' => 'device_not_found', 'message' => 'There is no such device.'], 404);
        }

        $row->revoke();

        return response()->json(['ok' => true, 'device' => $row->toSummary()]);
    }

    /**
     * The camera backup the app set up on the device, for the device list:
     * null when the app never set one up.
     *
     * @return array{enabled: bool, folder_id: ?string, folder_path: ?string, folder_status: ?string, last_success_at: ?string}|null
     */
    private static function cameraBackup(Device $device): ?array
    {
        $backup = $device->settingsSummary()['camera_backup'] ?? null;

        if (! is_array($backup)) {
            return null;
        }

        $status = is_array($backup['status'] ?? null) ? $backup['status'] : [];
        $lastSuccess = $status['last_success_at'] ?? null;

        return [
            'enabled' => (bool) ($backup['enabled'] ?? false),
            'folder_id' => is_string($backup['folder_id'] ?? null) ? $backup['folder_id'] : null,
            'folder_path' => is_string($backup['folder_path'] ?? null) ? $backup['folder_path'] : null,
            'folder_status' => is_string($backup['folder_status'] ?? null) ? $backup['folder_status'] : null,
            'last_success_at' => is_string($lastSuccess) && $lastSuccess !== '' ? $lastSuccess : null,
        ];
    }

    /**
     * tidebox://pair?url=<base url>&code=<code>, the format documented in
     * docs/mobile-api.md.
     */
    public static function pairingLink(string $code): string
    {
        return 'tidebox://pair?'.http_build_query([
            'url' => rtrim(url('/'), '/'),
            'code' => $code,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
