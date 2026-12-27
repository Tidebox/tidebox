<?php

namespace App\Console\Commands;

use App\Models\BackupDestination;
use App\Services\Backup\Destinations;
use App\Services\Backup\RecoveryKey;
use App\Services\Backup\Restic;
use App\Services\Backup\ResticException;
use App\Services\Backup\SnapshotList;
use App\Services\Backup\SshKeys;
use App\Services\Backup\Workspace;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * The places backups go, from the terminal (Settings > Backups does the
 * same in the browser). "./tidebox backup list|add|remove|key|test" runs
 * this in the backup service.
 *
 *   list                                  the destinations and their last backup
 *   add disk [--name=]                    the backup disk of this computer
 *                                         (chosen first with ./tidebox backup disk)
 *   add sftp user@host:/folder [--port=] [--name=] [--fingerprint=]
 *                                         another server, over SSH
 *   add s3 endpoint/bucket[/prefix] --access-key= [--region=] [--name=]
 *                                         S3-compatible storage (asks the secret key)
 *   test <id>                             connect, make the repository if needed
 *   enable <id> | disable <id>            include it in the nightly backup or not
 *   init <id>                             start a new set of backups there (a new disk)
 *   remove <id>                           forget it (its backups stay where they are)
 *   key                                   show the recovery key
 */
