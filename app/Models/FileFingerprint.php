<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fingerprint of a file's content for the duplicate finder
 * (App\Services\Duplicates\Fingerprinter).
 *
 * @property string $file_id
 * @property int $user_id
 * @property string $kind image, video or document
 * @property string|null $source_path
 * @property string|null $dhash
 * @property string|null $phash
 * @property string|null $pixels base64 of the 32x32 greyscale thumbnail
 * @property list<string>|null $frames
 * @property float|null $duration
 * @property string|null $text_hash
 * @property int|null $text_length
 * @property string|null $error
 */
class FileFingerprint extends Model
{
    public const KIND_IMAGE = 'image';

    public const KIND_VIDEO = 'video';

    public const KIND_DOCUMENT = 'document';

    protected $primaryKey = 'file_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'frames' => 'array',
            'duration' => 'float',
            'text_length' => 'integer',
            'computed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
