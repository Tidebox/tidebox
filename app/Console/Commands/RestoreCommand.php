<?php

namespace App\Console\Commands;

use App\Models\BackupDestination;
use App\Services\Backup\Destinations;
use App\Services\Backup\RecoveryKey;
use App\Services\Backup\Repository;
use App\Services\Backup\Restic;
use App\Services\Backup\ResticException;
use App\Services\Backup\ServerRestore;
use App\Services\Backup\SshKeys;
use App\Services\Backup\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Bring a whole server back from a backup Tidebox made, into this server
 * when it has no accounts yet (a new computer, or a new data disk).
 * "./tidebox restore" runs it in the backup service, in the language of
 * the install, and then puts APP_KEY back into .env (--print-env), brings
 * the schema up to date, checks the files and starts Tidebox.
 *
 *   tidebox:restore disk                      the backup disk (./tidebox restore mounts it)
 *   tidebox:restore sftp [user@host:/folder]  another server; a new SSH key is made
 *   tidebox:restore s3 [endpoint/bucket]      S3-compatible storage
 *   tidebox:restore --print-env               KEY=value lines for .env, until --done
 *
 * It asks for the recovery key and for the backup to restore (the newest
 * by default). Only the work folder, the blob root and the database are
 * written; the destination is only read.
 */
