<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Models\AppPassword;
use App\Models\Device;
use App\Models\User;
use App\Services\DevicePairingCodes;
use App\Support\FileName;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Pairing and unpairing a device.
 *
 * POST /api/v1/devices/pair trades a one-time code from the pairing QR
 * code (Settings > Connections > Devices) for a device token and a WebDAV
 * app password, both returned exactly once. DELETE /api/v1/devices/current
 * signs the calling device out for good.
 */
class DevicePairingController extends Controller
{
    public function __construct(private readonly DevicePairingCodes $codes) {}

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => ['required', 'string', 'max:128'],
            'name' => ['required', 'string', 'max:255'],
            'platform' => ['required', 'string', 'in:'.implode(',', Device::PLATFORMS)],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'code' => 'validation_failed',
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $name = self::cleanName((string) $request->input('name'));

        if ($name === '') {
            return response()->json([
                'code' => 'validation_failed',
                'message' => 'The name field is required.',
                'errors' => ['name' => ['The name field is required.']],
            ], 422);
        }

        $platform = (string) $request->input('platform');
        $code = (string) $request->input('code');

        // Check the limits before using the code up, so a full account does
        // not waste the code the owner just scanned.
        $userId = $this->codes->peek($code);
        $user = $userId === null ? null : User::query()->find($userId);

        if ($user === null) {
            return self::invalidCode();
        }

        if ($limit = $this->limitReached($user)) {
            return $limit;
        }

        if ($this->codes->consume($code) !== (int) $user->getKey()) {
            return self::invalidCode();
        }

        try {
            $result = DB::transaction(function () use ($user, $name, $platform): JsonResponse|array {
                // Serialises pairings and app password creations of one
                // account, so the limits cannot be passed by a race.
                User::query()->whereKey($user->getKey())->lockForUpdate()->first();

                if ($limit = $this->limitReached($user)) {
                    return $limit;
                }

                [$appPassword, $secret] = AppPassword::issue($user, $this->appPasswordName($user, $name));
                [$device, $token] = Device::issue($user, $name, $platform, $appPassword);

                return [$device, $token, $appPassword, $secret];
            });
        } catch (UniqueConstraintViolationException) {
            // Lost a race for the app password name against a request of the
            // same account. The code is used up; the owner shows a new one.
            return response()->json([
                'code' => 'pairing_conflict',
                'message' => 'Pairing collided with another change. Show a new pairing code and try again.',
            ], 409);
        }

        if ($result instanceof JsonResponse) {
            return $result;
        }

        [$device, $token, $appPassword, $secret] = $result;

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'device' => MeController::device($device),
            'webdav' => [
                'url' => url('/dav'),
                'username' => (string) $user->email,
                'password' => $secret,
                'app_password_id' => $appPassword->id,
            ],
            'user' => MeController::user($user),
            'server' => MeController::capabilities(),
        ], 201);
    }

    /**
     * PATCH /api/v1/devices/current {name}: rename the device (as shown in
     * Settings > Connections > Devices).
     */
    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $name = self::cleanName((string) $request->input('name'));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'The name field is required.']);
        }

        $device = AuthenticateDevice::device($request);
        $device->forceFill(['name' => $name])->save();

        return response()->json(['device' => MeController::device($device)]);
    }

    /**
     * DELETE /api/v1/devices/current: the app signs out. The token and the
     * WebDAV app password stop working at once.
     */
    public function destroy(Request $request): Response
    {
        AuthenticateDevice::device($request)->revoke();

        return response()->noContent();
    }

    private function limitReached(User $user): ?JsonResponse
    {
        if (Device::query()->where('user_id', $user->getKey())->active()->count() >= Device::MAX_PER_USER) {
            return response()->json([
                'code' => 'device_limit',
                'message' => 'The account already has the maximum number of paired devices. Remove one in Settings > Connections.',
            ], 409);
        }

        if ($user->appPasswords()->count() >= AppPassword::MAX_PER_USER) {
            return response()->json([
                'code' => 'app_password_limit',
                'message' => 'The account already has the maximum number of app passwords. Revoke one in Settings > Connections.',
            ], 409);
        }

        return null;
    }

    /**
     * The device name as the app password's name, made unique among the
     * account's app passwords: "Pixel 8", "Pixel 8 (2)", ...
     */
    private function appPasswordName(User $user, string $name): string
    {
        $taken = $user->appPasswords()->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $candidate = $name;
        $number = 2;

        while (in_array(mb_strtolower($candidate), $taken, true)) {
            $suffix = " ({$number})";
            $candidate = rtrim(mb_substr($name, 0, AppPassword::NAME_MAX - mb_strlen($suffix))).$suffix;
            $number++;
        }

        return $candidate;
    }

    /** One line of printable text in NFC, at most Device::NAME_MAX characters. */
    private static function cleanName(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = FileName::normalize($name);
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', ' ', $name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);

        return trim(mb_substr(trim($name), 0, Device::NAME_MAX));
    }

    private static function invalidCode(): JsonResponse
    {
        return response()->json([
            'code' => 'invalid_pairing_code',
            'message' => 'The pairing code is wrong, already used or expired. Show a new one in Settings > Connections.',
        ], 422);
    }
}
