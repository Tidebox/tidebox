<?php

namespace App\Services\Backup;

use App\Models\BackupDestination;
use InvalidArgumentException;

/**
 * Turns a backup destination into a restic repository, checks that it can
 * be written, and makes the repository the first time.
 *
 * Where each kind keeps its snapshots:
 *  - disk: "<disk_mount>/tidebox-backup/restic". The folder
 *    "<disk_mount>/tidebox-backup" is prepared by "./tidebox backup disk",
 *    which also writes the marker ".tidebox-backup-disk" in it. Without the
 *    marker nothing is written: when the disk is not plugged in, its mount
 *    point is an empty folder of the system disk, and a backup there would
 *    fill the system disk and protect nothing.
 *  - sftp: "sftp://user@host:port/path" (an absolute path, or one relative
 *    to the home folder of user), over Tidebox's own SSH key.
 *  - s3: "s3:https://endpoint/bucket/prefix", keys in the environment.
 */
final class Destinations
{
    public const DISK_FOLDER = 'tidebox-backup';

    public const DISK_MARKER = '.tidebox-backup-disk';

    public function __construct(private Restic $restic) {}

    public function repository(BackupDestination $destination): Repository
    {
        $s = $destination->settings;

        return match ($destination->kind) {
            BackupDestination::DISK => new Repository($this->diskFolder().'/restic'),
            BackupDestination::SFTP => new Repository(
                self::sftpUrl((string) $s['user'], (string) $s['host'], (int) ($s['port'] ?? 22), (string) $s['path']),
                options: ['sftp.args' => SshKeys::sftpArgs($destination)],
            ),
            BackupDestination::S3 => new Repository(
                's3:'.rtrim((string) $s['endpoint'], '/').'/'.$s['bucket'].(($s['prefix'] ?? '') !== '' ? '/'.$s['prefix'] : ''),
                env: array_filter([
                    'AWS_ACCESS_KEY_ID' => (string) ($s['access_key'] ?? ''),
                    'AWS_SECRET_ACCESS_KEY' => (string) ($s['secret_key'] ?? ''),
                    'AWS_DEFAULT_REGION' => (string) ($s['region'] ?? ''),
                ], static fn (string $v): bool => $v !== '') + [
                    // Credentials of the machine never stand in for the ones given here.
                    'AWS_SESSION_TOKEN' => false,
                    'AWS_PROFILE' => false,
                    'AWS_SHARED_CREDENTIALS_FILE' => false,
                ],
            ),
            default => throw new ResticException(ResticException::FAILED, "Unknown destination kind {$destination->kind}."),
        };
    }

    /**
     * Make sure the destination holds the repository it was set up with:
     * made now when the destination never had one, refused when it had one
     * and it is gone or another is there. Returns the repository id.
     */
    public function connect(BackupDestination $destination, string $password): string
    {
        $repo = $this->repository($destination);
        $this->reachable($destination);
        $id = $this->restic->repositoryId($repo, $password);

        if ($id === null) {
            if ($destination->repository_id !== null) {
                throw new ResticException(
                    ResticException::REPO_MISSING,
                    'The backups of this destination are not there any more ('.$destination->location().'). '
                    .'If this is a new disk or an emptied folder, start over with: tidebox:backup-destination init '.$destination->id,
                );
            }

            $id = $this->restic->init($repo, $password);
        } elseif ($destination->repository_id !== null && ! hash_equals($destination->repository_id, $id)) {
            throw new ResticException(
                ResticException::REPO_CHANGED,
                'Another set of backups is at '.$destination->location().' than the one this server made there. Nothing was written.',
            );
        }

        if ($destination->repository_id !== $id) {
            $destination->forceFill(['repository_id' => $id])->save();
        }

        return $id;
    }

    /**
     * A quick look at whether the other end answers at all. restic retries
     * a backend that does not answer for many minutes; this says
     * "unreachable" in a few seconds instead. SFTP needs none: ssh gives up
     * after its ConnectTimeout.
     */
    public function reachable(BackupDestination $destination): void
    {
        if ($destination->kind !== BackupDestination::S3) {
            return;
        }

        $endpoint = (string) ($destination->settings['endpoint'] ?? '');
        $parts = parse_url($endpoint);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        $port = is_array($parts) ? (int) ($parts['port'] ?? (strtolower((string) ($parts['scheme'] ?? 'https')) === 'http' ? 80 : 443)) : 443;

        if ($host === '') {
            throw new ResticException(ResticException::FAILED, "The storage address {$endpoint} is not valid.");
        }

        $socket = @fsockopen(str_contains($host, ':') ? '['.$host.']' : $host, $port, $errno, $error, 10);

        if ($socket === false) {
            throw new ResticException(ResticException::UNREACHABLE, "The storage at {$host}:{$port} did not answer".($error !== '' ? ": {$error}" : '.'));
        }

        fclose($socket);
    }