class BackupDestinationCommand extends Command
{
    protected $signature = 'tidebox:backup-destination
        {action=list : list, add, test, enable, disable, init, remove or key}
        {kind? : For add: disk, sftp or s3. For the others: the destination id}
        {target? : For add sftp: user@host:/folder. For add s3: endpoint/bucket[/prefix]}
        {--name= : A name for the destination}
        {--port=22 : SSH port of the other server}
        {--fingerprint= : The SHA256 fingerprint of the other server\'s host key, to confirm it without a question}
        {--access-key= : S3 access key}
        {--region= : S3 region, when the storage needs one}
        {--secret-stdin : Read the S3 secret key from standard input}
        {--force : Do not ask for confirmation (remove, init)}';

    protected $description = 'Add, list, test and remove the places backups go';

    public function handle(Destinations $destinations, Restic $restic): int
    {
        if ($restic->binary() === null && ! in_array($this->argument('action'), ['list', 'key', 'remove'], true)) {
            $this->error('restic is not installed. In the Docker image it is; on another system install it (https://restic.net) or set TIDEBOX_BACKUP_RESTIC.');

            return self::FAILURE;
        }

        try {
            return match ($this->argument('action')) {
                'list' => $this->list($destinations),
                'add' => $this->add($destinations),
                'test' => $this->test($destinations, $restic),
                'enable', 'disable' => $this->toggle($this->argument('action') === 'enable'),
                'init' => $this->reinit($destinations),
                'remove' => $this->remove(),
                'key' => $this->key(),
                default => $this->usage(),
            };
        } catch (InvalidArgumentException $e) {
            $this->error(OutputFormatter::escape($e->getMessage()));

            return self::INVALID;
        } catch (ResticException $e) {
            $this->error(OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }
    }

    private function list(Destinations $destinations): int
    {
        $disk = $destinations->disk();
        $rows = BackupDestination::query()->with('lastBackup')->orderBy('id')->get();

        $this->line('Backup disk of this computer: '.match ($disk['state']) {
            'unset' => 'none chosen (./tidebox backup disk)',
            'missing' => OutputFormatter::escape((string) ($disk['host_path'] ?? $disk['mount'])).', not connected',
            default => OutputFormatter::escape((string) ($disk['host_path'] ?? $disk['mount'])).', ready',
        });

        if ($rows->isEmpty()) {
            $this->line('No destination yet. Add one with ./tidebox backup disk or ./tidebox backup add sftp user@host:/folder');

            return self::SUCCESS;
        }

        $this->table(['Id', 'Name', 'Kind', 'Where', 'On', 'Last backup'], $rows->map(function (BackupDestination $d): array {
            $last = $d->lastBackup;

            return [
                $d->id,
                $d->name,
                $d->kind,
                $d->location(),
                $d->enabled ? 'yes' : 'no',
                $last === null ? 'never' : $last->started_at->toDateTimeString().' '.$last->status.($last->error_code ? " ({$last->error_code})" : ''),
            ];
        })->all());

        return self::SUCCESS;
    }

    // ── add ─────────────────────────────────────────────────────────────────

    private function add(Destinations $destinations): int
    {
        $kind = (string) $this->argument('kind');

        return match ($kind) {
            BackupDestination::DISK => $this->addDisk($destinations),
            BackupDestination::SFTP => $this->addSftp($destinations),
            BackupDestination::S3 => $this->addS3($destinations),
            default => throw new InvalidArgumentException('Say what to add: disk, sftp user@host:/folder, or s3 endpoint/bucket.'),
        };
    }

    private function addDisk(Destinations $destinations): int
    {
        $destinations->diskFolder(); // throws when no disk is chosen or connected

        $existing = BackupDestination::query()->where('kind', BackupDestination::DISK)->first();

        if ($existing !== null) {
            $this->info("The backup disk is already a destination (id {$existing->id}).");

            if (! $existing->enabled) {
                $existing->forceFill(['enabled' => true])->save();
                $this->line('It was switched off; it is on again.');
            }

            return $this->connect($destinations, $existing);
        }

        $destination = BackupDestination::query()->create([
            'kind' => BackupDestination::DISK,
            'name' => $this->nameOption('Backup disk'),
            'settings' => [],
        ]);

        $this->info("Added the backup disk (id {$destination->id}).");
        $this->showKeyIfNew();

        return $this->connect($destinations, $destination);
    }

    private function addSftp(Destinations $destinations): int
    {
        $target = Destinations::parseSftp((string) $this->argument('target'));
        $port = (int) $this->option('port');

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('The SSH port is a number from 1 to 65535.');
        }

        $this->line('Looking up '.OutputFormatter::escape($target['host']).":{$port}…");
        $scan = SshKeys::scan($target['host'], $port);

        if ($scan['fingerprints'] === []) {
            throw new ResticException(ResticException::UNREACHABLE, 'The other server sent no host key Tidebox could read.');
        }

        $this->newLine();
        $this->line('The server answers with this key:');

        foreach ($scan['fingerprints'] as $print) {
            $this->line('  '.OutputFormatter::escape($print));
        }

        $this->line('Compare it with the one the other server shows (on that server: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub).');

        $expected = trim((string) $this->option('fingerprint'));

        if ($expected !== '') {
            $matches = array_filter($scan['fingerprints'], static fn (string $p): bool => str_starts_with($p, $expected.' ') || $p === $expected);

            if ($matches === []) {
                throw new InvalidArgumentException('The server\'s key is not the fingerprint given with --fingerprint. Nothing was added.');
            }
        } elseif (! $this->input->isInteractive() || ! $this->confirm('Is this the server you mean?', false)) {
            $this->warn('Nothing was added. Run it again and answer yes, or pass --fingerprint=SHA256:…');

            return self::FAILURE;
        }

        $publicKey = SshKeys::publicKey();

        $destination = BackupDestination::query()->create([
            'kind' => BackupDestination::SFTP,
            'name' => $this->nameOption($target['host']),
            'settings' => $target + ['port' => $port],
            'host_key' => $scan['lines'],
        ]);

        $this->info("Added {$destination->location()} (id {$destination->id}).");
        $this->showKeyIfNew();

        $this->newLine();
        $this->line('Tidebox signs in to the other server with its own key. Add this line to');
        $this->line('~/.ssh/authorized_keys of '.OutputFormatter::escape($target['user']).' on '.OutputFormatter::escape($target['host']).':');
        $this->newLine();
        $this->line(OutputFormatter::escape($publicKey));
        $this->newLine();

        if ($this->input->isInteractive()) {
            $this->ask('Press Enter when the line is there');
        }

        return $this->connect($destinations, $destination);
    }

    private function addS3(Destinations $destinations): int
    {
        $target = Destinations::parseS3((string) $this->argument('target'));
        $accessKey = trim((string) $this->option('access-key'));
        $region = trim((string) $this->option('region'));

        if ($accessKey === '') {
            throw new InvalidArgumentException('Give the access key with --access-key=…');
        }

        if ($this->option('secret-stdin')) {
            $secret = trim((string) stream_get_contents(STDIN));
        } elseif ($this->input->isInteractive()) {
            $secret = trim((string) $this->secret('Secret key'));
        } else {
            throw new InvalidArgumentException('Give the secret key when asked, or on standard input with --secret-stdin.');
        }

        if ($secret === '') {
            throw new InvalidArgumentException('The secret key is empty. Nothing was added.');
        }

        $destination = BackupDestination::query()->create([
            'kind' => BackupDestination::S3,
            'name' => $this->nameOption($target['bucket']),
            'settings' => $target + ['region' => $region, 'access_key' => $accessKey, 'secret_key' => $secret],
        ]);

        $this->info("Added {$destination->location()} (id {$destination->id}).");
        $this->showKeyIfNew();

        return $this->connect($destinations, $destination);
    }

    /** Make or check the repository; a failure leaves the destination in place to test later. */
    private function connect(Destinations $destinations, BackupDestination $destination): int
    {
        $this->line('Connecting…');

        try {
            $id = $destinations->connect($destination, RecoveryKey::ensure()['key']);
        } catch (ResticException $e) {
            $this->error(OutputFormatter::escape($e->getMessage()));
            $this->line("The destination is saved. When the problem is solved: ./tidebox backup test {$destination->id}");

            return self::FAILURE;
        }

        $this->info('Ready: backups go there every night (repository '.substr($id, 0, 8).'). To back up now: ./tidebox backup now');

        return self::SUCCESS;
    }

    private function showKeyIfNew(): void
    {
        $key = RecoveryKey::ensure();

        if (! $key['created']) {
            return;
        }

        $this->newLine();
        $this->warn('Your recovery key. Without it the backups cannot be opened, by you or by anyone:');
        $this->newLine();
        $this->line('    '.$key['key']);
        $this->newLine();
        $this->warn('Write it down or keep it in a password manager, away from this server.');
        $this->line('You can show it again with: ./tidebox backup key');
        $this->newLine();
    }

    // ── the others ──────────────────────────────────────────────────────────

    private function test(Destinations $destinations, Restic $restic): int
    {
        $destination = $this->destination();
        $password = RecoveryKey::ensure()['key'];

        $this->line('Connecting to '.OutputFormatter::escape($destination->location()).'…');

        try {
            $id = $destinations->connect($destination, $password);
        } catch (ResticException $e) {
            // Another server that refuses this computer: the line it needs
            // (a server restored on a new computer has a key of its own).
            if ($e->reason === ResticException::AUTH_FAILED && $destination->kind === BackupDestination::SFTP) {
                $this->line('The other server needs this line in ~/.ssh/authorized_keys of '.OutputFormatter::escape((string) ($destination->settings['user'] ?? '')).':');
                $this->line(OutputFormatter::escape(SshKeys::publicKey()));
            }

            throw $e;
        }

        $snapshots = $restic->snapshots($destinations->repository($destination), $password);

        $this->info('It works (repository '.substr($id, 0, 8).').');
        $this->line(count($snapshots) === 0
            ? 'No backup there yet.'
            : count($snapshots).' backups there, the newest from '.OutputFormatter::escape((string) end($snapshots)['time']).'.');

        return self::SUCCESS;
    }

    private function toggle(bool $on): int
    {
        $destination = $this->destination();
        $destination->forceFill(['enabled' => $on])->save();
        $this->info($destination->name.($on ? ' is part of the nightly backup again.' : ' is left out of the nightly backup.'));

        return self::SUCCESS;
    }

    private function reinit(Destinations $destinations): int
    {
        $destination = $this->destination();

        $this->warn('This starts a new set of backups at '.$destination->location().'.');
        $this->line('Use it after replacing the disk or emptying the folder. The old backups, if still there, are not touched but Tidebox stops using them.');

        if (! $this->option('force') && ! $this->confirm('Go on?', false)) {
            return self::FAILURE;
        }

        return Workspace::exclusively(function () use ($destinations, $destination): int {
            $destination->forceFill(['repository_id' => null])->save();

            return $this->connect($destinations, $destination);
        });
    }

    private function remove(): int
    {
        $destination = $this->destination();

        if (! $this->option('force') && ! $this->confirm("Remove {$destination->name} ({$destination->location()})? Its backups stay where they are.", false)) {
            return self::FAILURE;
        }

        Workspace::exclusively(function () use ($destination): void {
            @unlink(Workspace::root().'/ssh/known_hosts-'.$destination->id);
            SnapshotList::forget($destination->id);
            $destination->delete();
        });

        $this->info('Removed. The backups already made there are still there; delete them by hand if you no longer want them.');

        return self::SUCCESS;
    }

    private function key(): int
    {
        $key = RecoveryKey::get();

        if ($key === null) {
            $this->line('There is no recovery key yet: it is made with the first destination.');

            return self::SUCCESS;
        }

        $this->line(OutputFormatter::escape(RecoveryKey::sheet($key, (string) config('app.url'))));

        return self::SUCCESS;
    }

    private function usage(): int
    {
        $this->error('Unknown action. Use list, add, test, enable, disable, init, remove or key.');

        return self::INVALID;
    }

    private function destination(): BackupDestination
    {
        $id = (string) $this->argument('kind');

        if (! ctype_digit($id)) {
            throw new InvalidArgumentException('Give the id of the destination (see ./tidebox backup list).');
        }

        return BackupDestination::query()->find((int) $id)
            ?? throw new InvalidArgumentException("There is no destination {$id} (see ./tidebox backup list).");
    }

    private function nameOption(string $default): string
    {
        $name = trim((string) $this->option('name'));

        return mb_substr($name !== '' ? $name : $default, 0, 120);
    }
}
