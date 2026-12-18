<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * One file in one album. The pair is the primary key, so a file is in an
 * album at most once; added_at records when it was added.
 *
 * @property string $album_id
 * @property string $file_id
 * @property Carbon|null $added_at
 */
class AlbumFile extends Pivot
{
    protected $table = 'album_file';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = [
        'added_at' => 'datetime',
    ];
}
