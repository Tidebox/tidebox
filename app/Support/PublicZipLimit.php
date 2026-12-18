<?php

namespace App\Support;

use App\Models\File;
use App\Services\FileTree;
use Illuminate\Support\Facades\DB;

/**
 * The size cap on folder downloads (ZIP) from a public share link
 * (tidebox.public_zip_max_bytes, 0 = no cap).
 *
 * The archive is streamed while it is built (no temporary file), but a
 * link to a very large folder could still keep a PHP worker busy for a
 * long time on a stranger's click.
 */
final class PublicZipLimit
{
    public function __construct(private FileTree $tree) {}

    /** The cap in bytes, or null when there is none. */
    public function maxBytes(): ?int
    {
        $max = (int) config('tidebox.public_zip_max_bytes', 0);

        return $max > 0 ? $max : null;
    }

    /** Whether the live content of this folder is above the cap. */
    public function exceeds(File $folder): bool
    {
        $max = $this->maxBytes();

        if ($max === null || ! $folder->isFolder()) {
            return false;
        }

        return $this->tree->subtreeStats($folder)['bytes'] > $max;
    }

    /**
     * Ids of the direct sub-folders of $folder whose live content is above
     * the cap, in one query for the whole listing.
     *
     * @return list<string>
     */
    public function oversizedChildFolders(File $folder): array
    {
        $max = $this->maxBytes();

        if ($max === null || ! $folder->isFolder()) {
            return [];
        }

        $userId = (int) $folder->user_id;

        // Every live node below each child folder, tagged with the child
        // ("top") it belongs to; UNION (not UNION ALL) stops at a cycle.
        $rows = DB::select(<<<'SQL'
            WITH RECURSIVE tree (id, top) AS (
                SELECT id, id FROM files
                WHERE parent_id = ? AND user_id = ? AND type = 'folder' AND NOT is_trashed
                UNION
                SELECT f.id, t.top
                FROM files f
                JOIN tree t ON f.parent_id = t.id
                WHERE f.user_id = ? AND NOT f.is_trashed
            )
            SELECT t.top AS top,
                COALESCE(SUM(CASE WHEN f.type = 'file' THEN COALESCE(f.size, 0) ELSE 0 END), 0) AS bytes
            FROM tree t
            JOIN files f ON f.id = t.id
            GROUP BY t.top
            SQL, [(string) $folder->id, $userId, $userId]);

        $oversized = [];

        foreach ($rows as $row) {
            if ((int) $row->bytes > $max) {
                $oversized[] = (string) $row->top;
            }
        }

        return $oversized;
    }

    /** The visitor-facing explanation, with the cap in readable units. */
    public function message(): string
    {
        return __('share.zip_too_large', ['size' => self::formatBytes($this->maxBytes() ?? 0)]);
    }

    private static function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        $i = 0;

        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }

        return round($size, 1).' '.$units[$i];
    }
}
