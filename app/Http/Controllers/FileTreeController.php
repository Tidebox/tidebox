<?php

namespace App\Http\Controllers;

use App\Exceptions\Files\CopyFailed;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidPath;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\MoveConflicts;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\StoreUnavailable;
use App\Exceptions\Files\TreeCycle;
use App\Models\File;
use App\Models\User;
use App\Rules\WritableFolder;
use App\Services\CopyJobs;
use App\Services\CopyRequests;
use App\Services\FileTree;
use App\Services\Sharing\FileAccess;
use App\Services\TreeMover;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * JSON endpoints on the folder tree: move and copy items, list the folders
 * of a folder (for pickers), create folder paths.
 *
 * Errors carry a stable machine code next to the message:
 *
 *   422 source_invalid   an item to move is gone, foreign or in the trash
 *   422 parent_invalid   the destination is not a live folder of the user
 *   422 cycle            a folder would be moved or copied into itself
 *   422 invalid_name     a path segment is not a valid name (with "reason")
 *   409 name_conflict    names are taken in the destination (with "conflicts")
 *   409 path_blocked     a file has the name of a path segment (with "path")
 *
 * Folders another account shared with the user (FileAccess) take part:
 * listing needs "view", adding needs "edit". A move stays inside one
 * owner's tree and needs "edit" from above each item (never the shared
 * item itself); a copy may leave a shared tree (into one's own files) or
 * enter one shared for editing: the copies belong to the destination's
 * owner and count against their quota.
 */
class FileTreeController extends Controller
{
    public function __construct(private FileTree $tree) {}

    /**
     * Resolved per call: the service keeps what it read for one request,
     * and a controller instance can outlive a request.
     */
    private function access(): FileAccess
    {
        return app(FileAccess::class);
    }

    /**
     * POST /files/move
     *
     *   ids               1..1000 ids of live items of the user
     *   target_id         destination folder, null for the root
     *   on_conflict       fail | keep_both (default) | skip | replace | merge
     *   on_file_conflict  keep_both (default) | skip | replace: for files
     *                     that clash while folders are merged
     *   resolutions       optional {id: keep_both | skip | replace | merge}
     *                     for single items, wins over on_conflict
     *
     * Answers {moved, renamed, replaced, merged, skipped, unchanged,
     * skipped_names}. See FileTree::move() for what each policy does.
     */
    public function move(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['required', 'uuid'],
            'target_id' => ['present', 'nullable', 'uuid', new WritableFolder],
            'on_conflict' => ['sometimes', 'nullable', 'string', Rule::in(TreeMover::POLICIES)],
            'on_file_conflict' => ['sometimes', 'nullable', 'string', Rule::in(TreeMover::FILE_POLICIES)],
            'resolutions' => ['sometimes', 'nullable', 'array', 'max:1000'],
            'resolutions.*' => ['required', 'string', Rule::in(TreeMover::RESOLUTIONS)],
        ]);

        /** @var User $user */
        $user = Auth::user();
        $ids = array_values(array_unique(array_map(
            static fn (string $id): string => strtolower($id),
            $data['ids'],
        )));

        $resolutions = [];

        foreach ($data['resolutions'] ?? [] as $id => $policy) {
            // Keys are not covered by the rules above.
            if (is_string($id) && Str::isUuid($id)) {
                $resolutions[strtolower($id)] = $policy;
            }
        }

        try {
            // Whose tree the destination is in: the user's, or the owner of
            // a folder shared with them for editing.
            $userId = $this->access()->writableFolderOwner($user, $data['target_id'] ?? null);
            $target = $this->tree->resolveFolder($data['target_id'] ?? null, $userId);

            $nodes = File::query()
                ->where('user_id', $userId)
                ->whereIn('id', $ids)
                ->notTrashed()
                ->get()
                ->keyBy(fn (File $file) => (string) $file->id);

            // Nothing crosses from one account's tree into another's, and
            // inside a shared tree every item needs "edit" from above it.
            if ($nodes->count() !== count($ids)
                || $nodes->contains(fn (File $file) => ! $user->can('move', $file))) {
                throw new InvalidSource;
            }

            $result = $this->tree->move(
                collect($ids)->map(fn (string $id) => $nodes->get($id)),
                $target,
                $data['on_conflict'] ?? TreeMover::KEEP_BOTH,
                $data['on_file_conflict'] ?? TreeMover::KEEP_BOTH,
                $resolutions,
            );
        } catch (InvalidSource $e) {
            return $this->problem(422, 'source_invalid', $e->getMessage());
        } catch (InvalidParent $e) {
            return $this->problem(422, 'parent_invalid', $e->getMessage());
        } catch (TreeCycle $e) {
            return $this->problem(422, 'cycle', $e->getMessage());
        } catch (MoveConflicts $e) {
            return $this->problem(409, 'name_conflict', $e->getMessage(), ['conflicts' => $e->conflicts]);
        } catch (NameConflict $e) {
            // A name was taken by a concurrent write and could not be
            // settled; nothing was moved.
            return $this->problem(409, 'name_conflict', $e->getMessage(), ['conflicts' => []]);
        }

        return response()->json($result->toArray());
    }

    /**
     * POST /files/copy
     *
     *   ids               1..1000 ids of live items of the user
     *   target_id         destination folder, null for the root
     *   on_conflict       fail | keep_both (default) | skip | replace | merge
     *   on_file_conflict  keep_both (default) | skip | replace: for files
     *                     that clash while folders are merged
     *   resolutions       optional {id: keep_both | skip | replace | merge}
     *
     * The same policies as a move, but the sources stay where they are.
     * Copying into the folder an item is in is a duplicate ("name (2)").
     * Every copy gets its own blobs; versions, links and stars are not
     * copied, nor is anything in the trash.
     *
     * Small copies run in the request and answer 200 {copied, renamed,
     * replaced, merged, skipped, files, folders, bytes, skipped_names, ids}.
     * Above tidebox.copy_sync_max_bytes or copy_sync_max_nodes the copy
     * is queued (App\Jobs\CopyFiles) and the answer is 202 {queued: true,
     * job, nodes, bytes} (an estimate); GET /files/copy/jobs reports on it.
     *
     * Errors besides those of a move:
     *
     *   422 quota          the copy does not fit in the storage quota
     *   507 no_space       the disk would run below its reserve
     *   500 copy_failed    a blob could not be read or written
     *   503 store_busy     store maintenance holds the store lock
     *   503 storage_unavailable  the storage volume is not mounted
     */
    public function copy(Request $request, CopyRequests $copies): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['required', 'uuid'],
            'target_id' => ['present', 'nullable', 'uuid', new WritableFolder],
            'on_conflict' => ['sometimes', 'nullable', 'string', Rule::in(TreeMover::POLICIES)],
            'on_file_conflict' => ['sometimes', 'nullable', 'string', Rule::in(TreeMover::FILE_POLICIES)],
            'resolutions' => ['sometimes', 'nullable', 'array', 'max:1000'],
            'resolutions.*' => ['required', 'string', Rule::in(TreeMover::RESOLUTIONS)],
        ]);

        /** @var User $user */
        $user = Auth::user();

        try {
            $targetOwner = $this->access()->writableFolderOwner($user, $data['target_id'] ?? null);
            $sourceOwner = $this->sourceOwner($user, $data['ids']);

            $result = $copies->copy(
                $targetOwner,
                $data['ids'],
                $data['target_id'] ?? null,
                $data['on_conflict'] ?? TreeMover::KEEP_BOTH,
                $data['on_file_conflict'] ?? TreeMover::KEEP_BOTH,
                $data['resolutions'] ?? [],
                $sourceOwner,
                (int) $user->id,
            );
        } catch (InvalidSource $e) {
            return $this->problem(422, 'source_invalid', $e->getMessage());
        } catch (InvalidParent $e) {
            return $this->problem(422, 'parent_invalid', $e->getMessage());
        } catch (TreeCycle) {
            return $this->problem(422, 'cycle', __('copy.cycle'));
        } catch (MoveConflicts $e) {
            return $this->problem(409, 'name_conflict', $e->getMessage(), ['conflicts' => $e->conflicts]);
        } catch (NameConflict) {
            // A name was taken by a concurrent write; nothing was copied.
            return $this->problem(409, 'name_conflict', __('copy.name_conflict'), ['conflicts' => []]);
        } catch (CopyFailed $e) {
            return $this->problem($e->status(), $e->reason, $e->getMessage());
        } catch (StoreUnavailable $e) {
            report($e);

            return $this->problem(503, $e->reason, $e->getMessage());
        }

        return is_array($result)
            ? response()->json($result, 202)
            : response()->json($result->toArray());
    }

    /**
     * GET /files/copy/jobs
     *
     * The user's background copies: running ones and finished ones not
     * dismissed yet, oldest first.
     */
    public function copyJobs(CopyJobs $jobs): JsonResponse
    {
        return response()->json(['jobs' => $jobs->list((int) Auth::id())]);
    }

    /**
     * DELETE /files/copy/jobs/{job}
     *
     * Forget a background copy the owner has been told about.
     */
    public function dismissCopyJob(CopyJobs $jobs, string $job): JsonResponse
    {
        $jobs->dismiss((int) Auth::id(), strtolower($job));

        return response()->json(['dismissed' => true]);
    }

    /**
     * GET /files/folders?parent_id=
     *
     * The live folders directly inside a folder (the root without
     * parent_id), by name. has_children tells whether a folder has folders
     * of its own, has_share whether a public link on it is still valid.
     */
    public function folders(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'uuid', new WritableFolder(read: true)],
        ]);

        /** @var User $user */
        $user = Auth::user();
        $parentId = isset($data['parent_id']) ? strtolower($data['parent_id']) : null;
        $ownerId = $this->access()->readableFolderOwner($user, $parentId);
        $own = $ownerId === (int) $user->id;

        $folders = File::query()
            ->where('user_id', $ownerId)
            ->where('parent_id', $parentId)
            ->where('type', 'folder')
            ->notTrashed()
            ->select(['id', 'name'])
            ->withExists([
                'children as has_children' => fn ($query) => $query->where('type', 'folder')->where('is_trashed', false),
                // The owner's public links are none of a recipient's business.
                'shares as has_share' => fn ($query) => $own ? $query->active() : $query->whereRaw('1 = 0'),
            ])
            ->orderByRaw('lower(name)')
            ->orderBy('name')
            ->get()
            ->map(fn (File $folder): array => [
                'id' => (string) $folder->id,
                'name' => $folder->name,
                'has_children' => (bool) $folder->getAttribute('has_children'),
                'has_share' => (bool) $folder->getAttribute('has_share'),
            ])
            ->values();

        return response()->json(['parent_id' => $parentId, 'folders' => $folders]);
    }

    /**
     * POST /files/folders/ensure
     *
     *   parent_id   folder the paths are relative to, null for the root
     *   paths       1..1000 relative folder paths, "/" between the names
     *
     * Creates what is missing and answers {folders: {path: id}} with every
     * prefix of every path ("a/b" also gives "a"). Calling it again creates
     * nothing. When one path cannot be created, none is.
     */
    public function ensure(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'uuid', new WritableFolder],
            'paths' => ['required', 'array', 'min:1', 'max:1000'],
            // An empty path reaches us as null (ConvertEmptyStringsToNull);
            // it is refused below with the same code as any other bad name.
            'paths.*' => ['present', 'max:4096'],
        ]);

        /** @var User $user */
        $user = Auth::user();
        $parentId = $data['parent_id'] ?? null;
        $paths = self::untrimmedPaths($request, $data['paths']);

        try {
            $folders = $this->tree->ensurePaths($this->access()->writableFolderOwner($user, $parentId), $parentId, $paths);
        } catch (InvalidParent $e) {
            return $this->problem(422, 'parent_invalid', $e->getMessage());
        } catch (InvalidPath $e) {
            return $this->problem(422, 'invalid_name', $e->getMessage(), ['reason' => $e->reason, 'path' => $e->path]);
        } catch (InvalidFileName $e) {
            return $this->problem(422, 'invalid_name', $e->getMessage(), ['reason' => $e->reason]);
        } catch (PathBlocked $e) {
            return $this->problem(409, 'path_blocked', $e->getMessage(), ['path' => $e->path]);
        } catch (NameConflict $e) {
            return $this->problem(409, 'name_conflict', $e->getMessage());
        }

        // An object even when every key looks like a list index ("0", "1").
        return response()->json(['folders' => (object) $folders]);
    }

    /**
     * The one account all the items to copy belong to, after checking the
     * user may see each of them (their own, or shared with them).
     *
     * @param  array<int, mixed>  $ids
     *
     * @throws InvalidSource
     */
    private function sourceOwner(User $user, array $ids): int
    {
        $ids = CopyRequests::normalizeIds($ids);
        $visible = $this->access()->visible($user, $ids);
        $owners = $visible->map(fn (File $file) => (int) $file->user_id)->unique();

        if ($visible->count() !== count($ids) || $owners->count() !== 1) {
            throw new InvalidSource;
        }

        return (int) $owners->first();
    }

    /**
     * The paths as the client wrote them. The framework trims every input
     * string, which would turn the folder "notes " into "notes" and hand
     * the client back a key it never sent. A JSON body is read again to get
     * the names untouched (a name may begin or end with a space).
     *
     * @param  array<int, mixed>  $validated
     * @return array<int, mixed>
     */
    public static function untrimmedPaths(Request $request, array $validated): array
    {
        if (! $request->isJson()) {
            return $validated;
        }

        $body = json_decode($request->getContent(), true);
        $raw = is_array($body) ? ($body['paths'] ?? null) : null;

        if (! is_array($raw) || count($raw) !== count($validated)) {
            return $validated;
        }

        return array_values($raw);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function problem(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, ...$extra], $status);
    }
}
