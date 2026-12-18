<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesAccount;
use App\Exceptions\Files\InvalidFileName;
use App\Models\File;
use App\Services\BlobStore;
use App\Services\TreeImporter;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Lists every live file below a Tidebox folder, one line per file,
 * sorted bytewise by path:
 *
 *   <path relative to --path, NFC>\t<size>\t<modified_at as unix time>[\t<sha256>][\t<blob path>]
 *
 * deploy/manifest-fs.sh prints the same format for a directory on disk,
 * so `diff` of the two is the file-by-file check of an import or a
 * restore. Run against a database restored from an old dump (with
 * --blob-paths), it says which blob held a file back then, for a
 * single-file restore from the blob backup.
 *
 * Empty folders are not listed (the format has files only). A file
 * without a stored checksum gets one computed from its blob with
 * --sha256, or "-" when the blob cannot be read.
 */
class Manifest extends Command
{
    use ResolvesAccount;

    protected $signature = 'tidebox:manifest
        {--user= : Account to list (e-mail or id); may be left out when there is only one}
        {--path=/ : Tidebox folder to list, e.g. /Seafile}
        {--sha256 : Add the SHA-256 of every file (computed from the blob when the row has none)}
        {--blob-paths : Add the blob path of every file (where its bytes are in the store and its backups)}
        {--out= : Write to this file instead of standard output}';

    protected $description = 'Print a sortable, diffable list of the files below a folder (path, size, modification time, optional SHA-256)';

    private const CHUNK = 2000;

    /** @var array<string, array{0: string, 1: string}> live folder id => [parent key, name] ('' = root) */
    private array $folders = [];

    /** @var array<string, string|null> folder key => path relative to --path ('' = --path itself, null = outside) */
    private array $paths = [];

