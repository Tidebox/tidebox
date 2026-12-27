<?php

namespace App\Http\Controllers\Settings;

use App\Exceptions\BackupFailed;
use App\Http\Controllers\Controller;
use App\Http\Responses\BlobResponder;
use App\Jobs\RunBackup;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Services\Backup\BackupActivity;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\BackupSchedule;
use App\Services\Backup\Destinations;
use App\Services\Backup\RecoveryKey;
use App\Services\Backup\Restic;
use App\Services\Backup\ResticException;
use App\Services\BackupService;
use App\Services\Mail\MailServer;
use App\Services\ServerSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Settings > Backups: the backups Tidebox makes itself (destinations, the
 * nightly run, the recovery key; docs/backups.md), the database dumps (see
 * BackupService), the integrity check and, on a host with its own backup
 * job, its marker. Only the owner of the installation gets here: a backup
 * holds every account.
 */
class BackupsController extends Controller
{
    /** How many runs "Last backups" lists. */
    private const RUNS_SHOWN = 12;

    public function index(Request $request, BackupService $backups, Destinations $destinations, Restic $restic): InertiaResponse
    {
        $this->authorizeOwner($request);

        $docker = (bool) config('tidebox.ml.docker');
        $disk = $docker ? null : $destinations->disk();

        return Inertia::render('settings/Backups', [
            'dumps' => $backups->list(),
            'status' => $backups->status(),
            'paths' => $backups->paths(),
            'keep' => max(0, (int) config('tidebox.backup.keep', 30)),
            'supported' => $backups->supportsDriver(),
            'runs' => $this->recentRuns(),
            'schedule' => [
                'time' => BackupSchedule::time(),
                'timezone' => BackupSchedule::timezone(),
                'next_at' => BackupSchedule::next()->toIso8601String(),
                'check_time' => BackupSchedule::checkTime(),
                'keep' => BackupRunner::keep(),
            ],
            'recoveryKey' => [
                'exists' => RecoveryKey::exists(),
                'seen_at' => RecoveryKey::seenAt(),
            ],
            // In Docker only the backup service sees the disk: it is chosen
            // and added in the terminal (./tidebox backup disk).
            'disk' => [
                'managed' => $docker ? 'terminal' : 'web',
                'state' => $disk['state'] ?? null,
                'path' => $disk === null ? null : ($disk['host_path'] ?? $disk['mount']),
            ],
            'restic' => $restic->binary() !== null,
            'activity' => BackupActivity::now(),
            // Who is told by e-mail when a backup fails; empty: nobody.
            'alertsTo' => MailServer::configured() && config('tidebox.alerts.backup') ? MailServer::alertRecipients() : [],
        ]);
    }

    /**
     * POST settings/backups: back up now. With a destination the backup
     * service makes the whole backup (the page follows it with progress());
     * without one, the database dump is made here (it takes seconds).
     */
    public function store(Request $request, BackupService $backups): RedirectResponse
    {
        $this->authorizeOwner($request);

        if (BackupDestination::query()->where('enabled', true)->exists()) {
            if (! BackupActivity::idle()) {
                Inertia::flash('backupResult', ['ok' => false, 'code' => ResticException::BUSY]);
            } else {
                dispatch(new RunBackup(RunBackup::BACKUP, 'manual'));
                Inertia::flash('backupResult', ['ok' => true, 'code' => 'queued']);
            }

            return to_route('backups.index');
        }

        try {
            $result = $backups->run('manual');

            Inertia::flash('backupResult', [
                'ok' => true,
                'code' => 'created',
                'name' => $result['name'],
                'bytes' => $result['bytes'],
            ]);
        } catch (BackupFailed $e) {
            if ($e->reason !== BackupFailed::BUSY) {
                report($e);
            }

            Inertia::flash('backupResult', [
                'ok' => false,
                'code' => $e->reason,
                'message' => $e->getMessage(),
            ]);
        } catch (Throwable $e) {
            report($e);

            Inertia::flash('backupResult', [
                'ok' => false,
                'code' => BackupFailed::DUMP_FAILED,
                'message' => $e->getMessage(),
            ]);
        }

        return to_route('backups.index');
    }

