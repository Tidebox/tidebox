<?php

namespace App\Services\Backup;

use App\Models\BackupDestination;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * SSH for backups to another server (SFTP).
 *
 * Tidebox signs in with its own ed25519 key (work/ssh/id_ed25519, made on
 * first use, without a passphrase: the backup runs at night with nobody to
 * type one); the owner puts the public line in the other server's
 * authorized_keys. The other server is trusted only with the host key the
 * owner confirmed when adding it (stored on the destination, written to a
 * known_hosts file of its own for every connection, StrictHostKeyChecking
 * on): a server that answers with another key is refused.
 */
final class SshKeys
{
    /** The public key line to paste into authorized_keys; the key is made when missing. */
    public static function publicKey(): string
    {
        $private = self::privateKeyPath();
        $public = $private.'.pub';

        if (! is_file($private)) {
            $keygen = self::tool('ssh-keygen');
            @unlink($public);

            $result = Process::timeout(60)->run([
                $keygen, '-q', '-t', 'ed25519', '-N', '', '-C', 'tidebox-backup@'.self::hostLabel(), '-f', $private,
            ]);

            if (! $result->successful() || ! is_file($private)) {
                throw new ResticException(ResticException::FAILED, 'The SSH key could not be made: '.trim($result->errorOutput()));
            }

            @chmod($private, 0600);
        }

        if (! is_file($public)) {
            $result = Process::timeout(30)->run([self::tool('ssh-keygen'), '-y', '-f', $private]);

            if (! $result->successful()) {
                throw new ResticException(ResticException::FAILED, 'The public SSH key could not be read: '.trim($result->errorOutput()));
            }

            file_put_contents($public, trim($result->output()).' tidebox-backup@'.self::hostLabel()."\n");
        }

        return trim((string) file_get_contents($public));
    }

    /**
     * The host keys the other server presents now, for the owner to
     * confirm.
     *
     * @return array{lines: string, fingerprints: list<string>}
     */
    public static function scan(string $host, int $port): array
    {
        $result = Process::timeout(30)->run([
            self::tool('ssh-keyscan'), '-T', '10', '-p', (string) $port, '-t', 'ed25519,ecdsa,rsa', '--', $host,
        ]);

        $lines = [];

        foreach (preg_split('/\R/', $result->output()) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '' && $line[0] !== '#') {
                $lines[] = $line;
            }
        }

        if ($lines === []) {
            // One line per key type tried: the first says it.
            $error = trim((string) strtok(trim($result->errorOutput()), "\n"));

            throw new ResticException(
                ResticException::UNREACHABLE,
                "{$host}:{$port} did not answer as an SSH server".($error !== '' ? ': '.mb_strimwidth($error, 0, 300, '…') : '.'),
            );
        }

        $joined = implode("\n", $lines)."\n";

        return ['lines' => $joined, 'fingerprints' => self::fingerprints($joined)];
    }

    /**
     * "SHA256:... (ED25519)" for each key of a known_hosts text.
     *
     * @return list<string>
     */
    public static function fingerprints(string $knownHosts): array
    {
        $file = Workspace::ensure().'/tmp/hosts-'.Str::random(16);
        file_put_contents($file, $knownHosts);

        try {
            $result = Process::timeout(30)->run([self::tool('ssh-keygen'), '-l', '-E', 'sha256', '-f', $file]);
        } finally {
            @unlink($file);
        }

        $prints = [];

        foreach (preg_split('/\R/', $result->output()) ?: [] as $line) {
            // "256 SHA256:abc... [host]:2222 (ED25519)"
            if (preg_match('/^\d+\s+(SHA256:\S+)\s+.*\((\w+)\)\s*$/', trim($line), $m)) {
                $prints[] = $m[1].' ('.$m[2].')';
            }
        }

        return array_values(array_unique($prints));
    }

    /**
     * The value of restic's sftp.args for a destination: the key, its own
     * known_hosts, no prompts, keep-alives.
     */
    public static function sftpArgs(BackupDestination $destination): string
    {
        $hostKey = trim((string) $destination->host_key);

        if ($hostKey === '') {
            throw new ResticException(ResticException::HOST_KEY_CHANGED, 'The host key of this server was never confirmed. Add the destination again.');
        }

        $private = self::privateKeyPath();

        if (! is_file($private)) {
            // Gone with the work folder, or a server restored on a new
            // computer: a new key, which the other server refuses until its
            // line (./tidebox restore and ./tidebox backup test show it) is
            // added there.
            self::publicKey();
        }

        $knownHosts = Workspace::ensure().'/ssh/known_hosts-'.$destination->id;
        file_put_contents($knownHosts, $hostKey."\n");
        @chmod($knownHosts, 0600);

        // restic splits sftp.args on spaces, and quotes inside a word are
        // passed on as they are: the paths must not need quoting.
        foreach ([$private, $knownHosts] as $path) {
            if (preg_match('/[\s"\'\\\\]/', $path)) {
                throw new ResticException(ResticException::FAILED, "The backup work folder must have no spaces or quotes in its path ({$path}); set TIDEBOX_BACKUP_WORK_PATH.");
            }
        }

        return implode(' ', [
            '-i', $private,
            '-o', 'IdentitiesOnly=yes',
            '-o', 'UserKnownHostsFile='.$knownHosts,
            '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'BatchMode=yes',
            '-o', 'ConnectTimeout=20',
            '-o', 'ServerAliveInterval=60',
            '-o', 'ServerAliveCountMax=5',
        ]);
    }

    public static function privateKeyPath(): string
    {
        return Workspace::ensure().'/ssh/id_ed25519';
    }

    private static function tool(string $name): string
    {
        return (new ExecutableFinder)->find($name)
            ?? throw new ResticException(ResticException::NOT_INSTALLED, "{$name} is not installed (package openssh-client).");
    }

    private static function hostLabel(): string
    {
        try {
            $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        } catch (Throwable) {
            $host = '';
        }

        return (string) preg_replace('/[^A-Za-z0-9.\-]/', '', $host !== '' ? $host : 'tidebox');
    }
}
