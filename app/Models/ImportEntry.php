<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One file or folder of an archive.
 *
 * state: waiting; stored (file_id is the new file); known (file_id is the
 * file that already held the same content); failed (error_code, see
 * App\Services\Import\ArchiveException); skipped (left out on purpose,
 * error_code is the mark).
 *
 * In a photo library an entry of kind "info" is a small file with what the
 * service knew about a photo or an album. It is unread, then read, and used
 * once it was given to a photo; it becomes a file like any other when it is
 * about nothing here. "facts" is what App\Services\Import\GooglePhotos
 * found in it, "info_key" says which photo it is about. A file points to
 * its information with info_id ("inherited": that of the photo it was made
 * from, which only fills gaps); so does information that an album holds in
 * place of the photo, to the one that is next to it.
 *
 * iCloud has lists instead (App\Services\Import\ICloudLibrary). Each row of
 * one is an entry of kind "info" as well, without content of its own: its
 * position is after ICloudLibrary::ROWS, its path that of the list, its name
 * that of the photo. One of an album has no facts and points to the photo
 * itself with info_id. There info_key is the photo's name, and files have it
 * too.
 *
 * @property int $id
 * @property string $import_id
 * @property int $archive_id
 * @property int $position
 * @property string $kind
 * @property string $path
 * @property string $name
 * @property bool $media
 * @property int $header_offset
 * @property int $method
 * @property int $packed_size
 * @property int $size
 * @property int $crc32
 * @property Carbon|null $modified_at
 * @property bool $likely
 * @property string $state
 * @property string|null $error_code
 * @property string|null $file_id
 * @property int|null $folder_id
 * @property int|null $info_id
 * @property bool $inherited
 * @property string|null $mark
 * @property array<string, mixed>|null $facts
 * @property string|null $info_key
 */
class ImportEntry extends Model
{
    public const FILE = 'file';

    public const FOLDER = 'folder';

    public const INFO = 'info';

    public const WAITING = 'waiting';

    public const STORED = 'stored';

    public const KNOWN = 'known';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    // Of information only.
    public const UNREAD = 'unread';

    public const READ = 'read';

    public const USED = 'used';

    // Marks. In the trash of the service, or hidden from its photos.
    public const TRASHED = 'trashed';

    public const ARCHIVED = 'archived';

    /** Information whose photo is not in the export. */
    public const LONE = 'lone';

    /** Information that is damaged in the archive. */
    public const BROKEN = 'broken';

    /** In a list of iCloud: something in the row could not be used. */
    public const UNSURE = 'unsure';

    /** A list of iCloud with the photos of a memory. */
    public const MEMORY = 'memory';

    public $timestamps = false;

    protected $fillable = [
        'import_id', 'archive_id', 'position', 'kind', 'path', 'name', 'media', 'header_offset', 'method',
        'packed_size', 'size', 'crc32', 'modified_at', 'likely', 'state', 'error_code', 'file_id',
        'folder_id', 'info_id', 'inherited', 'mark', 'facts', 'info_key',
    ];

    protected $casts = [
        'archive_id' => 'integer',
        'position' => 'integer',
        'media' => 'boolean',
        'header_offset' => 'integer',
        'method' => 'integer',
        'packed_size' => 'integer',
        'size' => 'integer',
        'crc32' => 'integer',
        'modified_at' => 'datetime',
        'likely' => 'boolean',
        'folder_id' => 'integer',
        'info_id' => 'integer',
        'inherited' => 'boolean',
        'facts' => 'array',
    ];

    public function archive(): BelongsTo
    {
        return $this->belongsTo(ImportArchive::class, 'archive_id');
    }
}
