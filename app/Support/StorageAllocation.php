<?php

namespace App\Support;

use App\Models\File;
use App\Services\StorageUsage;

/**
 * Settings > Storage > Space for Tidebox: how much of the server's disk
 * Tidebox may use, every account together (tidebox.storage_quota, saved by
 * ServerSettings over the TIDEBOX_STORAGE_QUOTA env value). An admin
 * chooses it, in whole GiB: never below what all accounts already store,
 * never so high that the disk would have less than MARGIN free (owner
 * decision 2026-12-18: Tidebox never gets the whole disk).
 */
final class StorageAllocation
{
    public const GIB = 1024 ** 3;

    /** Left free on the disk whatever the allocation. */
    public const MARGIN = 10 * self::GIB;

    /**
     * @return array{quota: int, used: int, diskTotal: int|null, diskFree: int|null, margin: int, min: int, max: int|null}
     */
    public static function current(): array
    {
        $usage = app(StorageUsage::class);
        // Every account counts: the allocation is shared (QuotaGuard).
        $used = File::totalStorageUsed();
        $free = $usage->diskFreeBytes();
        $min = max(1, (int) ceil($used / self::GIB)) * self::GIB;

        // What is stored already sits on the disk: the most Tidebox can get
        // is that plus the free space, minus the margin.
        $max = $free === null
            ? null
            : max($min, intdiv($used + max(0, $free - self::MARGIN), self::GIB) * self::GIB);

        return [
            'quota' => max(0, (int) config('tidebox.storage_quota')),
            'used' => $used,
            'diskTotal' => $usage->diskTotalBytes(),
            'diskFree' => $free,
            'margin' => self::MARGIN,
            'min' => $min,
            'max' => $max,
        ];
    }
}
