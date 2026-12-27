<?php

namespace App\Models;

use App\Services\Import\ArchiveLayout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An import of archives into an account (App\Services\Import).
 *
 * status: checking while the archives are read (nothing is written to the
 * account); ready when somebody can decide; running while files are stored;
 * stopped when it can go on (somebody stopped it, or error_code says what
 * is in the way); done; failed when none of the archives can be read.
 *
 * @property string $id
 * @property int $user_id
 * @property string $source zip | google | icloud
 * @property string $status
 * @property string $runner queue | console
 * @property string $target
 * @property array<string, mixed> $options
 * @property string $ticket
 * @property Carbon|null $queued_at
 * @property Carbon|null $step_started_at
 * @property Carbon|null $heartbeat_at
 * @property int $crashes
 * @property int $crashed_entries
 * @property int $files_total
 * @property int $bytes_total
 * @property int $files_likely
 * @property int $bytes_likely
 * @property int $files_ignored
 * @property int $files_stored
 * @property int $files_known
 * @property int $files_failed
 * @property int $bytes_done
 * @property int $bytes_stored
 * @property int $bytes_current
 * @property string|null $current
 * @property string|null $error_code
 * @property string|null $error
 * @property array<string, mixed>|null $found counts of a photo library (App\Services\Import\ExportLibrary) and, at the end, what came of it (foundAtTheEnd())
 * @property int $arranged steps of ExportLibrary::arrange() that are done
 * @property Carbon|null $checked_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class Import extends Model
{
    use HasUuids;

    public const ZIP = 'zip';

    public const GOOGLE = 'google';

    public const ICLOUD = 'icloud';

    public const SOURCES = [self::ZIP, self::GOOGLE, self::ICLOUD];

    public const CHECKING = 'checking';

    public const READY = 'ready';

    public const RUNNING = 'running';

    public const STOPPED = 'stopped';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** Somebody is at work on it, or should be. */
    public const ACTIVE = [self::CHECKING, self::RUNNING];

    /** Seconds without a sign of life after which nobody waits for a step. */
    private const SILENCE = 60;

    public const QUEUE = 'queue';

    public const CONSOLE = 'console';

    protected $fillable = [
        'user_id', 'source', 'status', 'runner', 'target', 'options', 'ticket',
        'queued_at', 'step_started_at', 'heartbeat_at', 'crashes', 'crashed_entries',
        'files_total', 'bytes_total', 'files_likely', 'bytes_likely', 'files_ignored',
        'files_stored', 'files_known', 'files_failed', 'bytes_done', 'bytes_stored', 'bytes_current', 'current',
        'error_code', 'error', 'found', 'checked_at', 'started_at', 'finished_at',
    ];

    protected $hidden = ['ticket'];

    protected $casts = [
        'user_id' => 'integer',
        'options' => 'array',
        'found' => 'array',
        'arranged' => 'integer',
        'queued_at' => 'datetime',
        'step_started_at' => 'datetime',
        'heartbeat_at' => 'datetime',
        'crashes' => 'integer',
        'crashed_entries' => 'integer',
        'files_total' => 'integer',
        'bytes_total' => 'integer',
        'files_likely' => 'integer',
        'bytes_likely' => 'integer',
        'files_ignored' => 'integer',
        'files_stored' => 'integer',
        'files_known' => 'integer',
        'files_failed' => 'integer',
        'bytes_done' => 'integer',
        'bytes_stored' => 'integer',
        'bytes_current' => 'integer',
        'checked_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function archives(): HasMany
    {
        return $this->hasMany(ImportArchive::class)->orderBy('position');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(ImportEntry::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** Leave out photos and videos whose content the account already has. */
    public function skipsKnownMedia(): bool
    {
        return (bool) ($this->options['skip_known_media'] ?? false);
    }

    /** Also take the photos the service keeps out of sight: in its archive (Google), hidden (iCloud). */
    public function takesArchived(): bool
    {
        return (bool) ($this->options['archived_photos'] ?? true);
    }

    /** Make the albums of a photo library. */
    public function takesAlbums(): bool
    {
        return (bool) ($this->options['albums'] ?? true);
    }

    /** Give photos their star and their description. */
    public function takesFavourites(): bool
    {
        return (bool) ($this->options['favourites'] ?? true);
    }

    /**
     * The counts of what the archives hold, from the rows.
     *
     * @return array<string, int>
     */
    public function countFiles(): array
    {
        $files = fn () => $this->entries()->where('kind', ImportEntry::FILE)->where('state', '!=', ImportEntry::SKIPPED);

        return [
            'files_total' => $files()->count(),
            'files_failed' => $files()->where('state', ImportEntry::FAILED)->count(),
            'bytes_total' => (int) $files()->where('state', '!=', ImportEntry::FAILED)->sum('size'),
            'files_likely' => $files()->where('likely', true)->count(),
            'bytes_likely' => (int) $files()->where('likely', true)->sum('size'),
        ];
    }

    /**
     * `found` with what is known only when the import is over, because the
     * rows it is counted from are not kept: the albums that got something,
     * and whether there were photos or videos.
     *
     * @return array<string, mixed>
     */
    public function foundAtTheEnd(): array
    {
        return [...$this->found ?? [], 'came' => [
            'albums' => ImportFolder::query()->where('import_id', $this->id)->whereNotNull('album_id')->distinct()->count('album_id'),
            'media' => $this->entries()->whereIn('state', [ImportEntry::STORED, ImportEntry::KNOWN])
                ->where('kind', ImportEntry::FILE)->where('media', true)->exists(),
        ]];
    }

    /**
     * Those a step works on now, as far as anybody can tell: one that died
     * gave no sign of life for a while.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAtWork(Builder $query): void
    {
        $query->whereIn('status', self::ACTIVE)
            ->whereNotNull('step_started_at')
            ->where('heartbeat_at', '>', now()->subSeconds(self::SILENCE));
    }

    /**
     * Whether photos and their information may be in parts of the export
     * that are not here, or cannot be read.
     */
    public function seemsIncomplete(): bool
    {
        if ($this->source === self::ZIP) {
            return false;
        }

        if (($this->found['lone_information'] ?? 0) + ($this->found['unreadable_information'] ?? 0) > 0) {
            return true;
        }

        $archives = $this->archives()->get(['id', 'name', 'status']);

        return $archives->contains('status', ImportArchive::FAILED) || ArchiveLayout::missingParts($archives->pluck('name')) !== [];
    }

    /**
     * The archives with information about photos in a state (and with a
     * mark), each with the position of the last archive that has such a
     * photo.
     *
     * @return array<int, int> by import_archives.id
     */
    public function archivesAbout(string $state, ?string $mark = null): array
    {
        $last = [];

        // The information itself, then that of albums, which points to it (or, of iCloud, to the photo).
        foreach (['id' => 'info_id', 'info_id' => $this->source === self::ICLOUD ? 'id' : 'info_id'] as $column => $of) {
            $rows = DB::table('import_entries as photos')
                ->join('import_entries as information', "information.{$column}", '=', "photos.{$of}")
                ->join('import_archives as archives', 'archives.id', '=', 'photos.archive_id')
                ->where('photos.import_id', $this->id)
                ->where('photos.state', $state)
                ->when($mark !== null, fn ($query) => $query->where('photos.mark', $mark))
                ->where('photos.kind', ImportEntry::FILE)
                ->where('information.kind', ImportEntry::INFO)
                ->groupBy('information.archive_id')
                ->selectRaw('information.archive_id, max(archives.position) as position')
                ->pluck('position', 'archive_id');

            foreach ($rows as $archive => $position) {
                $last[$archive] = max($last[$archive] ?? 0, (int) $position);
            }
        }

        return $last;
    }

    /** Delete an archive of the account once everything in it is stored. */
    public function deletesArchives(): bool
    {
        return (bool) ($this->options['delete_archives'] ?? false);
    }
}
