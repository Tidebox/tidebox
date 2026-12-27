<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\RunBackup;
use App\Models\BackupDestination;
use App\Services\Backup\BackupActivity;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\Destinations;
use App\Services\Backup\RecoveryKey;
use App\Services\Backup\Restic;
use App\Services\Backup\ResticException;
use App\Services\Backup\SnapshotList;
use App\Services\Backup\SshKeys;
use App\Services\Backup\Workspace;
use App\Services\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use InvalidArgumentException;
use Throwable;

/**
 * Settings > Backups: the places backups go, as tidebox:backup-destination
 * does in the terminal. Adding and testing talk to the other end in the
 * request (a few seconds; restic gives up at once on a refused sign-in or
 * a place that does not answer) and answer JSON for the dialogs; switching
 * on and off, removing and "check now" are plain Inertia visits.
 *
 * In Docker only the backup service sees the backup disk, so the disk is
 * added and tested from the terminal there (./tidebox backup disk).
 */
class BackupDestinationsController extends Controller
{
    /** How long the host key read by scan() waits for "Connect". */
    private const SCAN_TTL = 1800;

    private const SCAN_KEY = 'cloudspace:backup-sftp-scan:';

    /** The code of an action that only the terminal can do here (the disk in Docker). */
    private const TERMINAL = 'terminal';

    /**
     * POST settings/backups/destinations/sftp/scan: read the other server's
     * host key, for the owner to compare before anything is saved, and the
     * line for its authorized_keys.
     */
    public function scan(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'user' => ['required', 'string', 'max:64'],
            'host' => ['required', 'string', 'max:255'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'path' => ['required', 'string', 'max:1000'],
        ]);

