<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Backup\RecoveryKey;
use App\Services\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Settings > Backups: the recovery key, the password of every backup.
 * Showing and downloading it sit behind a fresh password confirmation
 * (the routes add RequirePassword); both count as the owner having saved it.
 */
class BackupRecoveryKeyController extends Controller
{
    public const FILENAME = 'tidebox-recovery-key.txt';

    /** GET settings/backups/recovery-key: tidebox-recovery-key.txt */
    public function download(Request $request): Response
    {
        $this->authorizeOwner($request);
        $key = RecoveryKey::get();
        abort_if($key === null, 404);

        RecoveryKey::markSeen();

        return response(RecoveryKey::sheet($key, (string) config('app.url')), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.self::FILENAME.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** GET settings/backups/recovery-key/show: the key, for the dialog. */
    public function show(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $key = RecoveryKey::get();
        abort_if($key === null, 404);

        RecoveryKey::markSeen();

        return response()->json([
            'key' => $key,
            'sheet' => RecoveryKey::sheet($key, (string) config('app.url')),
            'filename' => self::FILENAME,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** POST settings/backups/recovery-key/seen: "I have saved it" after a destination was added. */
    public function seen(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        if (RecoveryKey::exists()) {
            RecoveryKey::markSeen();
        }

        return response()->json(['ok' => true]);
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless(BackupService::canManage($request->user()), 403);
    }
}
