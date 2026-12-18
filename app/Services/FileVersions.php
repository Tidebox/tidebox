<?php

namespace App\Services;

use App\Models\File;
use App\Models\FileVersion;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The version history of a file as the web app (FileVersionsController)
 * and the mobile API (Api\V1\VersionsController) show it.
 */
class FileVersions
{
    /** Most versions listed at once (the totals still cover all of them). */
    public const LIST_MAX = 200;

    /**
     * {file, keep, min_interval, count, total_size, truncated, versions}
     * with versions newest first. $date formats the dates (the web sends
     * toISOString()).
     *
     * @param  (Closure(?DateTimeInterface): ?string)|null  $date
     * @return array<string, mixed>
     */
    public function payload(File $file, ?Closure $date = null): array
    {
        $date ??= static fn (?DateTimeInterface $value): ?string => $value === null ? null : Carbon::instance($value)->toISOString();

        $totals = FileVersion::query()
            ->where('file_id', $file->getKey())
            ->toBase()
            ->selectRaw('count(*) as aggregate_count, coalesce(sum(size), 0) as aggregate_size')
            ->first();

        $count = (int) ($totals->aggregate_count ?? 0);

        $versions = $file->versions()
            ->limit(self::LIST_MAX)
            ->get()
            ->map(fn (FileVersion $version): array => [
                'id' => $version->id,
                'version' => $version->version,
                'size' => (int) $version->size,
                'mime_type' => $version->mime_type,
                'sha256' => $version->sha256,
                // When that content was last modified; rows written before
                // the column existed fall back to when they were taken.
                'modified_at' => $date($version->modified_at ?? $version->created_at),
                'created_at' => $date($version->created_at),
            ])
            ->values()
            ->all();

        return [
            'file' => [
                'id' => $file->id,
                'name' => $file->name,
                'size' => (int) $file->size,
                'mime_type' => $file->mime_type,
                'modified_at' => $date($file->modified_at ?? $file->updated_at ?? $file->created_at),
                'is_trashed' => (bool) $file->is_trashed,
                'etag' => $file->etag(),
            ],
            'keep' => max(0, (int) config('tidebox.versions_keep')),
            'min_interval' => max(0, (int) config('tidebox.versions_min_interval')),
            'count' => $count,
            'total_size' => (int) ($totals->aggregate_size ?? 0),
            'truncated' => $count > count($versions),
            'versions' => $versions,
        ];
    }

    /**
     * "report.pdf" becomes "report (v3).pdf"; a dot-file or a name without
     * extension gets the marker at the end.
     */
    public static function downloadName(string $name, int $version): string
    {
        $dot = strrpos($name, '.');

        return $dot !== false && $dot > 0
            ? substr($name, 0, $dot)." (v{$version})".substr($name, $dot)
            : $name." (v{$version})";
    }

    /** Whether the bytes of a version are on the blob disk (unknown counts as present). */
    public function blobExists(?string $path): bool
    {
        if ($path === null || $path === '') {
            return false;
        }

        try {
            return File::storage()->exists($path);
        } catch (Throwable $e) {
            // Unknown is not missing: let the restore go ahead.
            report($e);

            return true;
        }
    }
}
