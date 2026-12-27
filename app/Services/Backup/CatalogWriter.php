<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes what every account's files were at the time of a backup, into the
 * snapshot itself: stage/catalog/<account id>.jsonl.gz. With it single files
 * can be found and recovered without loading the database dump anywhere
 * (FileRecovery).
 *
 * The first line is a header ({"format": 1, "user": id, "made_at": ...});
 * then one JSON list per folder or file that is not in the trash:
 * [id, parent id, name, "d"|"f", size, modified (Unix time), media type,
 * blob path, SHA-256].
 */
final class CatalogWriter
{
    public const FOLDER = 'catalog';

    public const FORMAT = 1;

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    private const CHUNK = 2000;

    /**
     * One list per account into $stage. A backup is worth more than its
     * lists: a problem here is logged, the account gets no list, and the
     * backup goes on.
     */
    public static function write(string $stage): void
    {
        try {
            $dir = $stage.'/'.self::FOLDER;

            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new ResticException(ResticException::FAILED, "The folder {$dir} could not be created.");
            }

            foreach (DB::table('users')->orderBy('id')->pluck('id') as $userId) {
                $file = $dir.'/'.self::name((int) $userId);

                try {
                    self::writeOne($file, (int) $userId);
                } catch (Throwable $e) {
                    // Half a list would look like files that were not there.
                    @unlink($file);
                    report($e);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The file name of an account's list. */
    public static function name(int $userId): string
    {
        return $userId.'.jsonl.gz';
    }

    /**
     * Tells two accounts with the same id apart: restoring an older backup
     * turns the ids back too, and the next new account takes one that the
     * later backups know as somebody else's.
     */
    public static function account(int $userId): string
    {
        return $userId.'@'.(string) DB::table('users')->where('id', $userId)->value('created_at');
    }

    private static function writeOne(string $file, int $userId): void
    {
        $out = @gzopen($file, 'wb6');

        if ($out === false) {
            throw new ResticException(ResticException::FAILED, "The list of files {$file} could not be written.");
        }

        try {
            self::line($out, ['format' => self::FORMAT, 'user' => $userId, 'account' => self::account($userId), 'made_at' => now('UTC')->toIso8601String()]);

            DB::table('files')
                ->where('user_id', $userId)
                ->where('is_trashed', false)
                ->select(['id', 'parent_id', 'name', 'type', 'size', 'modified_at', 'updated_at', 'mime_type', 'disk_path', 'sha256'])
                ->chunkById(self::CHUNK, static function ($rows) use ($out): void {
                    foreach ($rows as $row) {
                        $folder = $row->type === 'folder';
                        $modified = strtotime((string) ($row->modified_at ?? $row->updated_at ?? ''));

                        self::line($out, [
                            $row->id,
                            $row->parent_id,
                            $row->name,
                            $folder ? 'd' : 'f',
                            $folder ? 0 : (int) $row->size,
                            $modified === false ? null : $modified,
                            $folder ? null : $row->mime_type,
                            $folder ? null : $row->disk_path,
                            $folder ? null : $row->sha256,
                        ]);
                    }
                }, 'id');
        } finally {
            $closed = gzclose($out);
        }

        if (! $closed) {
            throw new ResticException(ResticException::FAILED, "The list of files {$file} could not be finished.");
        }
    }

    /** @param  resource  $out */
    private static function line($out, array $values): void
    {
        $line = json_encode($values, self::JSON)."\n";

        if (gzwrite($out, $line) !== strlen($line)) {
            throw new ResticException(ResticException::FAILED, 'The list of files could not be written: is the disk full?');
        }
    }
}
