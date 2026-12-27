<?php

namespace App\Services\Backup;

use App\Services\MediaMetadata;
use Generator;
use Illuminate\Support\Facades\DB;
use Normalizer;
use PDO;
use Throwable;

/**
 * The files of one account as a backup holds them, opened for browsing: the
 * list of CatalogWriter in a small SQLite file of the work folder, with
 * folder totals and what became of every entry since.
 *
 * "now" of an entry, compared when the list was opened (and again for the
 * entries a page shows):
 *   same     still there with the same content (whatever its name or folder)
 *   changed  still there with other content
 *   trash    in the trash
 *   gone     deleted for good
 */
final class RecoveryCatalog
{
    public const PAGE = 200;

    public const SAME = 'same';

    public const CHANGED = 'changed';

    public const TRASH = 'trash';

    public const GONE = 'gone';

    private const VERSION = '1';

    private const COLUMNS = 'id, parent, name, folder, size, modified, mime, blob, sha256, files, now';

    private function __construct(private PDO $db, private int $userId) {}

    /**
     * Turn a list from a backup into $file. $file appears only when it is
     * complete.
     *
     * @param  array<string, string>  $meta  kept with it (see meta())
     */
    public static function build(string $source, string $file, int $userId, array $meta): self
    {
        $partial = $file.'.'.bin2hex(random_bytes(6));

        try {
            $db = self::connect($partial);
            // A file that can be made again: speed over surviving a crash.
            $db->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF');
            $db->exec('CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT)');
            $db->exec('CREATE TABLE entries (
                id TEXT PRIMARY KEY, parent TEXT NOT NULL, name TEXT NOT NULL, fold TEXT NOT NULL,
                folder INTEGER NOT NULL, size INTEGER NOT NULL, modified INTEGER, mime TEXT,
                blob TEXT, sha256 TEXT, files INTEGER NOT NULL DEFAULT 0, now TEXT NOT NULL
            ) WITHOUT ROWID');

            $db->beginTransaction();
            self::load($db, $source, $userId);
            // Something whose folder is not in the list is shown at the top.
            $db->exec("UPDATE entries SET parent = '' WHERE parent != '' AND parent NOT IN (SELECT id FROM entries WHERE folder = 1)");
            $db->exec('CREATE INDEX entries_parent ON entries (parent, folder DESC, fold, id)');
            self::totals($db);

            $put = $db->prepare('INSERT INTO meta (key, value) VALUES (?, ?)');

            foreach ($meta + self::count($db) + ['version' => self::VERSION, 'account' => CatalogWriter::account($userId)] as $key => $value) {
                $put->execute([$key, (string) $value]);
            }

            $db->commit();
            $put = null;
            $db = null;

            if (! @rename($partial, $file)) {
                throw new ResticException(ResticException::FAILED, "The opened list {$file} could not be written.");
            }
        } finally {
            $put = null;
            $db = null;
            @unlink($partial);
        }

        return self::open($file, $userId)
            ?? throw new ResticException(ResticException::FAILED, "The opened list {$file} cannot be read.");
    }

    /** An opened list, or null when there is none (or an older version made it). */
    public static function open(string $file, int $userId): ?self
    {
        if (! is_file($file)) {
            return null;
        }

        try {
            $catalog = new self(self::connect($file), $userId);
            $meta = $catalog->meta();
        } catch (Throwable) {
            return null;
        }

        return ($meta['version'] ?? null) === self::VERSION && ($meta['account'] ?? null) === CatalogWriter::account($userId) ? $catalog : null;
    }

