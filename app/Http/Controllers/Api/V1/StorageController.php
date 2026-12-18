<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\File;
use App\Services\StorageUsage;
use App\Support\QuotaGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/storage: the account's usage, quota and the room on the disk. */
class StorageController extends ApiController
{
    public function __invoke(Request $request, StorageUsage $usage): JsonResponse
    {
        $userId = $this->userId($request);
        $admin = (bool) $request->user()?->isAdmin();
        $used = File::storageUsed($userId);
        // The account's effective limit: its personal quota or what the
        // server allocation leaves it, whichever is smaller (0 = none).
        $quota = QuotaGuard::limit($userId);
        $breakdown = $usage->breakdown($userId);

        return response()->json([
            'used' => $used,
            'quota' => $quota,
            'available' => QuotaGuard::remaining($userId),
            'breakdown' => [
                'files' => $breakdown['files']['bytes'],
                'trash' => $breakdown['trash']['bytes'],
                'versions' => $breakdown['versions']['bytes'],
            ],
            // The server's disk: admins only (null for a member).
            'disk_free' => $admin ? $usage->diskFreeBytes() : null,
            'disk_reserve' => $admin ? $usage->diskReserve() : null,
            'files_without_checksum' => $usage->filesWithoutChecksum($userId),
        ]);
    }
}
