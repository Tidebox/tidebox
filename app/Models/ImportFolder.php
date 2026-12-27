<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A folder of the photo library in an import: a year, or an album.
 *
 * @property int $id
 * @property string $import_id
 * @property string $path
 * @property string $path_hash
 * @property string|null $kind
 * @property bool $has_info
 * @property string|null $title
 * @property bool $paired
 * @property string|null $album_name
 * @property string|null $album_id
 */
class ImportFolder extends Model
{
    /** The photos of a year (or, in old exports, of a day). */
    public const YEAR = 'year';

    public const ALBUM = 'album';

    /** In the photo library, but neither: its trash, its archive, the library itself. */
    public const PLAIN = 'plain';

    /** Anything outside the photo library. */
    public const OTHER = 'other';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'has_info' => 'boolean',
        'paired' => 'boolean',
    ];

    public function name(): string
    {
        $slash = strrpos($this->path, '/');

        return $slash === false ? $this->path : substr($this->path, $slash + 1);
    }

    /** The folder of the archive's service it is in ("Google Photos"). */
    public function root(): string
    {
        return explode('/', $this->path, 2)[0];
    }
}
