<?php

namespace App\Services\Alerts;

use App\Services\StorageUsage;
use App\Support\StorageAllocation;

/**
 * The room left on the server's disk and in the space given to Tidebox.
 *
 * Low is less than tidebox.alerts.low_space_bytes (20 GB; 0: never), or
 * less than a tenth of the whole where that is smaller. On the disk it is
 * at least twice what Tidebox always leaves free, because uploads stop
 * there. It is fine again a quarter above that, so that a server on the
 * edge does not write every hour.
 */
final class SpaceReadings
{
    private const SHARE = 0.10;

    private const FINE_AGAIN = 1.25;

    public function __construct(private readonly StorageUsage $usage) {}

    /** @return list<Reading> */
    public function read(): array
    {
        $space = StorageAllocation::current();

        $disk = $space['diskFree'] === null || ! $space['diskTotal']
            ? Reading::unknown('space:disk', 'space_disk')
            : $this->reading('disk', $space['diskFree'], $space['diskTotal'], 2 * $this->usage->diskReserve());

        // Without an allocation only the disk limits Tidebox.
        return $space['quota'] <= 0 ? [$disk] : [
            $disk,
            $this->reading('allocation', max(0, $space['quota'] - $space['used']), $space['quota']),
        ];
    }

    private function reading(string $what, int $free, int $total, int $atLeast = 0): Reading
    {
        $key = "space:{$what}";
        $kind = "space_{$what}";
        $data = ['free' => $free, 'total' => $total];
        $limit = max(0, (int) config('tidebox.alerts.low_space_bytes'));
        $low = $limit === 0 ? 0 : (int) max(min($limit, $total * self::SHARE), $atLeast);

        return match (true) {
            $free < $low => Reading::problem($key, $kind, $data),
            $free >= $low * self::FINE_AGAIN => Reading::ok($key, $kind, $data),
            default => Reading::unknown($key, $kind),
        };
    }
}
