<?php

namespace App\Http\Controllers\Settings;

use App\Exceptions\BackupFailed;
use App\Http\Controllers\Controller;
use App\Http\Responses\BlobResponder;
use App\Services\BackupService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Settings > Backups: the database dumps (see BackupService), the state of
 * the dump, the off-machine copy and the integrity check, and what the
 * host's backup has to include. Only the owner of the installation gets
 * here: a dump holds every account.
 */
class BackupsController extends Controller
{
    public function index(Request $request, BackupService $backups): InertiaResponse
    {
        $this->authorizeOwner($request);

        return Inertia::render('settings/Backups', [
            'dumps' => $backups->list(),
            'status' => $backups->status(),
            'paths' => $backups->paths(),
            'keep' => max(0, (int) config('tidebox.backup.keep', 30)),
            'supported' => $backups->supportsDriver(),
        ]);
    }

    /** POST settings/backups: dump now, in the request (a dump takes seconds). */
    public function store(Request $request, BackupService $backups): RedirectResponse
    {
        $this->authorizeOwner($request);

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

    private function authorizeOwner(Request $request): void
    {
        abort_unless(BackupService::canManage($request->user()), 403);
    }
}
