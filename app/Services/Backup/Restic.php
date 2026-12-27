<?php

namespace App\Services\Backup;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * The restic commands Tidebox runs (https://restic.net, BSD-2-Clause).
 *
 * - The command is an argument list, never a shell line.
 * - The password (the recovery key) reaches restic through a 0600 file named
 *   in RESTIC_PASSWORD_FILE and deleted when the command ends; S3 keys
 *   through the environment. Nothing secret is ever on the command line,
 *   where any user of the machine could read it in the process list.
 * - Every snapshot is made with --host tidebox: the hostname of a container
 *   changes when it is recreated, and restic picks the parent snapshot (the
 *   one it compares against, which makes a nightly run fast) by host and
 *   paths.
 * - --json: progress and the summary are JSON lines on stdout; errors JSON
 *   lines on stderr ("error" per file that could not be read, "exit_error"
 *   at the end). Exit codes (restic 0.17 or newer): 0 ok, 3 snapshot made
 *   without some files, 10 no repository, 11 locked, 12 wrong password,
 *   130 cancelled; anything else failed.
 * - A command that prints nothing for tidebox.backup.idle_timeout seconds
 *   is stopped; there is no overall limit, because a first snapshot of a
 *   large library can take a day.
 */
final class Restic
{
    public const HOST = 'tidebox';

    public const TAG = 'tidebox';

    /** Progress lines per second asked of restic (one every five seconds). */
    private const PROGRESS_FPS = '0.2';

    /** Lines of stderr kept for the error message. */
    private const STDERR_LINES = 40;

    /** Paths of files restic could not read, kept for the warning. */
    private const UNREADABLE_KEPT = 20;

    /** The restic binary, or null when it is not installed. */
    public function binary(): ?string
    {
        $configured = trim((string) config('tidebox.backup.restic', 'restic'));

        if ($configured === '') {
            $configured = 'restic';
        }

        if (str_contains($configured, '/') || str_contains($configured, '\\')) {
            return is_file($configured) && is_executable($configured) ? $configured : null;
        }

        return (new ExecutableFinder)->find($configured);
    }

    /** "restic 0.20.0 compiled with ...", or null when restic is missing. */
    public function version(): ?string
    {
        $binary = $this->binary();

        if ($binary === null) {
            return null;
        }

        try {
            $result = Process::timeout(30)->run([$binary, 'version']);
        } catch (Throwable) {
            return null;
        }

        return $result->successful() ? trim($result->output()) : null;
    }

    /** Make a new repository; returns its id. */
    public function init(Repository $repo, string $password): string
    {
        $result = $this->run($repo, $password, ['init', '--json'], failFast: true);

        foreach (self::jsonLines($result['out']) as $line) {
            if (($line['message_type'] ?? null) === 'initialized' && is_string($line['id'] ?? null)) {
                return $line['id'];
            }
        }

        if (preg_match('/created restic repository ([0-9a-f]+)/', $result['out'], $m)) {
            return $m[1];
        }

        return $this->repositoryId($repo, $password)
            ?? throw new ResticException(ResticException::FAILED, 'restic init gave no repository id.');
    }

    /** The id of the repository, or null when there is none at that place. */
    public function repositoryId(Repository $repo, string $password): ?string
    {
        try {
            $result = $this->run($repo, $password, ['cat', 'config'], failFast: true);
        } catch (ResticException $e) {
            if ($e->reason === ResticException::REPO_MISSING) {
                return null;
            }

            throw $e;
        }

        $config = json_decode($result['out'], true);

        return is_array($config) && is_string($config['id'] ?? null) ? $config['id'] : null;
    }

    /** Remove locks left by restic processes that no longer run. */
    public function unlock(Repository $repo, string $password): void
    {
        $this->run($repo, $password, ['unlock']);
    }

    /**
     * Make a snapshot.
     *
     * @param  list<string>  $paths
     * @param  list<string>  $excludes  restic exclude patterns
     * @param  (callable(array<string, mixed>): void)|null  $progress  called with each status line
     * @return array{snapshot_id: ?string, files_new: int, files_changed: int, files_total: int, bytes_added: int, bytes_total: int, duration: float, unreadable: list<string>, complete: bool}
     */
    public function backup(Repository $repo, string $password, array $paths, array $excludes, ?callable $progress = null): array
    {
        $args = ['backup', '--json', '--host', self::HOST, '--tag', self::TAG];

        foreach ($excludes as $pattern) {
            $args[] = '--exclude';
            $args[] = $pattern;
        }

        $args[] = '--';
        array_push($args, ...$paths);

        $summary = null;
        $onStdout = static function (array $line) use (&$summary, $progress): void {
            $type = $line['message_type'] ?? null;

            if ($type === 'summary') {
                $summary = $line;
            } elseif ($type === 'status' && $progress !== null) {
                try {
                    $progress($line);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        };

        $result = $this->run($repo, $password, $args, $onStdout, allowExit: [3]);

        if ($summary === null) {
            throw new ResticException(ResticException::FAILED, 'restic backup ended without a summary.', $result['exit']);
        }

        return [
            'snapshot_id' => is_string($summary['snapshot_id'] ?? null) ? $summary['snapshot_id'] : null,
            'files_new' => (int) ($summary['files_new'] ?? 0),
            'files_changed' => (int) ($summary['files_changed'] ?? 0),
            'files_total' => (int) ($summary['total_files_processed'] ?? 0),
            'bytes_added' => (int) ($summary['data_added_packed'] ?? $summary['data_added'] ?? 0),
            'bytes_total' => (int) ($summary['total_bytes_processed'] ?? 0),
            'duration' => (float) ($summary['total_duration'] ?? 0),
            'unreadable' => $result['unreadable'],
            'complete' => $result['exit'] === 0,
        ];
    }

    /**
     * Apply the retention to the snapshots Tidebox made.
     *
     * @param  array{daily: int, weekly: int, monthly: int}  $keep
     */
    public function forget(Repository $repo, string $password, array $keep, bool $prune): void
    {
        $args = [
            'forget', '--json', '--tag', self::TAG, '--group-by', 'host,tags',
            '--keep-daily', (string) max(1, $keep['daily']),
            '--keep-weekly', (string) max(0, $keep['weekly']),
            '--keep-monthly', (string) max(0, $keep['monthly']),
        ];

        if ($prune) {
            $args[] = '--prune';
        }

        $this->run($repo, $password, $args);
    }

    /** Read the repository's structure back, and a share of its data ("5%"); throws on damage. */
    public function check(Repository $repo, string $password, ?string $subset): void
    {
        $args = ['check'];

        if ($subset !== null && $subset !== '' && $subset !== '0' && $subset !== '0%') {
            $args[] = '--read-data-subset='.$subset;
        }

        try {
            $this->run($repo, $password, $args);
        } catch (ResticException $e) {
            if ($e->reason === ResticException::FAILED) {
                throw new ResticException(ResticException::CHECK_FAILED, $e->getMessage(), $e->exitCode);
            }

            throw $e;
        }
    }

    /**
     * The snapshots Tidebox made, oldest first.
     *
     * @return list<array{id: string, short_id: string, time: string, paths: list<string>}>
     */
    public function snapshots(Repository $repo, string $password, bool $readOnly = false): array
    {
        $args = ['snapshots', '--json', '--tag', self::TAG];

        if ($readOnly) {
            // No lock file: a restore only reads, and may only be allowed to.
            $args[] = '--no-lock';
        }

        $result = $this->run($repo, $password, $args, failFast: true);
        $list = json_decode($result['out'], true);

        if (! is_array($list)) {
            return [];
        }

        $snapshots = [];

        foreach ($list as $snapshot) {
            if (is_array($snapshot) && is_string($snapshot['id'] ?? null)) {
                $snapshots[] = [
                    'id' => $snapshot['id'],
                    'short_id' => (string) ($snapshot['short_id'] ?? substr($snapshot['id'], 0, 8)),
                    'time' => (string) ($snapshot['time'] ?? ''),
                    'paths' => array_values(array_map('strval', (array) ($snapshot['paths'] ?? []))),
                ];
            }
        }

        return $snapshots;
    }

    /**
     * Restore one folder of a snapshot into a folder of this machine
     * ("<snapshot>:<folder>"), without locking the repository. A restore
     * that was cut short picks up where it stopped: files already there
     * with the same size and time are kept.
     *
     * With $only, just those files: paths below $folder. A path that is not
     * in the snapshot is no error, the file is simply not there afterwards.
     * Nor is one whose data is damaged in the repository: the others are
     * restored, and "damaged" says that some may be missing or incomplete.
     *
     * @param  (callable(array<string, mixed>): void)|null  $progress  called with each status line
     * @param  list<string>|null  $only
     * @param  (callable(): void)|null  $tick  called every second, also while restic is silent; throws a ResticException to stop it
     * @return array{files: int, bytes: int, skipped: int, damaged: bool}
     */
    public function restore(Repository $repo, string $password, string $snapshotId, string $folder, string $target, ?callable $progress = null, ?array $only = null, ?callable $tick = null): array
    {
        $summary = null;
        $onStdout = static function (array $line) use (&$summary, $progress): void {
            $type = $line['message_type'] ?? null;

            if ($type === 'summary') {
                $summary = $line;
            } elseif ($type === 'status' && $progress !== null) {
                $progress($line);
            }
        };

        $args = [
            'restore', $snapshotId.':'.$folder,
            '--target', $target,
            '--overwrite', 'if-changed',
            '--no-lock',
            '--json',
        ];
        $list = null;

        if ($only !== null) {
            $list = $this->includeFile($only);
            array_push($args, '--include-file', $list);
        }

        try {
            $run = $this->run($repo, $password, $args, $onStdout, tick: $tick, partial: $only !== null);
        } finally {
            if ($list !== null) {
                @unlink($list);
            }
        }

        return [
            'files' => (int) ($summary['files_restored'] ?? 0),
            'bytes' => (int) ($summary['bytes_restored'] ?? 0),
            'skipped' => (int) ($summary['files_skipped'] ?? 0),
            'damaged' => $run['exit'] !== 0,
        ];
    }

    /**
     * The paths to restore, one pattern per line. restic reads them as
     * patterns and expands variables in them, so only plain paths are taken.
     *
     * @param  list<string>  $paths
     */
    private function includeFile(array $paths): string
    {
        $file = Workspace::ensure().'/tmp/include-'.Str::random(24);
        $lines = '';

        foreach ($paths as $path) {
            if (! self::plainPath($path)) {
                throw new ResticException(ResticException::FAILED, 'A path to restore holds characters restic would read as a pattern.');
            }

            $lines .= '/'.$path."\n";
        }

        if (@file_put_contents($file, $lines) !== strlen($lines)) {
            @unlink($file);

            throw new ResticException(ResticException::FAILED, 'The list of files to restore could not be written.');
        }

        return $file;
    }

    /** Whether a relative path can be handed to restic as it is. */
    public static function plainPath(string $path): bool
    {
        return preg_match('#\A[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*\z#', $path) === 1;
    }

    // ── Running ─────────────────────────────────────────────────────────────

    /**
     * Run one restic command against a repository.
     *
     * @param  list<string>  $args
     * @param  (callable(array<string, mixed>): void)|null  $onJson  each JSON line of stdout
     * @param  list<int>  $allowExit  exit codes besides 0 that are not failures
     * @param  (callable(): void)|null  $tick  called every second; throws a ResticException to stop restic
     * @param  bool  $partial  go on when some files could not be read, unless the connection was the reason
     * @return array{exit: int, out: string, unreadable: list<string>}
     */
    private function run(Repository $repo, string $password, array $args, ?callable $onJson = null, array $allowExit = [], bool $failFast = false, ?callable $tick = null, bool $partial = false): array
    {
        $binary = $this->binary()
            ?? throw new ResticException(ResticException::NOT_INSTALLED, 'restic is not installed (tidebox.backup.restic).');

        $work = Workspace::ensure();
        Workspace::removeStaleKeyFiles();
        $passwordFile = $work.'/tmp/key-'.Str::random(24);
        $old = umask(0077);

        try {
            if (@file_put_contents($passwordFile, $password) !== strlen($password)) {
                throw new ResticException(ResticException::FAILED, 'The key file for restic could not be written in '.$work.'/tmp.');
            }
        } finally {
            umask($old);
        }

        @chmod($passwordFile, 0600);

        $command = [$binary, '--repo', $repo->url];

        foreach ($repo->options as $name => $value) {
            // restic reads --option as a comma-separated list (CSV): one
            // quoted field, so commas and quotes in the value stay in it.
            $command[] = '--option';
            $command[] = '"'.str_replace('"', '""', $name.'='.$value).'"';
        }

        array_push($command, ...$args);

        $env = $repo->env + [
            'RESTIC_PASSWORD_FILE' => $passwordFile,
            'RESTIC_CACHE_DIR' => $work.'/cache',
            'RESTIC_PROGRESS_FPS' => self::PROGRESS_FPS,
            'HOME' => $work,
            'TMPDIR' => $work.'/tmp',
            // Every other source of a password is switched off, so a stray
            // variable of the environment cannot open another repository.
            'RESTIC_PASSWORD' => false,
            'RESTIC_PASSWORD_COMMAND' => false,
            'RESTIC_REPOSITORY' => false,
            'RESTIC_REPOSITORY_FILE' => false,
        ];

        $stdoutBuffer = '';
        $stderrBuffer = '';
        $stdout = '';
        $stderr = [];
        $exitMessage = null;
        $unreadable = [];

        $takeStderr = static function (string $line) use (&$stderr, &$exitMessage, &$unreadable, $failFast): void {
            $line = trim($line);

            if ($line === '') {
                return;
            }

            // restic retries a request that failed for up to 15 minutes. A
            // refused sign-in or a bucket that is not there never gets
            // better, and while connecting a place that does not answer is
            // reported at once: stop there. A missing bucket means no
            // repository yet (restic init makes the bucket).
            if (str_contains($line, 'retrying after')) {
                $lower = strtolower($line);

                if (self::mentions($lower, self::MISSING_BUCKET)) {
                    throw new ResticException(ResticException::REPO_MISSING, 'The bucket does not exist: '.mb_strimwidth($line, 0, 300, '…'));
                }

                if (self::mentions($lower, self::AUTH_ERRORS)) {
                    throw new ResticException(ResticException::AUTH_FAILED, 'The destination refused the sign-in: for S3, check the access key and the secret key. ('.mb_strimwidth($line, 0, 300, '…').')');
                }

                if ($failFast && self::mentions($lower, self::NETWORK_ERRORS)) {
                    throw new ResticException(ResticException::UNREACHABLE, 'The destination did not answer: '.mb_strimwidth($line, 0, 300, '…'));
                }
            }

            $json = str_starts_with($line, '{') ? json_decode($line, true) : null;

            if (is_array($json)) {
                $type = $json['message_type'] ?? null;

                if ($type === 'exit_error') {
                    $exitMessage = (string) ($json['message'] ?? '');

                    return;
                }

                if ($type === 'error') {
                    $item = (string) ($json['item'] ?? '');
                    $message = (string) ($json['error']['message'] ?? '');

                    if (count($unreadable) < self::UNREADABLE_KEPT) {
                        $unreadable[] = trim($item.($message !== '' ? ': '.$message : ''));
                    }

                    $line = $message !== '' ? $message : $line;
                }
            }

            $stderr[] = $line;

            if (count($stderr) > self::STDERR_LINES) {
                array_shift($stderr);
            }
        };

        $callback = static function (string $type, string $output) use (&$stdoutBuffer, &$stderrBuffer, &$stdout, $onJson, $takeStderr): void {
            if ($type === 'err') {
                $stderrBuffer .= $output;

                while (($pos = strpos($stderrBuffer, "\n")) !== false) {
                    $takeStderr(substr($stderrBuffer, 0, $pos));
                    $stderrBuffer = substr($stderrBuffer, $pos + 1);
                }

                return;
            }

            if ($onJson === null) {
                // Small outputs (cat config, snapshots, init): keep them whole.
                $stdout .= $output;

                return;
            }

            $stdoutBuffer .= $output;

            while (($pos = strpos($stdoutBuffer, "\n")) !== false) {
                $line = trim(substr($stdoutBuffer, 0, $pos));
                $stdoutBuffer = substr($stdoutBuffer, $pos + 1);

                if ($line !== '' && $line[0] === '{') {
                    $json = json_decode($line, true);

                    if (is_array($json)) {
                        $onJson($json);
                    }
                }
            }
        };

        try {
            $process = Process::forever()
                ->idleTimeout(max(60, (int) config('tidebox.backup.idle_timeout', 7200)))
                ->env($env);

            // The output is also kept by the process object (in memory up to
            // 1 MB, then in a temp file); progress lines come every five
            // seconds, so even a day-long run keeps a few MB.
            $invoked = $process->start($command, $callback);

            try {
                // A place that stopped answering prints nothing for minutes.
                for ($next = microtime(true) + 1; $tick !== null && $invoked->running(); usleep(100_000)) {
                    $invoked->ensureNotTimedOut();

                    if (microtime(true) >= $next) {
                        $tick();
                        $next = microtime(true) + 1;
                    }
                }

                $result = $invoked->wait();
            } catch (ResticException $e) {
                // Given up from the output (see $takeStderr) or by $tick.
                $invoked->stop(10);

                throw $e;
            }
        } catch (ProcessTimedOutException) {
            throw new ResticException(ResticException::STALLED, 'restic printed nothing for too long and was stopped.');
        } finally {
            @unlink($passwordFile);
        }

        if ($stdoutBuffer !== '' && $onJson !== null) {
            $json = json_decode(trim($stdoutBuffer), true);

            if (is_array($json)) {
                $onJson($json);
            }
        }

        if ($stderrBuffer !== '') {
            $takeStderr($stderrBuffer);
        }

        $exit = (int) $result->exitCode();

        $partial = $partial && $exit === 1 && $unreadable !== []
            && ! self::mentions(strtolower(implode("\n", $stderr)), [...self::NETWORK_ERRORS, ...self::DROPPED]);

        if ($exit !== 0 && ! $partial && ! in_array($exit, $allowExit, true)) {
            throw self::failure($exit, $exitMessage, $stderr);
        }

        return ['exit' => $exit, 'out' => $stdout, 'unreadable' => $unreadable];
    }

    /** @param  list<string>  $stderr */
    private static function failure(int $exit, ?string $exitMessage, array $stderr): ResticException
    {
        $text = implode("\n", $stderr)."\n".($exitMessage ?? '');
        $lower = strtolower($text);

        $reason = match (true) {
            $exit === 10 => ResticException::REPO_MISSING,
            $exit === 11 => ResticException::LOCKED,
            $exit === 12 => ResticException::WRONG_KEY,
            $exit === 130, $exit === 143, $exit === 137 => ResticException::CANCELLED,
            str_contains($lower, 'failed to find snapshot') => ResticException::SNAPSHOT_GONE,
            str_contains($lower, 'no space left on device'), str_contains($lower, 'quotaexceeded'),
            str_contains($lower, 'disk quota exceeded') => ResticException::NO_SPACE,
            str_contains($lower, 'host key verification failed'), str_contains($lower, 'remote host identification has changed'),
            str_contains($lower, 'no matching host key') => ResticException::HOST_KEY_CHANGED,
            str_contains($lower, 'permission denied (publickey'), str_contains($lower, 'permission denied (password'),
            str_contains($lower, 'access denied'), str_contains($lower, 'invalidaccesskeyid'),
            str_contains($lower, 'signaturedoesnotmatch'), str_contains($lower, 'access key id you provided does not exist') => ResticException::AUTH_FAILED,
            str_contains($lower, 'connection refused'), str_contains($lower, 'could not resolve hostname'),
            str_contains($lower, 'connection timed out'), str_contains($lower, 'no route to host'),
            str_contains($lower, 'network is unreachable'), str_contains($lower, 'no such host'),
            str_contains($lower, 'i/o timeout'), str_contains($lower, 'connection closed by'),
            str_contains($lower, 'unable to start the sftp session'), str_contains($lower, 'ssh command exited') => ResticException::UNREACHABLE,
            default => ResticException::FAILED,
        };

        $message = $exitMessage !== null && $exitMessage !== '' ? $exitMessage : (string) (end($stderr) ?: '');
        $message = trim((string) preg_replace('/^Fatal:\s*/i', '', $message));
        $message = mb_strimwidth($message !== '' ? $message : "restic exited with code {$exit}.", 0, 500, '…');

        // For the causes people can act on, say what happened first; what
        // restic said follows.
        $lead = match ($reason) {
            ResticException::HOST_KEY_CHANGED => 'The other server answered with another host key than the one confirmed, so nothing was sent. If it was reinstalled, remove the destination and add it again.',
            ResticException::AUTH_FAILED => 'The destination refused the sign-in: for another server, check that the key line is in authorized_keys; for S3, check the keys.',
            ResticException::WRONG_KEY => 'The recovery key does not open the backups there.',
            ResticException::LOCKED => 'Another restic process is using these backups right now.',
            ResticException::NO_SPACE => 'The destination is full.',
            ResticException::SNAPSHOT_GONE => 'That backup is not there any more.',
            default => null,
        };

        if ($lead !== null) {
            $message = $lead.' ('.$message.')';
        }

        return new ResticException($reason, $message, $exit);
    }

    /** Errors of a refused sign-in, as S3 services word them. */
    private const AUTH_ERRORS = [
        'signature we calculated does not match', 'signaturedoesnotmatch', 'access denied', 'accessdenied',
        'invalidaccesskeyid', 'access key id you provided does not exist', '403 forbidden', 'invalid credentials',
    ];

    /** Errors of an S3 bucket that is not there. */
    private const MISSING_BUCKET = ['bucket does not exist', 'nosuchbucket'];

    /** Errors of a place that does not answer. */
    private const NETWORK_ERRORS = [
        'no such host', 'connection refused', 'i/o timeout', 'network is unreachable', 'no route to host',
        'tls: ', 'x509: ', 'server misbehaving',
    ];

    /** A connection that broke while restic was at work (a truncated file also says "unexpected EOF"). */
    private const DROPPED = ['connection lost', 'connection reset', 'connection closed', 'broken pipe', 'ssh command exited', 'timeout'];

    /** @param  list<string>  $needles */
    private static function mentions(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    private static function jsonLines(string $output): array
    {
        $lines = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '' && $line[0] === '{') {
                $json = json_decode($line, true);

                if (is_array($json)) {
                    $lines[] = $json;
                }
            }
        }

        return $lines;
    }
}
