<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\FileItem;
use App\Models\Device;
use App\Services\FileTree;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * GET/PATCH /api/v1/devices/current/settings: settings the app keeps on
 * the server (camera backup, offline folders), so the owner sees them in
 * the web app and a reinstalled app finds them again.
 *
 * PATCH is a JSON merge patch (RFC 7396) of the settings document: an
 * absent key is left alone, null removes it, objects are merged, anything
 * else replaces. camera_backup.folder_id is also kept as a real column
 * (devices.backup_folder_id), so a folder deleted for good turns the
 * setting into "missing".
 */
class DeviceSettingsController extends ApiController
{
    /** Largest stored document, in bytes of JSON. */
    public const MAX_BYTES = 16384;

    /** Most ids in offline_folders. */
    public const MAX_OFFLINE_FOLDERS = 500;

    /** Fields of camera_backup worked out by the server; never stored. */
    private const COMPUTED = ['folder_path', 'folder_status'];

    public function show(Request $request): JsonResponse
    {
        return response()->json(self::present($this->device($request)));
    }

    public function update(Request $request, FileTree $tree): JsonResponse
    {
        $patch = $request->isJson() ? $request->json()->all() : $request->all();

        if (! is_array($patch) || (array_is_list($patch) && $patch !== [])) {
            throw ValidationException::withMessages(['settings' => 'Send a JSON object (a merge patch of the settings).']);
        }

        $device = $this->device($request);
        $userId = $this->userId($request);

        $device = DB::transaction(function () use ($device, $patch, $tree, $userId): Device {
            /** @var Device $row */
            $row = Device::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();

            $settings = self::mergePatch(is_array($row->settings) ? $row->settings : [], $patch);
            $folderId = $row->backup_folder_id;

            if (is_array($patch['camera_backup'] ?? null) && array_key_exists('folder_id', $patch['camera_backup'])) {
                $chosen = $patch['camera_backup']['folder_id'];

                if ($chosen !== null && ! is_string($chosen)) {
                    throw ValidationException::withMessages(['camera_backup.folder_id' => 'The folder must be a folder id or null.']);
                }

                // A live folder of the account, else 422 parent_invalid.
                $folderId = $chosen === null ? null : $tree->resolveFolder($chosen, $userId)?->id;
            }

            if (is_array($settings['camera_backup'] ?? null)) {
                foreach (self::COMPUTED as $key) {
                    unset($settings['camera_backup'][$key]);
                }

                // The id as the database has it (a null in the patch
                // removed the key: no folder chosen).
                if (is_string($settings['camera_backup']['folder_id'] ?? null) && $folderId !== null
                    && strtolower($settings['camera_backup']['folder_id']) === strtolower($folderId)) {
                    $settings['camera_backup']['folder_id'] = $folderId;
                }
            }

            self::validate($settings);

            $row->forceFill([
                'settings' => $settings === [] ? null : $settings,
                'backup_folder_id' => $folderId,
                'settings_updated_at' => now(),
            ]);

            $row->timestamps = false;
            $row->save();

            return $row;
        });

        $request->attributes->set('device', $device);

        return response()->json(self::present($device));
    }

    /**
     * @return array{settings: array<string, mixed>|object, updated_at: ?string}
     */
    public static function present(Device $device): array
    {
        $settings = $device->settingsSummary();

        return [
            // An object even when empty.
            'settings' => $settings === [] ? (object) [] : $settings,
            'updated_at' => FileItem::date($device->settings_updated_at),
        ];
    }

    /**
     * RFC 7396: null removes a key, objects merge, anything else replaces.
     */
    private static function mergePatch(mixed $target, mixed $patch): mixed
    {
        if (! is_array($patch) || array_is_list($patch)) {
            return $patch;
        }

        if (! is_array($target) || (array_is_list($target) && $target !== [])) {
            $target = [];
        }

        foreach ($patch as $key => $value) {
            if ($value === null) {
                unset($target[$key]);
            } else {
                $target[$key] = self::mergePatch($target[$key] ?? null, $value);
            }
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $settings
     *
     * @throws ValidationException
     */
    private static function validate(array $settings): void
    {
        $errors = [];
        $backup = $settings['camera_backup'] ?? null;

        if ($backup !== null && ! is_array($backup)) {
            $errors['camera_backup'] = 'camera_backup must be an object.';
        } elseif (is_array($backup)) {
            foreach (['enabled', 'include_videos', 'wifi_only', 'charging_only'] as $flag) {
                if (array_key_exists($flag, $backup) && ! is_bool($backup[$flag])) {
                    $errors["camera_backup.{$flag}"] = "camera_backup.{$flag} must be true or false.";
                }
            }

            if (array_key_exists('subfolders', $backup) && ! in_array($backup['subfolders'], ['none', 'year_month'], true)) {
                $errors['camera_backup.subfolders'] = 'camera_backup.subfolders must be none or year_month.';
            }

            if (array_key_exists('on_conflict', $backup) && ! in_array($backup['on_conflict'], ['keep_both', 'skip'], true)) {
                $errors['camera_backup.on_conflict'] = 'camera_backup.on_conflict must be keep_both or skip.';
            }

            if (array_key_exists('status', $backup) && ! is_array($backup['status'])) {
                $errors['camera_backup.status'] = 'camera_backup.status must be an object.';
            }
        }

        $offline = $settings['offline_folders'] ?? null;

        if ($offline !== null) {
            if (! is_array($offline) || ! array_is_list($offline) || count($offline) > self::MAX_OFFLINE_FOLDERS) {
                $errors['offline_folders'] = 'offline_folders must be a list of at most '.self::MAX_OFFLINE_FOLDERS.' folder ids.';
            } else {
                foreach ($offline as $id) {
                    if (! is_string($id) || ! Str::isUuid($id)) {
                        $errors['offline_folders'] = 'offline_folders must hold folder ids.';

                        break;
                    }
                }
            }
        }

        if (strlen((string) json_encode($settings)) > self::MAX_BYTES) {
            $errors['settings'] = 'The settings may hold at most '.self::MAX_BYTES.' bytes of JSON.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