    // ── The backup disk ─────────────────────────────────────────────────────

    /**
     * The state of the backup disk.
     *
     * @return array{state: 'unset'|'missing'|'ready', mount: ?string, host_path: ?string}
     */
    public function disk(): array
    {
        $mount = $this->diskMount();
        $host = trim((string) config('tidebox.backup.disk_host'));

        if ($mount === null) {
            return ['state' => 'unset', 'mount' => null, 'host_path' => $host !== '' ? $host : null];
        }

        clearstatcache(true, $mount.'/'.self::DISK_FOLDER.'/'.self::DISK_MARKER);

        return [
            'state' => is_file($mount.'/'.self::DISK_FOLDER.'/'.self::DISK_MARKER) ? 'ready' : 'missing',
            'mount' => $mount,
            'host_path' => $host !== '' ? $host : null,
        ];
    }

    /** "<mount>/tidebox-backup", after checking the disk is there. */
    public function diskFolder(): string
    {
        $disk = $this->disk();

        if ($disk['state'] === 'unset') {
            throw new ResticException(ResticException::DISK_UNSET, 'No backup disk was chosen on this server. Choose one with: ./tidebox backup disk');
        }

        if ($disk['state'] === 'missing') {
            throw new ResticException(
                ResticException::DISK_MISSING,
                'The backup disk is not connected ('.($disk['host_path'] ?? $disk['mount']).' has no '.self::DISK_FOLDER.'/'.self::DISK_MARKER.').',
            );
        }

        return $disk['mount'].'/'.self::DISK_FOLDER;
    }

    private function diskMount(): ?string
    {
        $mount = rtrim(trim((string) config('tidebox.backup.disk_mount')), '/');

        if ($mount === '') {
            // Bare metal: the disk is reached at its own path.
            $mount = rtrim(trim((string) config('tidebox.backup.disk_host')), '/');
        }

        return $mount !== '' ? $mount : null;
    }

    // ── Parsing what people type ────────────────────────────────────────────

    /**
     * "user@host:/path" or "user@host:path" (relative to the home folder),
     * IPv6 hosts in brackets.
     *
     * @return array{user: string, host: string, path: string}
     */
    public static function parseSftp(string $target): array
    {
        $target = trim($target);

        if (str_starts_with($target, 'sftp:')) {
            $target = substr($target, 5);
        }

        if (! preg_match('/^([A-Za-z0-9._][A-Za-z0-9._\-]{0,63})@(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9](?:[A-Za-z0-9.\-]{0,252}))(?::(.*))?$/', $target, $m)) {
            throw new InvalidArgumentException('Write the other server as user@host:/folder (for example backup@nas.local:/volume1/tidebox).');
        }

        $path = trim($m[3] ?? '');

        if ($path === '' || str_contains($path, "\0") || preg_match('/[\r\n]/', $path)) {
            throw new InvalidArgumentException('Give the folder on the other server after a colon, for example backup@nas.local:/volume1/tidebox.');
        }

        return ['user' => $m[1], 'host' => trim($m[2], '[]'), 'path' => $path];
    }

    /**
     * "https://endpoint/bucket[/prefix]" (https:// assumed when missing).
     *
     * @return array{endpoint: string, bucket: string, prefix: string}
     */
    public static function parseS3(string $target): array
    {
        $target = trim($target);

        if (str_starts_with($target, 's3:')) {
            $target = substr($target, 3);
        }

        if (! preg_match('#^[a-z]+://#i', $target)) {
            $target = 'https://'.$target;
        }

        $parts = parse_url($target);
        $path = trim((string) ($parts['path'] ?? ''), '/');

        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['https', 'http'], true)
            || ($parts['host'] ?? '') === '' || $path === '') {
            throw new InvalidArgumentException('Write the storage as endpoint/bucket, for example s3.example.org/my-bucket or https://s3.example.org/my-bucket/tidebox.');
        }

        [$bucket, $prefix] = array_pad(explode('/', $path, 2), 2, '');

        if (! preg_match('/^[a-z0-9][a-z0-9.\-]{1,62}$/', $bucket)) {
            throw new InvalidArgumentException("\"{$bucket}\" is not a valid bucket name (lower-case letters, digits, dots and dashes).");
        }

        $endpoint = strtolower((string) $parts['scheme']).'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return ['endpoint' => $endpoint, 'bucket' => $bucket, 'prefix' => trim($prefix, '/')];
    }

    public static function sftpUrl(string $user, string $host, int $port, string $path): string
    {
        $host = str_contains($host, ':') ? '['.$host.']' : $host;

        // In the URL form the path after the port is relative to the home
        // folder; an absolute path needs a second slash.
        return 'sftp://'.$user.'@'.$host.':'.$port.'/'.(str_starts_with($path, '/') ? '/'.ltrim($path, '/') : $path);
    }
}
