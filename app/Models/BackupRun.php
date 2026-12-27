<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One backup, check or prune of one destination (App\Services\Backup\BackupRunner).
 *
 * status: running while restic works; ok; warning when restic made the
 * snapshot but could not read some files (exit code 3); failed otherwise,
 * with error_code (see App\Services\Backup\ResticException) and error.
 *
 * @property int $id
 * @property int|null $destination_id
 * @property string $kind backup | check | prune
 * @property string $status running | ok | warning | failed
 * @property string $trigger nightly | manual
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property string|null $snapshot_id
 * @property int|null $files_new
 * @property int|null $files_changed
 * @property int|null $files_total
 * @property int|null $bytes_added
 * @property int|null $bytes_total
 * @property string|null $error_code
 * @property string|null $error
 */
class BackupRun extends Model
{
    public const BACKUP = 'backup';

    public const CHECK = 'check';

    public const PRUNE = 'prune';

    public const RUNNING = 'running';

    public const OK = 'ok';

    public const WARNING = 'warning';

    public const FAILED = 'failed';

    protected $fillable = [
        'destination_id', 'kind', 'status', 'trigger', 'started_at', 'finished_at', 'snapshot_id',
        'files_new', 'files_changed', 'files_total', 'bytes_added', 'bytes_total', 'error_code', 'error',
    ];

    protected $casts = [
        'destination_id' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'files_new' => 'integer',
        'files_changed' => 'integer',
        'files_total' => 'integer',
        'bytes_added' => 'integer',
        'bytes_total' => 'integer',
    ];

    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'destination_id');
    }
}
