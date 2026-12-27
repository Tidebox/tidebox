<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One archive of an import: a file of the account (file_id) or a file of
 * the server (path).
 *
 * status: waiting until its index was read whole; read; done when nothing
 * in it waits any more; deleted when it was done and removed as asked;
 * failed when it cannot be read (error_code, see
 * App\Services\Import\ArchiveException). A done archive that should have
 * been deleted and was not says why in error_code (KEPT_*).
 *
 * @property int $id
 * @property string $import_id
 * @property int $position
 * @property string|null $file_id
 * @property string|null $disk_path the blob the file had when the import was made
 * @property string|null $path
 * @property string $name
 * @property int $size
 * @property int|null $mtime
 * @property string $status
 * @property int|null $read_offset
 * @property int $entries
 * @property int $bytes
 * @property int $packed_bytes
 * @property int $left_out
 * @property string|null $error_code
 */
class ImportArchive extends Model
{
    public const WAITING = 'waiting';

    public const READ = 'read';

    public const DONE = 'done';

    public const DELETED = 'deleted';

    public const FAILED = 'failed';

    /** It was replaced or removed meanwhile. */
    public const KEPT_CHANGED = 'kept_changed';

    /** It has older versions, which nobody imported. */
    public const KEPT_VERSIONS = 'kept_versions';

    /** Something in it could not become a file or was left out, or it says what that is. */
    public const KEPT_LEFT_OUT = 'kept_left_out';

    /** A file it held failed, or is not in the account any more. */
    public const KEPT_FILES = 'kept_files';

    /** Another part of the export is missing or broken, and may belong to what is in this one. */
    public const KEPT_INCOMPLETE = 'kept_incomplete';

    /** It could not be deleted; the log says why. */
    public const KEPT_ERROR = 'kept_error';

    protected $fillable = [
        'import_id', 'position', 'file_id', 'disk_path', 'path', 'name', 'size', 'mtime',
        'status', 'read_offset', 'entries', 'bytes', 'packed_bytes', 'left_out', 'error_code',
    ];

    protected $casts = [
        'position' => 'integer',
        'size' => 'integer',
        'mtime' => 'integer',
        'read_offset' => 'integer',
        'entries' => 'integer',
        'bytes' => 'integer',
        'packed_bytes' => 'integer',
        'left_out' => 'integer',
    ];

    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
