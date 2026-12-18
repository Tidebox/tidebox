<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One file analysed by the ML service for one task (App\Services\Ml).
 *
 * @property int $id
 * @property string $file_id
 * @property int $user_id
 * @property string $task clip, ocr or faces
 * @property string $state done or failed
 * @property string|null $source_path the blob that was analysed
 * @property string|null $model
 * @property int $attempts
 * @property string|null $error
 */
class MlAnalysis extends Model
{
    public const STATE_DONE = 'done';

    public const STATE_FAILED = 'failed';

    /** Failed files are tried again until this many attempts. */
    public const MAX_ATTEMPTS = 3;

    protected $table = 'ml_analyses';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'analysed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