    /** GET settings/backups/{name}: the dump file (behind a fresh password confirmation). */
    public function download(Request $request, string $name, BackupService $backups): Response
    {
        $this->authorizeOwner($request);

        $path = $backups->path($name);
        abort_if($path === null, 404);

        $disk = Storage::build([
            'driver' => 'local',
            'root' => dirname($path),
            'throw' => false,
        ]);

        $mtime = @filemtime($path);

        return BlobResponder::make($request, basename($path), basename($path), [
            'disk' => $disk,
            'mime' => 'application/octet-stream',
            'disposition' => 'attachment',
            'etag' => BlobResponder::etagFor($path.'|'.(int) $mtime.'|'.(int) @filesize($path)),
            'lastModified' => $mtime === false ? null : CarbonImmutable::createFromTimestamp($mtime),
            'cacheControl' => 'private, no-store',
        ]);
    }

    public function destroy(Request $request, string $name, BackupService $backups): RedirectResponse
    {
        $this->authorizeOwner($request);

        try {
            $deleted = $backups->delete($name);
        } catch (BackupFailed $e) {
            report($e);

            Inertia::flash('backupResult', ['ok' => false, 'code' => 'delete_failed', 'message' => $e->getMessage()]);

            return to_route('backups.index');
        }

        abort_unless($deleted, 404);

        Inertia::flash('backupResult', ['ok' => true, 'code' => 'deleted', 'name' => $name]);

        return to_route('backups.index');
    }

    /** GET settings/backups/activity: what the backup service is doing, polled by the page. */
    public function activity(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        return response()->json(BackupActivity::now())->header('Cache-Control', 'no-store');
    }

    /** PUT settings/backups/schedule: when the nightly backup runs and how many backups it keeps. */
    public function schedule(Request $request): RedirectResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'keep' => ['required', 'array'],
            'keep.daily' => ['required', 'integer', 'min:1', 'max:366'],
            'keep.weekly' => ['required', 'integer', 'min:0', 'max:260'],
            'keep.monthly' => ['required', 'integer', 'min:0', 'max:240'],
        ]);

        ServerSettings::save([
            'backup_time' => $data['time'],
            'backup_keep_daily' => (int) $data['keep']['daily'],
            'backup_keep_weekly' => (int) $data['keep']['weekly'],
            'backup_keep_monthly' => (int) $data['keep']['monthly'],
        ]);

        Inertia::flash('backupResult', ['ok' => true, 'code' => 'schedule_saved']);

        return to_route('backups.index');
    }

    /** @return list<array<string, mixed>> */
    private function recentRuns(): array
    {
        try {
            return BackupRun::query()
                ->with('destination:id,name,kind')
                ->whereIn('kind', [BackupRun::BACKUP, BackupRun::CHECK])
                ->orderByDesc('started_at')
                ->orderByDesc('id')
                ->limit(self::RUNS_SHOWN)
                ->get()
                ->map(static fn (BackupRun $run): array => [
                    'id' => $run->id,
                    'kind' => $run->kind,
                    'status' => $run->status,
                    'trigger' => $run->trigger,
                    'destination' => $run->destination?->name,
                    'destination_kind' => $run->destination?->kind,
                    'started_at' => $run->started_at?->toIso8601String(),
                    'finished_at' => $run->finished_at?->toIso8601String(),
                    'files_new' => $run->files_new,
                    'files_changed' => $run->files_changed,
                    'bytes_added' => $run->bytes_added,
                    'error_code' => $run->error_code,
                    'error' => $run->error,
                ])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless(BackupService::canManage($request->user()), 403);
    }
}
