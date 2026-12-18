<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\File;
use App\Services\StorageUsage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/storage: the account's usage, quota and the room on the disk. */
class StorageController extends ApiController
{
    public function __invoke(Request $request, StorageUsage $usage): JsonResponse
    {
        $userId = $this->userId($request);
        $used = File::storageUsed($userId);
        $quota = max(0, (int) config('tidebox.storage_quota'));
        $breakdown = $usage->breakdown($userId);

        return response()->json([
            'used' => $used,
            'quota' => $quota,
            'available' => $quota > 0 ? max(0, $quota - $used) : null,
            'breakdown' => [
                'files' => $breakdown['files']['bytes'],
                'trash' => $breakdown['trash']['bytes'],
                'versions' => $breakdown['versions']['bytes'],
            ],
            'disk_free' => $usage->diskFreeBytes(),
            'disk_reserve' => $usage->diskReserve(),
            'files_without_checksum' => $usage->filesWithoutChecksum($userId),
        ]);
    }
}