    public function handle(BlobStore $blobs): int
    {
        $user = $this->resolveAccount();

        if ($user === null) {
            return self::FAILURE;
        }

        $userId = (int) $user->getKey();

        try {
            $segments = TreeImporter::intoSegments((string) ($this->option('path') ?? '/'));
        } catch (InvalidFileName $e) {
            $this->error('--path is not a valid Tidebox path: '.OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        $this->loadFolders($userId);

        $target = $this->findFolder($segments);

        if ($target === null) {
            $this->error('There is no folder /'.OutputFormatter::escape(implode('/', $segments)).' in this account.');

            return self::FAILURE;
        }

        // Everything outside the target resolves to null.
        $this->paths = [$target => ''];

        if ($target !== '') {
            $this->paths[''] = null;
        }

        $withSha = (bool) $this->option('sha256');
        $withBlob = (bool) $this->option('blob-paths');
        $unreadable = 0;
        $lines = [];

        $query = File::query()
            ->where('user_id', $userId)
            ->where('type', 'file')
            ->notTrashed()
            ->select(['id', 'parent_id', 'name', 'size', 'modified_at', 'updated_at', 'created_at', 'sha256', 'disk_path']);

        foreach ($query->lazyById(self::CHUNK) as $file) {
            $folder = $this->folderPath($file->parent_id === null ? '' : (string) $file->parent_id);

            if ($folder === null) {
                continue;
            }

            $time = $file->modified_at ?? $file->updated_at ?? $file->created_at;
            $line = ($folder === '' ? '' : $folder.'/').$file->name
                ."\t".(int) $file->size
                ."\t".($time === null ? 0 : $time->getTimestamp());

            if ($withSha) {
                $sha = $this->sha256($file, $blobs);

                if ($sha === null) {
                    $unreadable++;
                }

                $line .= "\t".($sha ?? '-');
            }

            if ($withBlob) {
                $line .= "\t".((string) $file->disk_path === '' ? '-' : (string) $file->disk_path);
            }

            $lines[] = $line;
        }

        $this->folders = [];
        $this->paths = [];

        // Bytewise, like `LC_ALL=C sort` in deploy/manifest-fs.sh. Names
        // hold no control characters, so the tab after the path sorts
        // before any character that could continue another path.
        sort($lines, SORT_STRING);

        $written = $this->emit($lines);

        if ($unreadable > 0) {
            $this->stderr("{$unreadable} file(s) have no stored checksum and their blob cannot be read; they show \"-\".");
        }

        return $written && $unreadable === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function loadFolders(int $userId): void
    {
        $rows = File::query()
            ->where('user_id', $userId)
            ->where('type', 'folder')
            ->notTrashed()
            ->toBase()
            ->select(['id', 'parent_id', 'name'])
            ->cursor();

        foreach ($rows as $row) {
            $this->folders[(string) $row->id] = [$row->parent_id === null ? '' : (string) $row->parent_id, (string) $row->name];
        }
    }

    /**
     * The key of the folder at that path ('' = the root), or null.
     *
     * @param  list<string>  $segments
     */
    private function findFolder(array $segments): ?string
    {
        $current = '';

        foreach ($segments as $segment) {
            $found = null;

            foreach ($this->folders as $id => [$parent, $name]) {
                if ($parent === $current && $name === $segment) {
                    $found = $id;
                    break;
                }
            }

            if ($found === null) {
                return null;
            }

            $current = $found;
        }

        return $current;
    }

    /**
     * The path of a folder relative to the target, or null when it is not
     * below it (or below a folder in the trash, or in a damaged chain).
     */
    private function folderPath(string $key): ?string
    {
        if (array_key_exists($key, $this->paths)) {
            return $this->paths[$key];
        }

        $chain = [];
        $inChain = [];
        $current = $key;
        $base = null;

        while (true) {
            if (array_key_exists($current, $this->paths)) {
                $base = $this->paths[$current];
                break;
            }

            if (! isset($this->folders[$current]) || isset($inChain[$current])) {
                $base = null;
                break;
            }

            $chain[] = $current;
            $inChain[$current] = true;
            $current = $this->folders[$current][0];
        }

        // Fill the chain from the top down.
        foreach (array_reverse($chain) as $id) {
            $base = $base === null ? null : ($base === '' ? $this->folders[$id][1] : $base.'/'.$this->folders[$id][1]);
            $this->paths[$id] = $base;
        }

        return $this->paths[$key] ?? null;
    }

    private function sha256(File $file, BlobStore $blobs): ?string
    {
        $stored = $file->sha256;

        if (is_string($stored) && preg_match('/\A[0-9a-fA-F]{64}\z/', $stored) === 1) {
            return strtolower($stored);
        }

        if ((string) $file->disk_path === '') {
            // A file without content is the empty file.
            return (int) $file->size === 0 ? hash('sha256', '') : null;
        }

        try {
            if ($blobs->isLocal()) {
                return $blobs->sha256OfFile($blobs->absolutePath((string) $file->disk_path));
            }

            $stream = $blobs->disk()->readStream((string) $file->disk_path);

            if (! is_resource($stream)) {
                return null;
            }

            try {
                $context = hash_init('sha256');
                hash_update_stream($context, $stream);

                return hash_final($context);
            } finally {
                fclose($stream);
            }
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<string>  $lines
     */
    private function emit(array $lines): bool
    {
        $out = $this->option('out');

        if ($out === null || $out === '' || $out === '-') {
            // The plain stream: the console style would reflow the tabs.
            $stdout = $this->output->getOutput();

            foreach ($lines as $line) {
                $stdout->write($line."\n", false, OutputInterface::OUTPUT_RAW);
            }

            return true;
        }

        $out = (string) $out;
        $tmp = $out.'.tmp-'.getmypid();
        $handle = @fopen($tmp, 'wb');

        if ($handle === false) {
            $this->stderr('Cannot write '.$out.'.');

            return false;
        }

        $ok = true;

        foreach ($lines as $line) {
            if (@fwrite($handle, $line."\n") === false) {
                $ok = false;
                break;
            }
        }

        $ok = fflush($handle) && $ok;
        fclose($handle);

        if (! $ok || ! @rename($tmp, $out)) {
            @unlink($tmp);
            $this->stderr('Cannot write '.$out.'.');

            return false;
        }

        $this->stderr(count($lines).' file(s) listed in '.$out.'.');

        return true;
    }

    /** Messages go to standard error, so standard output stays the manifest. */
    private function stderr(string $message): void
    {
        $this->output->getErrorStyle()->writeln(OutputFormatter::escape($message));
    }
}
