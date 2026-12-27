<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\RecoverFiles;
use App\Models\BackupDestination;
use App\Services\Backup\BackupActivity;
use App\Services\Backup\BackupSchedule;
use App\Services\Backup\FileRecovery;
use App\Services\Backup\RecoveryState;
use App\Services\Backup\ResticException;
use App\Services\Backup\SnapshotList;
use App\Services\BackupService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Settings > Backups > Recover files: choose a backup, look through one's
 * own files as they were then, and bring some back into a new folder
 * (FileRecovery). Only the signed-in person's files are ever listed, also
 * for an admin: a backup holds every account.
 *
 * Reading a backup is work for the backup service (App\Jobs\RecoverFiles);
 * the page follows it with status().
 */
class BackupFilesController extends Controller
{
    /** How many entries can be picked at once (a folder is one entry). */
    private const MAX_PICKED = 2000;

    /** GET settings/backups/recover */
    public function index(Request $request): InertiaResponse
    {
        $this->authorizeOwner($request);

        $destinations = BackupDestination::query()->whereNotNull('repository_id')->orderBy('id')->get();

        return Inertia::render('settings/BackupFiles', [
            'destinations' => $destinations->map(static function (BackupDestination $destination): array {
                $seen = SnapshotList::read($destination->id);

                return [
                    'id' => $destination->id,
                    'kind' => $destination->kind,
                    'name' => $destination->name,
                    // Null: nobody has looked yet which backups are there.
                    'backups' => $seen === null ? null : array_map(
                        static fn (array $s): array => ['id' => $s['id'], 'time' => $s['time']],
                        $seen['snapshots'],
                    ),
                ];
            })->all(),
            'status' => $this->state($request),
        ]);
    }

    /** GET settings/backups/recover/status: polled while the backup service works. */
    public function status(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        return response()->json($this->state($request))->header('Cache-Control', 'no-store');
    }

    /** POST settings/backups/recover/list: look again which backups a destination holds. */
    public function list(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $destination = $this->destination($request);
        $userId = (int) $request->user()->getKey();

        $token = RecoveryState::begin(RecoveryState::READING, $userId, ['destination_id' => $destination->id, 'snapshot_id' => null]);
        dispatch(new RecoverFiles(RecoverFiles::LIST, $token, $userId, $destination->id));

        return response()->json($this->state($request));
    }

    /**
     * POST settings/backups/recover/open: open the list of files of a
     * backup. "open" in the answer: it can be browsed at once.
     */
    public function open(Request $request, FileRecovery $recovery): JsonResponse
    {
        $this->authorizeOwner($request);
        $destination = $this->destination($request);
        $snapshotId = $this->snapshotId($request);
        $userId = (int) $request->user()->getKey();

        if ($recovery->catalog($userId, $destination->id, $snapshotId, fresh: true) !== null) {
            return response()->json(['open' => true, 'status' => $this->state($request)]);
        }

        $token = RecoveryState::begin(RecoveryState::READING, $userId, ['destination_id' => $destination->id, 'snapshot_id' => $snapshotId]);
        dispatch(new RecoverFiles(RecoverFiles::OPEN, $token, $userId, $destination->id, $snapshotId));

        return response()->json(['open' => false, 'status' => $this->state($request)]);
    }

