<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FileVersion extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'file_id',
        'version',
        'disk_path',
        'size',
        'sha256',
        'modified_at',
        'mime_type',
    ];

    protected $casts = [
        'version' => 'integer',
        'size' => 'integer',
        'modified_at' => 'datetime',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