        return $this->attempt(function () use ($data): JsonResponse {
            $target = Destinations::parseSftp(trim($data['user']).'@'.$this->bracketed(trim($data['host'])).':'.trim($data['path']));
            $port = (int) $data['port'];
            $scan = SshKeys::scan($target['host'], $port);

            if ($scan['fingerprints'] === []) {
                throw new ResticException(ResticException::UNREACHABLE, 'The other server sent no host key Tidebox could read.');
            }

            $token = Str::random(40);
            Cache::put(self::SCAN_KEY.$token, $target + ['port' => $port, 'host_key' => $scan['lines']], self::SCAN_TTL);

            return response()->json([
                'token' => $token,
                'user' => $target['user'],
                'host' => $target['host'],
                'port' => $port,
                'path' => $target['path'],
                'fingerprints' => $scan['fingerprints'],
                'public_key' => SshKeys::publicKey(),
            ]);
        });
    }

    /**
     * POST settings/backups/destinations: add one and make (or find) its
     * repository. A destination that cannot be reached is not kept: the
     * dialog says why and "Connect" tries again.
     */
    public function store(Request $request, Destinations $destinations, Restic $restic): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'kind' => ['required', 'string', 'in:'.implode(',', BackupDestination::KINDS)],
            'name' => ['nullable', 'string', 'max:120'],
            'token' => ['required_if:kind,sftp', 'nullable', 'string', 'max:64'],
            'endpoint' => ['required_if:kind,s3', 'nullable', 'string', 'max:500'],
            'bucket' => ['required_if:kind,s3', 'nullable', 'string', 'max:63'],
            'prefix' => ['nullable', 'string', 'max:500'],
            'region' => ['nullable', 'string', 'max:64'],
            'access_key' => ['required_if:kind,s3', 'nullable', 'string', 'max:256'],
            'secret_key' => ['required_if:kind,s3', 'nullable', 'string', 'max:512'],
        ]);

        return $this->attempt(function () use ($data, $destinations, $restic): JsonResponse {
            $this->requireRestic($restic);
            @set_time_limit(300);

            $name = trim((string) ($data['name'] ?? ''));

            return match ($data['kind']) {
                BackupDestination::DISK => $this->addDisk($destinations, $name),
                BackupDestination::SFTP => $this->addSftp($destinations, (string) $data['token'], $name),
                default => $this->addS3($destinations, $data, $name),
            };
        });
    }

    /** POST settings/backups/destinations/{destination}/test */
    public function test(Request $request, BackupDestination $destination, Destinations $destinations, Restic $restic): JsonResponse
    {
        $this->authorizeOwner($request);

        return $this->attempt(function () use ($destination, $destinations, $restic): JsonResponse {
            $this->requireRestic($restic);
            $this->refuseDiskInDocker($destination);
            @set_time_limit(300);

            $password = RecoveryKey::ensure()['key'];
            $id = $destinations->connect($destination, $password);
            $snapshots = $restic->snapshots($destinations->repository($destination), $password);
            $newest = $snapshots === [] ? null : end($snapshots);

            return response()->json([
                'ok' => true,
                'repository' => substr($id, 0, 8),
                'snapshots' => count($snapshots),
                'newest_at' => is_array($newest) ? ($newest['time'] ?? null) : null,
            ]);
        });
    }

    /** PATCH settings/backups/destinations/{destination}: on or off, the name. */
    public function update(Request $request, BackupDestination $destination): RedirectResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'string', 'min:1', 'max:120'],
        ]);

        if (array_key_exists('name', $data)) {
            $data['name'] = trim($data['name']);
        }

        $destination->forceFill($data)->save();
        BackupService::forgetAlert();

        Inertia::flash('backupResult', ['ok' => true, 'code' => 'destination_saved']);

        return to_route('backups.index');
    }

    /** DELETE settings/backups/destinations/{destination}: forget it; its backups stay there. */
    public function destroy(Request $request, BackupDestination $destination): RedirectResponse
    {
        $this->authorizeOwner($request);

        try {
            Workspace::exclusively(static function () use ($destination): void {
                @unlink(Workspace::root().'/ssh/known_hosts-'.$destination->id);
                Cache::forget(BackupRunner::DISK_SPACE_KEY.$destination->id);
                SnapshotList::forget($destination->id);
                $destination->delete();
            });
        } catch (ResticException $e) {
            Inertia::flash('backupResult', ['ok' => false, 'code' => $e->reason, 'message' => $e->getMessage()]);

            return to_route('backups.index');
        }

        BackupService::forgetAlert();
        Inertia::flash('backupResult', ['ok' => true, 'code' => 'destination_removed']);

        return to_route('backups.index');
    }

    /** POST settings/backups/destinations/{destination}/check: read its backups back, in the backup service. */
    public function check(Request $request, BackupDestination $destination): RedirectResponse
    {
        $this->authorizeOwner($request);

        if (! BackupActivity::idle()) {
            Inertia::flash('backupResult', ['ok' => false, 'code' => ResticException::BUSY]);
        } elseif ($destination->repository_id === null) {
            Inertia::flash('backupResult', ['ok' => false, 'code' => 'no_backups']);
        } else {
            dispatch(new RunBackup(RunBackup::CHECK, 'manual', $destination->id));
            Inertia::flash('backupResult', ['ok' => true, 'code' => 'check_queued']);
        }

        return to_route('backups.index');
    }

    // ── Adding ──────────────────────────────────────────────────────────────

    private function addDisk(Destinations $destinations, string $name): JsonResponse
    {
        if ((bool) config('tidebox.ml.docker')) {
            throw new ResticException(self::TERMINAL, 'In Docker the backup disk is chosen on the server: ./tidebox backup disk');
        }

        $destinations->diskFolder(); // throws when no disk is set or it is not connected

        $existing = BackupDestination::query()->where('kind', BackupDestination::DISK)->first();
        $destination = $existing ?? BackupDestination::query()->create([
            'kind' => BackupDestination::DISK,
            'name' => $name !== '' ? $name : __('settings.backup_disk_name'),
            'settings' => [],
        ]);

        try {
            $destinations->connect($destination, RecoveryKey::ensure()['key']);
        } catch (Throwable $e) {
            if ($existing === null) {
                $destination->delete();
            }

            throw $e;
        }

        if (! $destination->enabled) {
            $destination->forceFill(['enabled' => true])->save();
        }

        return $this->added($destination);
    }

    private function addSftp(Destinations $destinations, string $token, string $name): JsonResponse
    {
        $scan = Cache::get(self::SCAN_KEY.$token);

        if (! is_array($scan)) {
            throw new InvalidArgumentException('expired');
        }

        $destination = BackupDestination::query()->create([
            'kind' => BackupDestination::SFTP,
            'name' => $name !== '' ? $name : (string) $scan['host'],
            'settings' => [
                'user' => (string) $scan['user'],
                'host' => (string) $scan['host'],
                'path' => (string) $scan['path'],
                'port' => (int) $scan['port'],
            ],
            'host_key' => (string) $scan['host_key'],
        ]);

        $this->connectOrForget($destinations, $destination);
        Cache::forget(self::SCAN_KEY.$token);

        return $this->added($destination);
    }

    /** @param  array<string, mixed>  $data */
    private function addS3(Destinations $destinations, array $data, string $name): JsonResponse
    {
        $endpoint = rtrim(trim((string) $data['endpoint']), '/');
        $prefix = trim(trim((string) ($data['prefix'] ?? '')), '/');
        $target = Destinations::parseS3($endpoint.'/'.trim((string) $data['bucket']).($prefix !== '' ? '/'.$prefix : ''));

        $destination = BackupDestination::query()->create([
            'kind' => BackupDestination::S3,
            'name' => $name !== '' ? $name : $target['bucket'],
            'settings' => $target + [
                'region' => trim((string) ($data['region'] ?? '')),
                'access_key' => trim((string) $data['access_key']),
                'secret_key' => trim((string) $data['secret_key']),
            ],
        ]);

        $this->connectOrForget($destinations, $destination);

        return $this->added($destination);
    }

    private function connectOrForget(Destinations $destinations, BackupDestination $destination): void
    {
        try {
            $destinations->connect($destination, RecoveryKey::ensure()['key']);
        } catch (Throwable $e) {
            @unlink(Workspace::root().'/ssh/known_hosts-'.$destination->id);
            $destination->delete();

            throw $e;
        }
    }

    /**
     * The answer to a destination added: with the recovery key while the
     * owner has not saved it yet, for the dialog that asks to.
     */
    private function added(BackupDestination $destination): JsonResponse
    {
        BackupService::forgetAlert();

        $key = RecoveryKey::seenAt() === null ? RecoveryKey::get() : null;

        return response()->json([
            'ok' => true,
            'id' => $destination->id,
            'name' => $destination->name,
            'recovery_key' => $key === null ? null : [
                'key' => $key,
                'sheet' => RecoveryKey::sheet($key, (string) config('app.url')),
                'filename' => BackupRecoveryKeyController::FILENAME,
            ],
        ]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Run one action and turn what goes wrong into {code, message} with
     * status 422: the reason codes of ResticException, "invalid" for what
     * was typed, "expired" when the host key read earlier is gone.
     *
     * @param  callable(): JsonResponse  $action
     */
    private function attempt(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (InvalidArgumentException $e) {
            $expired = $e->getMessage() === 'expired';

            return response()->json([
                'code' => $expired ? 'expired' : 'invalid',
                'message' => $expired ? '' : $e->getMessage(),
            ], 422);
        } catch (ResticException $e) {
            return response()->json(['code' => $e->reason, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['code' => ResticException::FAILED, 'message' => $e->getMessage()], 422);
        }
    }

    private function requireRestic(Restic $restic): void
    {
        if ($restic->binary() === null) {
            throw new ResticException(ResticException::NOT_INSTALLED, 'restic is not installed on this server.');
        }
    }

    private function refuseDiskInDocker(BackupDestination $destination): void
    {
        if ($destination->kind === BackupDestination::DISK && (bool) config('tidebox.ml.docker')) {
            throw new ResticException(self::TERMINAL, 'In Docker only the backup service sees the disk: ./tidebox backup test '.$destination->id);
        }
    }

    /** An IPv6 address goes in brackets in user@host:/path. */
    private function bracketed(string $host): string
    {
        $host = trim($host, '[]');

        return str_contains($host, ':') ? '['.$host.']' : $host;
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless(BackupService::canManage($request->user()), 403);
    }
}