    /**
     * GET settings/backups/recover/entries: a folder of an opened backup
     * (folder), a search by name in all of it (q), or what is gone since
     * (gone).
     */
    public function entries(Request $request, FileRecovery $recovery): JsonResponse
    {
        $this->authorizeOwner($request);
        $destination = $this->destination($request);
        $data = $request->validate([
            'folder' => ['nullable', 'uuid'],
            'q' => ['nullable', 'string', 'max:255'],
            'gone' => ['nullable', 'boolean'],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);
        $catalog = $recovery->catalog((int) $request->user()->getKey(), $destination->id, $this->snapshotId($request));

        if ($catalog === null) {
            return response()->json(['code' => 'closed', 'message' => 'This backup has to be opened again.'], 409);
        }

        $folder = (string) ($data['folder'] ?? '');
        $offset = (int) ($data['offset'] ?? 0);
        $text = trim((string) ($data['q'] ?? ''));

        if ($text !== '') {
            $page = $catalog->search($text, $offset);
        } elseif ($request->boolean('gone')) {
            $page = $catalog->gone($offset);
        } else {
            abort_unless($catalog->hasFolder($folder), 404);
            $page = $catalog->children($folder, $offset);
        }

        return response()->json($page + [
            'crumbs' => $folder === '' ? [] : $catalog->crumbs($folder),
            'summary' => $catalog->summary(),
        ])->header('Cache-Control', 'no-store');
    }

    /** POST settings/backups/recover: bring back what was picked. */
    public function store(Request $request, FileRecovery $recovery): JsonResponse
    {
        $this->authorizeOwner($request);
        $destination = $this->destination($request);
        $snapshotId = $this->snapshotId($request);
        $ids = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_PICKED],
            'items.*' => ['required', 'uuid'],
        ])['items'];
        $userId = (int) $request->user()->getKey();

        if (RecoveryState::active(RecoveryState::get(RecoveryState::RECOVERY, $userId, BackupActivity::now()))) {
            return $this->refused(ResticException::BUSY);
        }

        $catalog = $recovery->catalog($userId, $destination->id, $snapshotId);

        if ($catalog === null) {
            return $this->refused('closed');
        }

        // Only what is in the list of this person's files counts.
        $picked = $catalog->pick($ids);

        if ($picked['files'] + $picked['folders'] === 0) {
            return $this->refused(ResticException::NOT_THERE);
        }

        try {
            $recovery->assertRoom($userId, $picked['bytes']);
        } catch (ResticException $e) {
            return $this->refused($e->reason);
        }

        $token = RecoveryState::begin(RecoveryState::RECOVERY, $userId, [
            'destination_id' => $destination->id,
            'snapshot_id' => $snapshotId,
            'backup_time' => $catalog->meta()['time'] ?? null,
            'files_total' => $picked['files'],
            'bytes_total' => $picked['bytes'],
            'files_done' => 0,
            'bytes_done' => 0,
        ]);
        $date = CarbonImmutable::now(BackupSchedule::timezone())->locale(app()->getLocale())->isoFormat('LL');
        dispatch(new RecoverFiles(
            RecoverFiles::RECOVER,
            $token,
            $userId,
            $destination->id,
            $snapshotId,
            array_values(array_unique($ids)),
            __('settings.backup_recovered_folder', ['date' => $date]),
        ));

        return response()->json($this->state($request));
    }

    /** DELETE settings/backups/recover: stop the recovery, or put its result away. */
    public function destroy(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $userId = (int) $request->user()->getKey();

        if (RecoveryState::active(RecoveryState::get(RecoveryState::RECOVERY, $userId, BackupActivity::now()))) {
            RecoveryState::stop(RecoveryState::RECOVERY, $userId);
        } else {
            RecoveryState::forget(RecoveryState::RECOVERY, $userId);
        }

        return response()->json($this->state($request));
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @return array{reading: array<string, mixed>|null, recovery: array<string, mixed>|null, activity: array<string, mixed>} */
    private function state(Request $request): array
    {
        $userId = (int) $request->user()->getKey();
        $activity = BackupActivity::now();
        $public = static fn (?array $state): ?array => $state === null ? null : array_diff_key($state, ['token' => 0, 'stopped' => 0]);

        return [
            'reading' => $public(RecoveryState::get(RecoveryState::READING, $userId, $activity)),
            'recovery' => $public(RecoveryState::get(RecoveryState::RECOVERY, $userId, $activity)),
            'activity' => $activity,
        ];
    }

    private function refused(string $code): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => ''], 422);
    }

    private function destination(Request $request): BackupDestination
    {
        $id = $request->validate(['destination' => ['required', 'integer']])['destination'];

        return BackupDestination::query()->whereNotNull('repository_id')->findOrFail($id);
    }

    private function snapshotId(Request $request): string
    {
        return $request->validate(['backup' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/']])['backup'];
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless(BackupService::canManage($request->user()), 403);
    }
}
