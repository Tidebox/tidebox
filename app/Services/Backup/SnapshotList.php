<?php

namespace App\Services\Backup;

/**
 * The backups each destination holds, as last seen there: work/snapshots/
 * <destination>.json, written after every backup and when the page that
 * recovers files asks for it. In Docker the web app cannot see the backup
 * disk, so it reads this instead of asking restic.
 */
final class SnapshotList
{
    /**
     * The full backups of a server among the snapshots of a repository,
     * newest first. One Tidebox made holds exactly the blob store and the
     * stage folder.
     *
     * @param  list<array{id: string, short_id: string, time: string, paths: list<string>}>  $snapshots
     * @return list<array{id: string, short_id: string, time: string, paths: list<string>, blobs: string, stage: string}>
     */
    public static function recognise(array $snapshots): array
    {
        $list = [];

        foreach ($snapshots as $snapshot) {
            $stage = null;
            $blobs = null;

            foreach ($snapshot['paths'] as $path) {
                if (str_ends_with($path, '/stage')) {
                    $stage = $path;
                } else {
                    $blobs = $path;
                }
            }

            if ($stage !== null && $blobs !== null && count($snapshot['paths']) === 2) {
                $list[] = $snapshot + ['blobs' => $blobs, 'stage' => $stage];
            }
        }

        usort($list, static fn (array $a, array $b): int => strcmp($b['time'], $a['time']));

        return $list;
    }

    /** @param  list<array{id: string, time: string, blobs: string, stage: string}>  $snapshots */
    public static function save(int $destinationId, array $snapshots): void
    {
        $file = self::file($destinationId, Workspace::ensure());
        $partial = $file.'.'.bin2hex(random_bytes(6));
        $json = json_encode([
            'at' => now('UTC')->toIso8601String(),
            'snapshots' => array_map(static fn (array $s): array => [
                'id' => $s['id'],
                'time' => $s['time'],
                'blobs' => $s['blobs'],
                'stage' => $s['stage'],
            ], $snapshots),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (@file_put_contents($partial, $json) !== strlen($json) || ! @rename($partial, $file)) {
            @unlink($partial);

            throw new ResticException(ResticException::FAILED, "The list of backups {$file} could not be written.");
        }
    }

    /**
     * What was last seen there, or null when nobody has looked yet.
     *
     * @return array{at: string, snapshots: list<array{id: string, time: string, blobs: string, stage: string}>}|null
     */
    public static function read(int $destinationId): ?array
    {
        $json = @file_get_contents(self::file($destinationId, Workspace::root()));
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) && is_array($data['snapshots'] ?? null) ? $data : null;
    }

    /** @return array{id: string, time: string, blobs: string, stage: string}|null */
    public static function find(int $destinationId, string $snapshotId): ?array
    {
        foreach (self::read($destinationId)['snapshots'] ?? [] as $snapshot) {
            if ($snapshot['id'] === $snapshotId) {
                return $snapshot;
            }
        }

        return null;
    }

    public static function forget(int $destinationId): void
    {
        @unlink(self::file($destinationId, Workspace::root()));
    }

    private static function file(int $destinationId, string $root): string
    {
        return $root.'/snapshots/'.$destinationId.'.json';
    }
}