    /** @return array<string, string> */
    public function meta(): array
    {
        return $this->db->query('SELECT key, value FROM meta')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /**
     * How much the list holds, and how many things of it are gone.
     *
     * @return array{files: int, folders: int, bytes: int, gone: int}
     */
    public function summary(): array
    {
        $meta = $this->meta();

        return array_map('intval', [
            'files' => $meta['files'] ?? 0,
            'folders' => $meta['folders'] ?? 0,
            'bytes' => $meta['bytes'] ?? 0,
            'gone' => $meta['gone'] ?? 0,
        ]);
    }

    /** Whether an entry is a folder of the list ('' is the top). */
    public function hasFolder(string $id): bool
    {
        if ($id === '') {
            return true;
        }

        $query = $this->db->prepare('SELECT 1 FROM entries WHERE id = ? AND folder = 1');
        $query->execute([$id]);

        return $query->fetchColumn() !== false;
    }

    /**
     * What a folder held, folders first.
     *
     * @return array{entries: list<array<string, mixed>>, total: int}
     */
    public function children(string $folderId, int $offset = 0): array
    {
        return $this->page('e.parent = :parent', ['parent' => $folderId], $offset);
    }

    /**
     * Entries by name, in every folder.
     *
     * @return array{entries: list<array<string, mixed>>, total: int}
     */
    public function search(string $text, int $offset = 0): array
    {
        return $this->page("e.fold LIKE :text ESCAPE '\\'", ['text' => '%'.addcslashes(self::fold($text), '%_\\').'%'], $offset, true);
    }

    /**
     * What is gone for good: a folder that is gone stands for everything in it.
     *
     * @return array{entries: list<array<string, mixed>>, total: int}
     */
    public function gone(int $offset = 0): array
    {
        return $this->page(self::GONE_TOP, [], $offset, true);
    }

    private const GONE_TOP = "e.now = 'gone' AND NOT EXISTS (SELECT 1 FROM entries p WHERE p.id = e.parent AND p.now = 'gone')";

    /**
     * The folders from the top to $folderId, itself included.
     *
     * @return list<array{id: string, name: string}>
     */
    public function crumbs(string $folderId): array
    {
        $crumbs = [];
        $query = $this->db->prepare('SELECT id, parent, name FROM entries WHERE id = ?');

        for ($id = $folderId; $id !== '' && count($crumbs) < 200;) {
            $query->execute([$id]);
            $row = $query->fetch(PDO::FETCH_ASSOC);

            if ($row === false) {
                break;
            }

            array_unshift($crumbs, ['id' => $row['id'], 'name' => $row['name']]);
            $id = (string) $row['parent'];
        }

        return $crumbs;
    }

    // ── What was picked ─────────────────────────────────────────────────────

    /**
     * Take what somebody picked, with everything in the folders among it;
     * something picked inside a picked folder counts once. Ids that are not
     * in the list are ignored. Then use picked*().
     *
     * @param  list<string>  $ids
     * @return array{files: int, folders: int, bytes: int}
     */
    public function pick(array $ids): array
    {
        $this->db->exec('DROP TABLE IF EXISTS temp.wanted; DROP TABLE IF EXISTS temp.tops; DROP TABLE IF EXISTS temp.picked');
        $this->db->exec('CREATE TEMP TABLE wanted (id TEXT PRIMARY KEY) WITHOUT ROWID');
        $this->db->beginTransaction();
        $put = $this->db->prepare('INSERT OR IGNORE INTO wanted (id) SELECT id FROM entries WHERE id = ?');

        foreach ($ids as $id) {
            $put->execute([$id]);
        }

        $this->db->commit();

        $this->db->exec('CREATE TEMP TABLE tops AS SELECT w.id FROM wanted w WHERE NOT EXISTS (
            WITH RECURSIVE up (id) AS (
                SELECT parent FROM entries WHERE id = w.id
                UNION SELECT e.parent FROM entries e JOIN up ON e.id = up.id
            ) SELECT 1 FROM up JOIN wanted o ON o.id = up.id)');
        $this->db->exec('CREATE TEMP TABLE picked (n INTEGER PRIMARY KEY, id TEXT NOT NULL)');
        // Files in the order of their blobs: neighbours in the backup too.
        $this->db->exec('WITH RECURSIVE tree (id) AS (
                SELECT id FROM tops UNION SELECT e.id FROM entries e JOIN tree ON e.parent = tree.id
            ) INSERT INTO picked (id) SELECT e.id FROM tree JOIN entries e ON e.id = tree.id ORDER BY e.folder DESC, e.blob, e.id');

        $row = $this->db->query('SELECT COUNT(*) FILTER (WHERE e.folder = 0) AS files, COUNT(*) FILTER (WHERE e.folder = 1) AS folders,
            COALESCE(SUM(e.size) FILTER (WHERE e.folder = 0), 0) AS bytes FROM picked p JOIN entries e ON e.id = p.id')->fetch(PDO::FETCH_ASSOC);

        return ['files' => (int) $row['files'], 'folders' => (int) $row['folders'], 'bytes' => (int) $row['bytes']];
    }

    /**
     * The picked things that are not inside another picked one.
     *
     * @return list<array{id: string, name: string}>
     */
    public function pickedTops(): array
    {
        return $this->db->query('SELECT e.id, e.name FROM tops t JOIN entries e ON e.id = t.id ORDER BY e.folder DESC, e.fold, e.id')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Every picked folder.
     *
     * @return array<string, array{parent: string, name: string}>
     */
    public function pickedFolders(): array
    {
        $folders = [];

        foreach ($this->db->query('SELECT e.id, e.parent, e.name FROM picked p JOIN entries e ON e.id = p.id WHERE e.folder = 1 ORDER BY p.n', PDO::FETCH_ASSOC) as $row) {
            $folders[$row['id']] = ['parent' => $row['parent'], 'name' => $row['name']];
        }

        return $folders;
    }

    /**
     * The picked files, in groups of at most $count files and (unless one
     * file alone is larger) $bytes bytes.
     *
     * @return Generator<int, list<array{id: string, parent: string, name: string, size: int, modified: ?int, mime: ?string, blob: ?string, sha256: ?string}>>
     */
    public function pickedFiles(int $count, int $bytes): Generator
    {
        $query = $this->db->prepare('SELECT p.n, e.id, e.parent, e.name, e.size, e.modified, e.mime, e.blob, e.sha256
            FROM picked p JOIN entries e ON e.id = p.id WHERE e.folder = 0 AND p.n > ? ORDER BY p.n LIMIT '.$count);
        $last = 0;

        while (true) {
            $query->execute([$last]);
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);

            if ($rows === []) {
                return;
            }

            $group = [];
            $sum = 0;

            foreach ($rows as $row) {
                $size = (int) $row['size'];

                if ($group !== [] && $sum + $size > $bytes) {
                    break;
                }

                $sum += $size;
                $last = (int) $row['n'];
                unset($row['n']);
                $group[] = ['size' => $size, 'modified' => $row['modified'] === null ? null : (int) $row['modified']] + $row;
            }

            yield $group;
        }
    }

    // ── Reading ─────────────────────────────────────────────────────────────

    /**
     * @param  array<string, string>  $bind
     * @return array{entries: list<array<string, mixed>>, total: int}
     */
    private function page(string $where, array $bind, int $offset, bool $withPath = false): array
    {
        $count = $this->db->prepare("SELECT COUNT(*) FROM entries e WHERE {$where}");
        $count->execute($bind);

        $query = $this->db->prepare('SELECT '.self::COLUMNS." FROM entries e WHERE {$where} ORDER BY folder DESC, fold, id LIMIT ".self::PAGE.' OFFSET '.max(0, $offset));
        $query->execute($bind);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $now = self::compare($this->userId, $rows);
        $entries = [];

        foreach ($rows as $row) {
            $folder = (int) $row['folder'] === 1;

            $entries[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'type' => $folder ? 'folder' : 'file',
                'size' => (int) $row['size'],
                'files' => $folder ? (int) $row['files'] : 1,
                'modified_at' => $row['modified'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $row['modified']),
                'mime' => $row['mime'],
                'media' => MediaMetadata::isMedia($folder ? 'folder' : 'file', $row['mime']),
                'now' => $now[$row['id']],
                'path' => $withPath ? array_column($this->crumbs($row['parent']), 'name') : null,
            ];
        }

        return ['entries' => $entries, 'total' => (int) $count->fetchColumn()];
    }

    // ── Building ────────────────────────────────────────────────────────────

    private static function load(PDO $db, string $source, int $userId): void
    {
        $in = @gzopen($source, 'rb');

        if ($in === false) {
            throw new ResticException(ResticException::FAILED, 'The list of files of the backup could not be read.');
        }

        try {
            $header = json_decode((string) gzgets($in), true);

            if (! is_array($header) || ($header['format'] ?? null) !== CatalogWriter::FORMAT || (int) ($header['user'] ?? 0) !== $userId) {
                throw new ResticException(ResticException::NO_CATALOG, 'The list of files of the backup is not one this version of Tidebox can read.');
            }

            if (($header['account'] ?? null) !== CatalogWriter::account($userId)) {
                throw new ResticException(ResticException::NO_CATALOG, 'The list of files of the backup belongs to an account that is not there any more.');
            }

            $put = $db->prepare('INSERT OR REPLACE INTO entries (id, parent, name, fold, folder, size, modified, mime, blob, sha256, now)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $rows = [];

            while (($line = gzgets($in)) !== false) {
                $row = json_decode($line, true);

                if (! is_array($row) || count($row) < 9) {
                    throw new ResticException(ResticException::FAILED, 'The list of files of the backup is damaged.');
                }

                $rows[] = [
                    'id' => (string) $row[0],
                    'parent' => (string) ($row[1] ?? ''),
                    'name' => (string) $row[2],
                    'folder' => $row[3] === 'd' ? 1 : 0,
                    'size' => (int) $row[4],
                    'modified' => $row[5],
                    'mime' => $row[6],
                    'blob' => $row[7],
                    'sha256' => $row[8],
                ];

                if (count($rows) === 1000) {
                    self::insert($put, $rows, $userId);
                    $rows = [];
                }
            }

            self::insert($put, $rows, $userId);
        } finally {
            gzclose($in);
        }
    }

    /** @param  list<array<string, mixed>>  $rows */
    private static function insert(\PDOStatement $put, array $rows, int $userId): void
    {
        $now = self::compare($userId, $rows);

        foreach ($rows as $row) {
            $put->execute([
                $row['id'], $row['parent'], $row['name'], self::fold($row['name']), $row['folder'], $row['size'],
                $row['modified'], $row['mime'], $row['blob'], $row['sha256'], $now[$row['id']],
            ]);
        }
    }

    /**
     * What became of entries, by id.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private static function compare(int $userId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $live = DB::table('files')
            ->where('user_id', $userId)
            ->whereIn('id', array_column($rows, 'id'))
            ->get(['id', 'is_trashed', 'size', 'disk_path', 'sha256'])
            ->keyBy('id');
        $now = [];

        foreach ($rows as $row) {
            $file = $live->get($row['id']);

            $now[$row['id']] = match (true) {
                $file === null => self::GONE,
                (bool) $file->is_trashed => self::TRASH,
                (int) $row['folder'] === 1, $file->disk_path === $row['blob'] => self::SAME,
                $file->sha256 !== null && $file->sha256 === $row['sha256'] => self::SAME,
                default => self::CHANGED,
            };
        }

        return $now;
    }

    /** Files and bytes of every folder, its subfolders included. */
    private static function totals(PDO $db): void
    {
        $parents = $db->query('SELECT id, parent FROM entries WHERE folder = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
        $files = [];
        $bytes = [];

        foreach ($db->query('SELECT parent, COUNT(*) AS files, SUM(size) AS bytes FROM entries WHERE folder = 0 GROUP BY parent', PDO::FETCH_ASSOC) as $row) {
            for ($id = $row['parent'], $depth = 0; $id !== '' && $depth < 200; $id = $parents[$id] ?? '', $depth++) {
                $files[$id] = ($files[$id] ?? 0) + (int) $row['files'];
                $bytes[$id] = ($bytes[$id] ?? 0) + (int) $row['bytes'];
            }
        }

        $put = $db->prepare('UPDATE entries SET files = ?, size = ? WHERE id = ?');

        foreach ($files as $id => $count) {
            $put->execute([$count, $bytes[$id], $id]);
        }
    }

    /** @return array{files: int, folders: int, bytes: int, gone: int} */
    private static function count(PDO $db): array
    {
        $row = $db->query('SELECT COUNT(*) FILTER (WHERE folder = 0) AS files, COUNT(*) FILTER (WHERE folder = 1) AS folders,
            COALESCE(SUM(size) FILTER (WHERE folder = 0), 0) AS bytes FROM entries')->fetch(PDO::FETCH_ASSOC);

        return [
            'files' => (int) $row['files'],
            'folders' => (int) $row['folders'],
            'bytes' => (int) $row['bytes'],
            'gone' => (int) $db->query('SELECT COUNT(*) FROM entries e WHERE '.self::GONE_TOP)->fetchColumn(),
        ];
    }

    /** A name as it is sorted and searched: lower case, no accents. */
    private static function fold(string $name): string
    {
        $name = mb_strtolower($name, 'UTF-8');

        if (class_exists(Normalizer::class)) {
            $plain = Normalizer::normalize($name, Normalizer::FORM_D);

            if (is_string($plain)) {
                return (string) preg_replace('/\p{Mn}+/u', '', $plain);
            }
        }

        return $name;
    }

    private static function connect(string $file): PDO
    {
        if (! extension_loaded('pdo_sqlite')) {
            throw new ResticException(ResticException::FAILED, 'The PHP extension pdo_sqlite is not installed on this server.');
        }

        $db = new PDO('sqlite:'.$file, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $db->exec('PRAGMA temp_store = MEMORY');

        return $db;
    }
}