class RestoreCommand extends Command
{
    protected $signature = 'tidebox:restore
        {from? : Where the backups are: disk, sftp or s3}
        {target? : For sftp: user@host:/folder. For s3: endpoint/bucket[/prefix]}
        {--port= : SSH port of the other server (22)}
        {--fingerprint= : The SHA256 fingerprint of the other server\'s host key, to confirm it without a question}
        {--access-key= : S3 access key}
        {--region= : S3 region, when the storage needs one}
        {--snapshot= : The backup to restore: its id, or "latest"}
        {--lang= : The language of the questions: it or en}
        {--yes : Restore without asking for a confirmation}
        {--check : Only say whether a backup can be restored here (no accounts yet)}
        {--print-env : Print the lines .env needs from the restored server (APP_KEY)}
        {--pause-backups : Switch the backups of the restored server off (another Tidebox makes them)}
        {--done : The restored server runs: remove what the restore kept}';

    protected $description = 'Restore the whole server (files and database) from a backup Tidebox made';

    /** How many backups the list offers (the newest). */
    private const LIST_MAX = 20;

    /** Tries for the recovery key and for addresses typed by hand. */
    private const TRIES = 3;

    /** When the last progress line was printed (output that is not a terminal). */
    private ?int $lastPrinted = null;

    /** A progress line is open on the terminal (it changes in place). */
    private bool $progressOpen = false;

    public function handle(ServerRestore $restore, Restic $restic, Destinations $destinations): int
    {
        $lang = (string) $this->option('lang');

        if (in_array($lang, ['it', 'en'], true)) {
            App::setLocale($lang);
        }

        if ($this->option('print-env')) {
            return $this->printEnv($restore);
        }

        if ($this->option('pause-backups')) {
            $restore->pauseBackups();

            return self::SUCCESS;
        }

        if ($this->option('done')) {
            $restore->forget();

            return self::SUCCESS;
        }

        if ($restic->binary() === null) {
            $this->error(__('restore.no_restic'));

            return self::FAILURE;
        }

        $from = (string) $this->argument('from');

        try {
            if ($restore->hasAccounts()) {
                $this->error(__('restore.has_accounts'));

                return self::FAILURE;
            }

            if ($this->option('check')) {
                return self::SUCCESS;
            }

            return Workspace::exclusively(fn (): int => $this->restore($restore, $destinations, $from));
        } catch (InvalidArgumentException $e) {
            $this->error(OutputFormatter::escape($e->getMessage()));

            return self::INVALID;
        } catch (ResticException $e) {
            $this->newLine();
            $this->error(OutputFormatter::escape($this->explain($e, $from)));

            return self::FAILURE;
        } catch (Throwable $e) {
            report($e);
            $this->newLine();
            $this->error(OutputFormatter::escape(__('restore.errors.failed', ['message' => $e->getMessage()])));

            return self::FAILURE;
        }
    }

    private function restore(ServerRestore $restore, Destinations $destinations, string $from): int
    {
        $destination = match ($from) {
            BackupDestination::DISK => $this->fromDisk($restore, $destinations),
            BackupDestination::SFTP => $this->fromSftp($restore),
            BackupDestination::S3 => $this->fromS3($restore),
            default => throw new InvalidArgumentException(__('restore.usage')),
        };

        if ($destination === null) {
            return self::FAILURE;
        }

        $repo = $restore->repository($destination);
        [$key, $snapshots] = $this->unlock($restore, $repo);

        if ($snapshots === []) {
            $this->error(__('restore.no_backups'));

            return self::FAILURE;
        }

        $snapshot = $this->pick($snapshots);

        $this->newLine();
        $this->line(__('restore.reading'));
        $stage = $restore->restoreStage($repo, $key, $snapshot);
        $this->summary($stage);

        if ($restore->hasTables()) {
            $this->line(__('restore.replaces_empty'));
        }

        if (! $this->option('yes')) {
            if (! $this->input->isInteractive()) {
                throw new InvalidArgumentException(__('restore.needs_yes'));
            }

            if (! $this->yesNo(__('restore.confirm'), true)) {
                $restore->forget();
                $this->line(__('restore.nothing_done'));

                return self::FAILURE;
            }
        }

        $this->newLine();
        $this->line(__('restore.files'));
        $files = $restore->restoreFiles($repo, $key, $snapshot, $this->progress());
        $this->endProgress();
        $this->line(__('restore.files_done', [
            'files' => $this->number($files['files'] + $files['skipped']),
            'bytes' => $this->bytes($files['bytes']),
        ]));

        $this->line(__('restore.database'));
        $restore->loadDatabase($stage);

        $this->newLine();
        $this->info(__('restore.done'));
        $this->otherServers($restore, $destination);

        return self::SUCCESS;
    }

    /**
     * The backups also go to other servers over SFTP: they know the key of
     * the old computer. This computer gets its own now, and the line to add
     * there is shown, so the next nightly backup reaches them.
     */
    private function otherServers(ServerRestore $restore, BackupDestination $source): void
    {
        try {
            $servers = $restore->otherSftpServers($source);

            if ($servers === []) {
                return;
            }

            $publicKey = SshKeys::publicKey();
        } catch (Throwable $e) {
            report($e);

            return;
        }

        $this->newLine();
        $this->line(__('restore.sftp.other_servers', ['servers' => OutputFormatter::escape(implode(', ', $servers))]));
        $this->newLine();
        $this->line(OutputFormatter::escape($publicKey));
        $this->newLine();
    }

    // ── Where the backups are ───────────────────────────────────────────────

    private function fromDisk(ServerRestore $restore, Destinations $destinations): BackupDestination
    {
        // Throws disk_unset or disk_missing when the disk is not there.
        $destinations->diskFolder();

        return $restore->destination(BackupDestination::DISK);
    }

    private function fromSftp(ServerRestore $restore): ?BackupDestination
    {
        $target = $this->typed(
            (string) $this->argument('target'),
            __('restore.sftp.ask_target'),
            static fn (string $value): array => Destinations::parseSftp($value),
        );
        $port = $this->sshPort();

        $this->line(__('restore.sftp.looking_up', ['host' => OutputFormatter::escape($target['host']).':'.$port]));
        $scan = SshKeys::scan($target['host'], $port);

        if ($scan['fingerprints'] === []) {
            throw new ResticException(ResticException::UNREACHABLE, 'The other server sent no host key Tidebox could read.');
        }

        $this->newLine();
        $this->line(__('restore.sftp.host_key'));

        foreach ($scan['fingerprints'] as $print) {
            $this->line('  '.OutputFormatter::escape($print));
        }

        $this->line(__('restore.sftp.compare'));
        $expected = trim((string) $this->option('fingerprint'));

        if ($expected !== '') {
            $matches = array_filter($scan['fingerprints'], static fn (string $p): bool => str_starts_with($p, $expected.' ') || $p === $expected);

            if ($matches === []) {
                throw new InvalidArgumentException(__('restore.sftp.fingerprint_mismatch'));
            }
        } elseif (! $this->input->isInteractive() || ! $this->yesNo(__('restore.sftp.confirm_key'), false)) {
            $this->warn(__('restore.nothing_done'));

            return null;
        }

        $publicKey = SshKeys::publicKey();

        $this->newLine();
        $this->line(__('restore.sftp.new_key', [
            'user' => OutputFormatter::escape($target['user']),
            'host' => OutputFormatter::escape($target['host']),
        ]));
        $this->newLine();
        $this->line(OutputFormatter::escape($publicKey));
        $this->newLine();

        if ($this->input->isInteractive()) {
            $this->ask(__('restore.sftp.press_enter'));
        }

        return $restore->destination(BackupDestination::SFTP, $target + ['port' => $port], $scan['lines']);
    }

    /** --port, else asked together with the address, else 22. */
    private function sshPort(): int
    {
        $given = trim((string) $this->option('port'));
        $asks = $given === '' && $this->input->isInteractive() && (string) $this->argument('target') === '';

        for ($try = 1; ; $try++) {
            $port = trim($asks ? (string) $this->ask(__('restore.sftp.ask_port'), '22') : ($given === '' ? '22' : $given));

            if (ctype_digit($port) && (int) $port >= 1 && (int) $port <= 65535) {
                return (int) $port;
            }

            if (! $asks || $try >= self::TRIES) {
                throw new InvalidArgumentException(__('restore.sftp.bad_port'));
            }

            $this->warn(__('restore.sftp.bad_port'));
        }
    }

    private function fromS3(ServerRestore $restore): BackupDestination
    {
        $target = $this->typed(
            (string) $this->argument('target'),
            __('restore.s3.ask_target'),
            static fn (string $value): array => Destinations::parseS3($value),
        );

        $accessKey = trim((string) $this->option('access-key'));

        if ($accessKey === '' && $this->input->isInteractive()) {
            $accessKey = trim((string) $this->ask(__('restore.s3.ask_access_key')));
        }

        if ($accessKey === '') {
            throw new InvalidArgumentException(__('restore.s3.no_access_key'));
        }

        $secret = $this->input->isInteractive() ? trim((string) $this->secret(__('restore.s3.ask_secret'))) : '';

        if ($secret === '') {
            throw new InvalidArgumentException(__('restore.s3.no_secret'));
        }

        $region = trim((string) $this->option('region'));

        if ($region === '' && $this->input->isInteractive()) {
            $region = trim((string) $this->ask(__('restore.s3.ask_region'), ''));
        }

        return $restore->destination(BackupDestination::S3, $target + [
            'region' => $region,
            'access_key' => $accessKey,
            'secret_key' => $secret,
        ]);
    }

    /**
     * A value given as an argument, or asked until it parses.
     *
     * @template T
     *
     * @param  callable(string): T  $parse
     * @return T
     */
    private function typed(string $given, string $question, callable $parse): mixed
    {
        if ($given !== '' || ! $this->input->isInteractive()) {
            return $parse($given);
        }

        for ($try = 1; ; $try++) {
            try {
                return $parse(trim((string) $this->ask($question)));
            } catch (InvalidArgumentException $e) {
                if ($try >= self::TRIES) {
                    throw $e;
                }

                $this->warn(OutputFormatter::escape($e->getMessage()));
            }
        }
    }

    // ── The key and the backup ──────────────────────────────────────────────

    /**
     * Ask the recovery key until it opens the backups there.
     *
     * @return array{0: string, 1: list<array{id: string, short_id: string, time: string, blobs: string, stage: string}>}
     */
    private function unlock(ServerRestore $restore, Repository $repo): array
    {
        if (! $this->input->isInteractive()) {
            throw new InvalidArgumentException(__('restore.needs_terminal'));
        }

        $this->newLine();
        $this->line(__('restore.key_intro'));

        for ($try = 1; ; $try++) {
            $key = RecoveryKey::normalise((string) $this->secret(__('restore.ask_key')));

            if ($key === null) {
                if ($try >= self::TRIES) {
                    throw new InvalidArgumentException(__('restore.key_invalid'));
                }

                $this->warn(__('restore.key_invalid'));

                continue;
            }

            $this->line(__('restore.opening'));

            try {
                return [$key, $restore->snapshots($repo, $key)];
            } catch (ResticException $e) {
                if ($e->reason !== ResticException::WRONG_KEY || $try >= self::TRIES) {
                    throw $e;
                }

                $this->warn(__('restore.errors.wrong_key'));
            }
        }
    }

    /**
     * @param  list<array{id: string, short_id: string, time: string, blobs: string, stage: string}>  $snapshots  newest first
     * @return array{id: string, short_id: string, time: string, blobs: string, stage: string}
     */
    private function pick(array $snapshots): array
    {
        $wanted = trim((string) $this->option('snapshot'));

        if ($wanted !== '' && $wanted !== 'latest') {
            foreach ($snapshots as $snapshot) {
                if (str_starts_with($snapshot['id'], $wanted)) {
                    return $snapshot;
                }
            }

            throw new InvalidArgumentException(__('restore.no_such_backup', ['id' => $wanted]));
        }

        if ($wanted === 'latest' || count($snapshots) === 1 || ! $this->input->isInteractive()) {
            return $snapshots[0];
        }

        $shown = array_slice($snapshots, 0, self::LIST_MAX);
        $labels = array_map(fn (array $s): string => $this->when($s['time']).'  ('.$s['short_id'].')', $shown);

        $this->newLine();
        $this->line(__('restore.backups_found', ['count' => count($snapshots)]));
        $chosen = $this->choice(__('restore.which'), $labels, 0);

        return $shown[(int) array_search($chosen, $labels, true)];
    }

    /** @param  array{made_at: string, version: string, app_url: string, counts: array<string, int>}  $stage */
    private function summary(array $stage): void
    {
        $counts = $stage['counts'];

        $this->newLine();
        $this->line(__('restore.summary', [
            'date' => $this->when($stage['made_at']),
            'url' => OutputFormatter::escape($stage['app_url'] !== '' ? $stage['app_url'] : '?'),
            'version' => OutputFormatter::escape($stage['version'] !== '' ? $stage['version'] : '?'),
        ]));

        if (isset($counts['files_content'])) {
            $this->line(__('restore.summary_counts', [
                'accounts' => $this->number($counts['users'] ?? 0),
                'files' => $this->number($counts['files_content']),
                'folders' => $this->number($counts['folders'] ?? 0),
            ]));
        }
    }

    // ── Progress ────────────────────────────────────────────────────────────

    /** @return callable(array<string, mixed>): void */
    private function progress(): callable
    {
        $decorated = $this->output->isDecorated();

        return function (array $status) use ($decorated): void {
            $line = '  '.__('restore.progress', [
                'percent' => (string) (int) floor(100 * (float) ($status['percent_done'] ?? 0)),
                'files' => $this->number((int) ($status['files_restored'] ?? 0) + (int) ($status['files_skipped'] ?? 0)),
                'total' => $this->number((int) ($status['total_files'] ?? 0)),
                'bytes' => $this->bytes((int) ($status['bytes_restored'] ?? 0) + (int) ($status['bytes_skipped'] ?? 0)),
                'total_bytes' => $this->bytes((int) ($status['total_bytes'] ?? 0)),
            ]);

            if ($decorated) {
                // One line that changes in place.
                $this->output->write("\r\033[2K".$line, false, OutputInterface::OUTPUT_RAW);
                $this->progressOpen = true;

                return;
            }

            // A log, not a terminal: a line every minute.
            if ($this->lastPrinted === null || time() - $this->lastPrinted >= 60) {
                $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
                $this->lastPrinted = time();
            }
        };
    }

    private function endProgress(): void
    {
        if ($this->progressOpen) {
            $this->output->writeln('');
            $this->progressOpen = false;
        }
    }

    // ── For the helper ──────────────────────────────────────────────────────

    private function printEnv(ServerRestore $restore): int
    {
        $env = $restore->env();

        if ($env === null || $env['APP_KEY'] === '') {
            $this->error(__('restore.no_env'));

            return self::FAILURE;
        }

        foreach ($env as $name => $value) {
            $this->output->writeln($name.'='.$value, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }

    // ── Words ───────────────────────────────────────────────────────────────

    /** A yes/no question that takes "s" (sì) as well as "y". */
    private function yesNo(string $question, bool $default): bool
    {
        $hint = $default ? __('restore.yes_no_default_yes') : __('restore.yes_no_default_no');

        while (true) {
            $answer = strtolower(trim((string) $this->ask($question.' '.$hint)));

            if ($answer === '') {
                return $default;
            }

            if (in_array($answer[0], ['s', 'y'], true)) {
                return true;
            }

            if ($answer[0] === 'n') {
                return false;
            }
        }
    }

    private function explain(ResticException $e, string $from): string
    {
        $detail = $e->getMessage();

        return match ($e->reason) {
            ResticException::WRONG_KEY => __('restore.errors.wrong_key'),
            ResticException::REPO_MISSING => __('restore.errors.repo_missing'),
            ResticException::DISK_UNSET, ResticException::DISK_MISSING => __('restore.errors.disk_missing'),
            ResticException::UNREACHABLE => __('restore.errors.unreachable', ['message' => $detail]),
            ResticException::AUTH_FAILED => $from === BackupDestination::SFTP
                ? __('restore.errors.auth_failed_sftp')
                : __('restore.errors.auth_failed_s3'),
            ResticException::HOST_KEY_CHANGED => __('restore.errors.host_key_changed'),
            ResticException::BUSY => __('restore.errors.busy'),
            ResticException::NO_SPACE => __('restore.errors.no_space'),
            default => __('restore.errors.failed', ['message' => $detail]),
        };
    }

    /** A date and time as restic or server.json wrote it, in the zone it was made in. */
    private function when(string $iso): string
    {
        try {
            return CarbonImmutable::parse($iso)->format(__('restore.date_format'));
        } catch (Throwable) {
            return $iso;
        }
    }

    private function number(int $value): string
    {
        return number_format($value, 0, ',', App::getLocale() === 'it' ? '.' : ',');
    }

    private function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        $text = $unit === 0 ? (string) (int) $value : number_format($value, $value < 10 ? 2 : 1, '.', '');

        return (App::getLocale() === 'it' ? str_replace('.', ',', $text) : $text).' '.$units[$unit];
    }
}
