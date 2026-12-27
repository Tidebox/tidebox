<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What another service knew about a photo or video: written by an import
 * (App\Services\Import\PhotoInformation), used by App\Services\MediaMetadata
 * for the date and App\Services\MediaInspection for the place.
 *
 * source_path is the content (files.disk_path) a row is about. A file has
 * one for each content it had since then, so that an older version that
 * comes back finds its own. "loose" ones only fill gaps: they were known
 * about the content before it, or about the photo it was made from.
 *
 * @property int $id
 * @property string $file_id
 * @property string $source
 * @property string $source_path
 * @property bool $loose
 * @property Carbon|null $taken_at
 * @property float|null $gps_lat
 * @property float|null $gps_lng
 * @property float|null $gps_alt
 * @property string|null $description
 */
class MediaFacts extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'media_facts';

    protected $guarded = [];

    protected $casts = [
        'loose' => 'boolean',
        'taken_at' => 'datetime',
        'gps_lat' => 'float',
        'gps_lng' => 'float',
        'gps_alt' => 'float',
    ];

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class, 'file_id');
    }

    /** What is known about the content the file has now. */
    public static function of(File $file): ?self
    {
        return self::choose(self::query()->where('file_id', $file->getKey())->get(), $file->disk_path);
    }

    /**
     * The row about this content, else the newest about another one.
     *
     * @param  Collection<int, self>  $rows  of one file
     */
    public static function choose(Collection $rows, ?string $path): ?self
    {
        return $rows->firstWhere('source_path', $path) ?? $rows->sortByDesc('id')->first();
    }

    /** Whether it was said of this very content; anything else only fills gaps. */
    public function isAbout(?string $path): bool
    {
        return ! $this->loose && $this->source_path === $path;
    }

    /**
     * A file gets new content (saved over, a restored version): what was
     * known about the content before goes along, to fill gaps. Inside the
     * caller's transaction, before the file changes.
     */
    public static function follow(string $file, ?string $was, string $path): void
    {
        $rows = self::query()->where('file_id', $file)->get();

        // The content before may come back too, when others were known since.
        foreach ($rows->isEmpty() ? [] : array_filter([$was, $path]) as $content) {
            if (! $rows->contains('source_path', $content)) {
                self::query()->insertOrIgnore(self::row($file, $content, self::choose($rows, $was), true));
            }
        }
    }

    /**
     * Give copies the facts of their originals. Inside the caller's
     * transaction. was and path are the content of the original and of the
     * copy; date_only is for a copy in another account.
     *
     * @param  list<array{from: string, was: string|null, to: string, path: string|null, date_only: bool}>  $copies
     */
    public static function copy(array $copies): void
    {
        foreach (array_chunk($copies, 500) as $chunk) {
            $facts = self::query()->whereIn('file_id', array_unique(array_column($chunk, 'from')))->get()->groupBy('file_id');
            $there = self::query()->whereIn('file_id', array_unique(array_column($chunk, 'to')))->distinct()->pluck('file_id')->flip();
            $rows = [];

            foreach ($chunk as $copy) {
                $its = isset($facts[$copy['from']]) ? self::choose($facts[$copy['from']], $copy['was']) : null;

                if ($its !== null && $copy['date_only']) {
                    $its = $its->taken_at === null ? null : $its->replicate(['gps_lat', 'gps_lng', 'gps_alt', 'description']);
                }

                // Without facts too: what is known about the content that a
                // copy replaced is not about this one.
                if ($its !== null || $there->has($copy['to'])) {
                    $rows[] = self::row($copy['to'], (string) $copy['path'], $its, $its !== null && ! $its->isAbout($copy['was']));
                }
            }

            self::replaceRows($rows);
        }
    }

    /**
     * $to has the content of $from now, and gets its history. Inside the
     * caller's transaction.
     */
    public static function handOver(File $from, File $to): void
    {
        $path = (string) $from->disk_path;
        $rows = self::query()->where('file_id', $from->getKey())->get();

        if ($rows->isEmpty() && self::query()->where('file_id', $to->getKey())->doesntExist()) {
            return;
        }

        $its = self::choose($rows, $path);
        $row = self::row((string) $to->getKey(), $path, $its, $its !== null && ! $its->isAbout($path));
        self::query()->where('file_id', $to->getKey())->whereIn('source_path', $rows->pluck('source_path')->all())->delete();
        self::query()->where('file_id', $from->getKey())->update(['file_id' => $to->getKey()]);
        self::replaceRows([$row]);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private static function replaceRows(array $rows): void
    {
        self::query()->whereIn('file_id', array_unique(array_column($rows, 'file_id')))->whereIn('source_path', array_column($rows, 'source_path'))->delete();
        self::query()->insert($rows);
    }

    /** @return array<string, mixed> */
    private static function row(string $file, string $path, ?self $facts = null, bool $loose = false): array
    {
        return [
            'file_id' => $file,
            'source' => $facts->source ?? '',
            'source_path' => $path,
            'loose' => $loose,
            'taken_at' => $facts?->taken_at,
            'gps_lat' => $facts?->gps_lat,
            'gps_lng' => $facts?->gps_lng,
            'gps_alt' => $facts?->gps_alt,
            'description' => $facts?->description,
            'created_at' => now(),
        ];
    }

    public function hasPlace(): bool
    {
        return $this->gps_lat !== null && $this->gps_lng !== null;
    }
}
