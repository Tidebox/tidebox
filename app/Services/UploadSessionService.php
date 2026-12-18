<?php

namespace App\Services;

use App\Exceptions\Files\DiskFull;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Exceptions\Files\UploadRejected;
use App\Http\Resources\FileData;
use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\Sharing\FileAccess;
use App\Support\FileName;
use App\Support\QuotaGuard;
use App\Support\StoredBlob;
use App\Support\StoreMutationLock;
use Carbon\CarbonImmutable;
use Closure;
use HashContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The resumable upload protocol (tus-like, the server owns the offset).
 *
 *   start   POST   /uploads            name, size, folder, policy → a session
 *   append  PATCH  /uploads/{id}       raw bytes at Upload-Offset
 *   settle  GET    /uploads/{id}       the offset the server really has
 *   cancel  DELETE /uploads/{id}
 *
 * The bytes of a session are appended to "{tmp}/uploads/{user}/{id}.part"
 * and hashed on the way; the SHA-256 state is saved with the offset after
 * every chunk, so the last chunk finalizes without reading the file again.
 * Any request may fail at any point: the next one reconciles the part file
 * with the recorded offset (a longer part is cut back, a shorter one is
 * believed and its hash rebuilt), and a finalize that died half-way is
 * completed by the next request that touches the session.
 *
 * Mutual exclusion: appends and finalizing hold an flock() on the part
 * file (another request gets 423), and attaching the finished blob to the
 * tree runs under a cache lock per session, so a retried request never
 * makes a second file of the same bytes.
 *
 * Visitors of an upload-only link use the same protocol through
 * startPublic() and findForGuest() (see PublicUploadScope): their sessions
 * belong to the folder's owner but carry the link and the visitor, are
 * never found by the owner's endpoints or by another visitor, always keep
 * both files on a name clash and never bring a thumbnail.
 *
 * An account uploading into a folder another account shared with it for
 * editing (web app and mobile API) passes itself as $actor to start(): the session
 * belongs to the folder's owner (blob path, quota, pending bytes) and
 * records the uploader in uploaded_by. Only the uploader finds it
 * (find() with $shared), it has its own limit of open sessions, and the
 * uploader's access is checked again when the file is attached.
 */
class UploadSessionService
{
    /** Bytes read, hashed and written per step. */
    private const BLOCK = 1024 * 1024;

    /** Most items one conflict pre-check may ask about. */
    public const CHECK_MAX = 2000;

    /** Last second every supported database can store (9999-12-31). */
    private const MAX_TIMESTAMP = 253402300799;

    /** Most incomplete upload sessions one user may have open at a time. */
    public const MAX_OPEN_SESSIONS = 20;

    /** Most incomplete sessions one visitor of an upload link may have open. */
    public const MAX_GUEST_SESSIONS = 10;

    /** Most incomplete sessions all visitors of one upload link may have open. */
    public const MAX_SHARE_SESSIONS = 50;

    /**
     * Seconds without any progress after which an open session is taken
     * to be abandoned (a closed tab) and may be cleared to make room for a
     * new one when the user has MAX_OPEN_SESSIONS open.
     */
    private const IDLE_SESSION_SECONDS = 3600;

    public function __construct(
        private FileTree $tree,
        private BlobStore $blobs,
        private FileWriter $writer,
        private UploadActivity $activity,
    ) {}

    /** Largest chunk a PATCH may carry: the configured one, never above post_max_size. */
    public function maxChunk(): int
    {
        $max = max(1, (int) config('tidebox.upload_max_chunk'));
        // The web group checks every request body against post_max_size.
        $post = (int) @ini_parse_quantity((string) ini_get('post_max_size'));

        return $post > 0 ? min($max, $post) : $max;
    }

    /** Chunk size the client is told to use. */
    public function chunkSize(): int
    {
        return max(1, min((int) config('tidebox.upload_chunk_size'), $this->maxChunk()));
    }

    /**
     * A session of that user (one of their own uploads: the sessions
     * visitors opened through their upload links are not theirs to drive,
     * nor are those another account opened in a folder shared with it).
     * With $shared (the web app, the mobile API) also the user's uploads into folders of
     * other accounts shared with them.
     *
     * @throws UploadRejected 404 when there is none with that id
     */
    public function find(User $user, string $id, bool $shared = false): UploadSession
    {
        $session = UploadSession::query()
            ->whereKey(strtolower($id))
            ->whereNull('share_id')
            ->where(fn (Builder $mine) => $mine
                ->where(fn (Builder $own) => $own->where('user_id', $user->getKey())->whereNull('uploaded_by'))
                ->when($shared, fn (Builder $query) => $query->orWhere('uploaded_by', $user->getKey())))
            ->first();

        return $session ?? throw new UploadRejected(404, 'not_found');
    }

    /**
     * A session the same visitor opened through the same upload link.
     * Anyone else's (another visitor, another link, the owner) is a 404.
     *
     * @throws UploadRejected 404
     */
    public function findForGuest(PublicUploadScope $scope, string $id): UploadSession
    {
        $session = UploadSession::query()
            ->whereKey(strtolower($id))
            ->where('user_id', $scope->owner->getKey())
            ->where('share_id', $scope->share->getKey())
            ->where('guest_key', $scope->guestKey)
            ->first();

        return $session ?? throw new UploadRejected(404, 'not_found');
    }

    /**
     * Open an upload for a visitor of an upload-only link. Only the name,
     * the size, the type and the modification time come from the visitor:
     * the file always goes into the shared folder itself, a taken name is
     * always kept next to the existing file ("name (2).ext"), and the size
     * is limited by PublicUploadScope::maxBytes().
     *
     * @param  array{name: string, size: int|string, mime?: ?string, last_modified?: mixed}  $input
     *
     * @throws UploadRejected too_large (413), disk_full (507), too_many_uploads (429), ...
     * @throws InvalidFileName
     * @throws InvalidParent the shared folder is gone
     * @throws QuotaExceeded
     * @throws StoreUnavailable
     */
    public function startPublic(PublicUploadScope $scope, array $input): UploadSession
    {
        $result = $this->start($scope->owner, [
            'name' => $input['name'],
            'size' => $input['size'],
            'parent_id' => (string) $scope->folder->getKey(),
            'relative_path' => null,
            'mime' => $input['mime'] ?? null,
            'last_modified' => $input['last_modified'] ?? null,
            'on_conflict' => WriteOptions::KEEP_BOTH,
        ], null, $scope);

        // keep_both never skips; a WriteResult cannot come back.
        if (! $result instanceof UploadSession) {
            throw new UploadRejected(409, 'conflict');
        }

        return $result;
    }

    /**
     * Read-only pre-check of a batch: which items would land on a name
     * that is already taken (or on a path a file is in the way of), and
     * which names cannot be used at all.
     *
     * @param  array<int, array{name?: mixed, relative_path?: mixed}>  $items
     * @return array{conflicts: list<array<string, mixed>>, invalid: list<array<string, mixed>>}
     *
     * @throws InvalidParent
     */
    public function check(User $user, ?string $parentId, array $items): array
    {
        $userId = (int) $user->getKey();
        $base = $this->tree->resolveFolder($parentId, $userId)?->id;

        $cache = [];
        $conflicts = [];
        $invalid = [];
        /** @var array<string, array<string, list<int>>> $wanted parent id ('' = root) => name => item indexes */
        $wanted = [];

        foreach (array_values($items) as $index => $item) {
            try {
                $name = FileName::clean((string) ($item['name'] ?? ''));
            } catch (InvalidFileName $e) {
                $invalid[] = ['index' => $index, 'reason' => $e->reason];

                continue;
            }

            $where = $this->locate($userId, $base, $this->cleanRelativePath($item['relative_path'] ?? null), $cache);

            if ($where['state'] === 'invalid') {
                $invalid[] = ['index' => $index, 'reason' => $where['reason'], 'path' => $where['path']];

                continue;
            }

            if ($where['state'] === 'blocked') {
                $conflicts[] = ['index' => $index, 'name' => $name, 'reason' => 'path_conflict', 'path' => $where['path']];

                continue;
            }

            // Folders that do not exist yet hold nothing to clash with.
            if ($where['state'] === 'exists') {
                $wanted[$where['id'] ?? ''][$name][] = $index;
            }
        }

        foreach ($wanted as $folderId => $names) {
            // Array keys that look like integers became integers.
            $list = array_map('strval', array_keys($names));

            foreach (array_chunk($list, 500) as $chunk) {
                $existing = File::query()
                    ->where('user_id', $userId)
                    ->where('parent_id', $folderId === '' ? null : $folderId)
                    ->whereIn('name', $chunk)
                    ->notTrashed()
                    ->get(['id', 'name', 'type', 'size', 'modified_at', 'created_at']);

                foreach ($existing as $file) {
                    foreach ($names[(string) $file->name] ?? [] as $index) {
                        $conflicts[] = [
                            'index' => $index,
                            'name' => $file->name,
                            'reason' => $file->type === 'folder' ? 'type_conflict' : 'conflict',
                            'existing' => [
                                'id' => $file->id,
                                'type' => $file->type,
                                'size_raw' => $file->size,
                                'modified_at' => ($file->modified_at ?? $file->created_at)?->toISOString(),
                            ],
                        ];
                    }
                }
            }
        }

        usort($conflicts, fn (array $a, array $b) => $a['index'] <=> $b['index']);

        return ['conflicts' => $conflicts, 'invalid' => $invalid];
    }

    /**
     * Open an upload. Returns:
     *  - a new session (wasRecentlyCreated) with offset 0;
     *  - the incomplete session of the same file (same folder, name, size
     *    and modification time) with the offset the server has, so a
     *    reloaded page resumes instead of starting again;
     *  - a completed session, for an empty file or a resumed session whose
     *    bytes were all in already;
     *  - a WriteResult "skipped" when the name is taken and the policy is
     *    skip (no session is made).
     *
     * @param  array{name: string, size: int|string, parent_id?: ?string, relative_path?: ?string, mime?: ?string, last_modified?: mixed, on_conflict?: ?string}  $input
     *
     * @throws UploadRejected conflict (409), too_large (413), disk_full (507), ...
     * @throws InvalidFileName
     * @throws InvalidParent
     * @throws PathBlocked
     * @throws QuotaExceeded
     * @throws StoreUnavailable
     */
    public function start(User $user, array $input, ?UploadedFile $thumb = null, ?PublicUploadScope $scope = null, ?UploadSource $source = null, ?User $actor = null): UploadSession|WriteResult
    {
        // Visitors of a link are known by the link; the rest by their client.
        $source = $scope !== null ? new UploadSource : ($source ?? new UploadSource);

        $userId = (int) $user->getKey();
        // Another account uploading into a folder of $user shared with it.
        $actorId = $scope === null && $actor !== null && (int) $actor->getKey() !== $userId
            ? (int) $actor->getKey()
            : null;
        $name = FileName::clean((string) $input['name']);
        $size = (int) $input['size'];
        $policy = $input['on_conflict'] ?? null;
        $modifiedAt = $this->clientModifiedAt($input['last_modified'] ?? null);
        $clientMime = $this->cleanMime($input['mime'] ?? null);
        $expectedSha = $this->cleanSha256($input['sha256'] ?? null);
        $replaceEtag = is_string($input['replace_if_etag'] ?? null) && $input['replace_if_etag'] !== ''
            ? (string) $input['replace_if_etag']
            : null;

        if ($scope !== null) {
            // Visitors never choose: their files are always kept.
            $policy = WriteOptions::KEEP_BOTH;
            $thumb = null;
            $expectedSha = null;
        }

        // A picture made by someone else's browser never becomes the
        // owner's thumbnail: the server makes one from the bytes.
        if ($actorId !== null) {
            $thumb = null;
        }

        // The precondition only means something when a file is replaced.
        if ($policy !== WriteOptions::REPLACE) {
            $replaceEtag = null;
        }

        // An empty file has exactly one checksum.
        if ($size === 0 && $expectedSha !== null && $expectedSha !== hash('sha256', '')) {
            throw new UploadRejected(422, 'checksum_mismatch');
        }

        $maxFile = $scope !== null ? PublicUploadScope::maxBytes() : (int) config('tidebox.upload_max_file_size');

        if ($maxFile > 0 && $size > $maxFile) {
            throw new UploadRejected(413, 'too_large', ['max' => $maxFile]);
        }

        $base = $this->tree->resolveFolder($input['parent_id'] ?? null, $userId)?->id;
        $path = $this->cleanRelativePath($input['relative_path'] ?? null);

        $cache = [];
        $where = $this->locate($userId, $base, $path, $cache);

        if ($where['state'] === 'invalid') {
            // ensurePath() validates the whole path before it creates
            // anything and throws the precise InvalidPath.
            $this->tree->ensurePath($userId, $base, $path);
        }

        if ($where['state'] === 'blocked') {
            throw new PathBlocked($where['path']);
        }

        $existing = null;

        if ($where['state'] === 'exists') {
            $parentId = $where['id'];

            if ($resumable = $this->resumable($userId, $parentId, $name, $size, $modifiedAt, $scope, $expectedSha, $actorId)) {
                $this->assertReplaceable($userId, $parentId, $name, $replaceEtag);

                return $this->resume($resumable, $policy, $thumb, $replaceEtag, $source);
            }

            $existing = $this->tree->liveChild($userId, $parentId, $name);
        }

        // The file the client means to overwrite must still be the one it saw.
        if ($replaceEtag !== null && ($existing === null || $existing->type !== 'file' || $existing->etag() !== $replaceEtag)) {
            throw new UploadRejected(412, 'precondition_failed', [
                'existing' => $existing !== null ? FileData::from($existing) : null,
            ]);
        }

        if ($existing !== null) {
            if ($policy === null || $policy === WriteOptions::FAIL) {
                throw new UploadRejected(409, 'conflict', ['existing' => FileData::from($existing)]);
            }

            if ($policy === WriteOptions::SKIP) {
                return new WriteResult($existing, WriteResult::SKIPPED);
            }

            if ($policy === WriteOptions::REPLACE && $existing->type !== 'file') {
                throw new UploadRejected(409, 'type_conflict', ['existing' => FileData::from($existing)]);
            }
        }

        $options = new WriteOptions(onConflict: $policy ?? WriteOptions::FAIL);
        $delta = $this->writer->quotaDelta($existing, $size, $options);

        // Early and cheap (cached usage); the binding check is made again
        // under the quota lock when the session row is written.
        $this->writer->assertQuota(
            $userId,
            $delta,
            $size > 0 ? $this->pendingBytes($userId, $scope) : 0,
            $size > 0 ? $this->pendingBytes($userId, $scope, allAccounts: true) : 0,
        );
        $this->blobs->assertAvailable();
        $this->assertFreeSpace($userId, $size);

        if ($size > 0) {
            $this->makeRoomForSession($userId, $scope, $actorId);
        }

        // Only now, when the upload will really be accepted, are missing
        // folders of the path created.
        $parentId = $where['state'] === 'exists'
            ? $where['id']
            : $this->tree->ensurePath($userId, $base, $path);

        $thumbPath = $this->storeThumb($userId, $thumb);

        try {
            if ($size === 0) {
                return $this->startEmpty($userId, $parentId, $name, $modifiedAt, $policy, $thumbPath, $scope, $source, $actorId);
            }

            return QuotaGuard::run($userId, function () use ($userId, $parentId, $name, $clientMime, $size, $modifiedAt, $policy, $thumbPath, $delta, $scope, $expectedSha, $replaceEtag, $source, $actorId): UploadSession {
                $this->assertSessionRoom($userId, $scope, $actorId);

                if ($scope !== null) {
                    $this->assertLinkDailyRoom($scope, $size);
                }

                if ($actorId !== null) {
                    $this->assertRecipientReserve($userId, $size);
                }

                // The bytes the user's other uploads announced are not in
                // any file yet, but they will be: they count already. The
                // shared allocation counts those of every account.
                QuotaGuard::assert(
                    $userId,
                    $delta,
                    $this->pendingBytes($userId, $scope),
                    $this->pendingBytes($userId, $scope, allAccounts: true),
                );

                return UploadSession::create([
                    'user_id' => $userId,
                    'parent_id' => $parentId,
                    'name' => $name,
                    'mime' => $clientMime,
                    'size' => $size,
                    'received' => 0,
                    'client_modified_at' => $modifiedAt,
                    'on_conflict' => $policy,
                    'thumb_path' => $thumbPath,
                    'share_id' => $scope?->share->getKey(),
                    'guest_key' => $scope?->guestKey,
                    'expected_sha256' => $expectedSha,
                    'replace_etag' => $replaceEtag,
                    'uploaded_by' => $actorId,
                    ...$source->columns(),
                ]);
            });
        } catch (Throwable $e) {
            $this->discardThumb($thumbPath);

            throw $e;
        }
    }

    /**
     * Append the bytes of one PATCH at $offset. Returns the session as it
     * is afterwards (completed when this was the last chunk).
     *
     * @param  resource  $body
     *
     * @throws UploadRejected
     * @throws StorageWriteFailed
     * @throws StoreUnavailable
     * @throws QuotaExceeded when the quota no longer allows the finished file
     */
    public function append(UploadSession $session, ?string $offsetHeader, ?string $lengthHeader, ?string $contentType, $body): UploadSession
    {
        if ($session->isComplete()) {
            return $session;
        }

        $this->assertUploaderStillMayWrite($session);

        if ($session->blob_path !== null) {
            // Every byte is in and a finalize was interrupted: finish it.
            return $this->settle($session);
        }

        $type = strtolower(trim(explode(';', (string) $contentType, 2)[0]));

        if ($type !== '' && $type !== 'application/octet-stream') {
            throw new UploadRejected(415, 'unsupported_media_type');
        }

        $maxChunk = $this->maxChunk();

        if ($lengthHeader === null || preg_match('/\A\d{1,18}\z/', trim($lengthHeader)) !== 1) {
            throw new UploadRejected(413, 'length_required', ['max_chunk' => $maxChunk]);
        }

        $length = (int) trim($lengthHeader);

        if ($length > $maxChunk) {
            throw new UploadRejected(413, 'chunk_too_large', ['max_chunk' => $maxChunk]);
        }

        if ($offsetHeader === null || preg_match('/\A\d{1,18}\z/', trim($offsetHeader)) !== 1) {
            throw new UploadRejected(400, 'offset_required', ['offset' => (int) $session->received]);
        }

        $offset = (int) trim($offsetHeader);

        if (! is_resource($body)) {
            throw new UploadRejected(413, 'length_required', ['max_chunk' => $maxChunk]);
        }

        $partPath = $this->partPath($session);
        $part = $this->open($partPath, 'c+b');

        try {
            if (! flock($part, LOCK_EX | LOCK_NB)) {
                throw new UploadRejected(423, 'locked');
            }

            $hash = $this->reconcile($session, $part);

            // A retried last chunk: everything is in already.
            if ($session->isFullyReceived()) {
                return $this->finalizeWithPart($session, $part, $partPath, $hash);
            }

            if ($offset !== (int) $session->received) {
                throw new UploadRejected(409, 'offset_mismatch', ['offset' => (int) $session->received]);
            }

            if ($offset + $length > (int) $session->size) {
                throw new UploadRejected(422, 'beyond_size', ['offset' => (int) $session->received, 'size' => (int) $session->size]);
            }

            if ($length > 0) {
                $this->assertRoomForChunk((int) $session->user_id, $length);
                $this->receive($session, $part, $body, $length, $hash);
            }

            if ($session->isFullyReceived()) {
                return $this->finalizeWithPart($session, $part, $partPath, $hash);
            }

            return $session;
        } finally {
            flock($part, LOCK_UN);
            fclose($part);
        }
    }

    /**
     * Bring the session in line with what is on disk and report it: the
     * offset is reconciled with the part file, and an upload whose bytes
     * are all in is finalized (also one whose finalize was interrupted).
     * While another request is appending, the recorded state is returned.
     *
     * @throws UploadRejected parent_missing, conflict, upload_lost, ...
     * @throws StorageWriteFailed
     * @throws StoreUnavailable
     * @throws QuotaExceeded
     */
    public function settle(UploadSession $session): UploadSession
    {
        if ($session->isComplete()) {
            return $session;
        }

        $this->assertUploaderStillMayWrite($session);

        if ($session->blob_path !== null) {
            return $this->finishStored($session);
        }

        $partPath = $this->partPath($session);

        clearstatcache(true, $partPath);

        if (! is_file($partPath)) {
            // The bytes are gone (swept, or never written): start over.
            if ((int) $session->received > 0) {
                $this->saveProgress($session, 0, null);
            }

            return $session;
        }

        $part = $this->open($partPath, 'r+b');

        try {
            if (! flock($part, LOCK_EX | LOCK_NB)) {
                return $session;
            }

            $hash = $this->reconcile($session, $part);

            if ($session->isFullyReceived()) {
                return $this->finalizeWithPart($session, $part, $partPath, $hash);
            }

            return $session;
        } finally {
            flock($part, LOCK_UN);
            fclose($part);
        }
    }

    /**
     * Give up an upload: its part, any blob no file took and its thumbnail
     * are deleted with the row. A completed session only loses its row; the
     * file it became is never touched. The row of a visitor's completed
     * upload stays until tidebox:prune-uploads removes it: it counts towards
     * the link's daily allowance (assertLinkDailyRoom).
     *
     * @throws UploadRejected 423 while another request works on it
     */
    public function cancel(UploadSession $session): void
    {
        if ($session->isComplete()) {
            if ($session->share_id === null) {
                $session->delete();
            }

            return;
        }

        $lock = Cache::lock($this->lockName($session), 600);

        if (! $lock->get()) {
            throw new UploadRejected(423, 'locked');
        }

        try {
            $partPath = $this->partPath($session);
            $part = is_file($partPath) ? @fopen($partPath, 'r+b') : false;

            try {
                if ($part !== false && ! flock($part, LOCK_EX | LOCK_NB)) {
                    throw new UploadRejected(423, 'locked');
                }

                $session->refresh();

                if ($session->isComplete()) {
                    $session->delete();

                    return;
                }

                if (is_file($partPath)) {
                    @unlink($partPath);
                }

                if ($session->blob_path !== null) {
                    File::discardUnreferencedBlobs([$session->blob_path]);
                }

                $this->discardThumb($session->thumb_path);
                $session->delete();
                $this->activity->ended($session, UploadActivity::CANCELLED);
            } finally {
                if ($part !== false) {
                    flock($part, LOCK_UN);
                    fclose($part);
                }
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * The JSON answer for a session that is still receiving bytes.
     *
     * @return array<string, mixed>
     */
    public function present(UploadSession $session): array
    {
        $ttl = max(1, (int) config('tidebox.upload_session_ttl_hours'));

        return [
            'id' => $session->id,
            'complete' => false,
            'offset' => (int) $session->received,
            'size' => (int) $session->size,
            'name' => $session->name,
            'parent_id' => $session->parent_id,
            'on_conflict' => $session->on_conflict,
            'chunk_size' => $this->chunkSize(),
            'max_chunk' => $this->maxChunk(),
            'expires_at' => ($session->updated_at ?? now())->copy()->addHours($ttl)->toISOString(),
        ];
    }

    /**
     * The JSON answer for a finished upload: the file it became (FileData)
     * plus what happened ("outcome") and the session id.
     *
     * @return array<string, mixed>
     */
    public function presentCompletion(UploadSession|WriteResult $done): array
    {
        if ($done instanceof WriteResult) {
            return FileData::from($done->file) + [
                'complete' => true,
                'outcome' => $done->outcome,
                'upload_id' => null,
                'offset' => null,
            ];
        }

        $file = $done->file_id !== null ? File::query()->find($done->file_id) : null;

        return ($file !== null ? FileData::from($file) : ['id' => $done->file_id]) + [
            'complete' => true,
            'outcome' => $done->outcome,
            'upload_id' => $done->id,
            'offset' => (int) $done->size,
            'size' => (int) $done->size,
        ];
    }

    /**
     * What a visitor of an upload link is told about a session: its
     * progress while bytes are arriving; once it is stored, only the name
     * they sent and the size. Nothing about the folder or the stored file
     * (not even the name it got) ever goes back to a visitor: a
     * "name (2)" would tell them that the folder holds a file of that name.
     *
     * @return array<string, mixed>
     */
    public function presentForGuest(UploadSession $session): array
    {
        if ($session->isComplete()) {
            return ['name' => (string) $session->name, 'size' => (int) $session->size];
        }

        $ttl = max(1, (int) config('tidebox.upload_session_ttl_hours'));

        return [
            'id' => $session->id,
            'complete' => false,
            'offset' => (int) $session->received,
            'size' => (int) $session->size,
            'name' => $session->name,
            'chunk_size' => $this->chunkSize(),
            'max_chunk' => $this->maxChunk(),
            'expires_at' => ($session->updated_at ?? now())->copy()->addHours($ttl)->toISOString(),
        ];
    }

    /**
     * Give up every unfinished session visitors opened through these links
     * (the link is being deleted, or no longer takes uploads): their parts,
     * blobs and rows go, files already stored stay. A session another
     * request is writing to is left to tidebox:prune-uploads.
     *
     * @param  list<string>  $shareIds
     */
    public function cancelForShares(array $shareIds): void
    {
        if ($shareIds === []) {
            return;
        }

        UploadSession::query()
            ->whereIn('share_id', $shareIds)
            ->whereNull('completed_at')
            ->orderBy('created_at')
            ->each(function (UploadSession $session): void {
                try {
                    $this->cancel($session);
                } catch (UploadRejected) {
                    // Busy right now; the hourly prune clears it later.
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }

    /**
     * An empty file needs no session traffic: it is stored right away and
     * a completed session is recorded, so a retried init finds it.
     */
    private function startEmpty(int $userId, ?string $parentId, string $name, ?CarbonImmutable $modifiedAt, ?string $policy, ?string $thumbPath, ?PublicUploadScope $scope = null, ?UploadSource $source = null, ?int $actorId = null): UploadSession
    {
        $stream = fopen('php://memory', 'r+b');

        if ($stream === false) {
            throw new StorageWriteFailed('Cannot open an in-memory stream.');
        }

        try {
            $result = $this->writer->writeStream($userId, $parentId, $name, $stream, new WriteOptions(
                modifiedAt: $modifiedAt,
                onConflict: $policy ?? WriteOptions::FAIL,
                thumbPath: $thumbPath,
                expectedSize: 0,
            ));
        } finally {
            fclose($stream);
        }

        return DB::transaction(function () use ($userId, $parentId, $name, $modifiedAt, $policy, $result, $scope, $source, $actorId): UploadSession {
            $session = UploadSession::create([
                'user_id' => $userId,
                'parent_id' => $parentId,
                'name' => $name,
                'mime' => $result->file->mime_type,
                'size' => 0,
                'received' => 0,
                'client_modified_at' => $modifiedAt,
                'on_conflict' => $policy,
                'sha256' => $result->file->sha256,
                'file_id' => $result->file->id,
                'outcome' => $result->outcome,
                'completed_at' => now(),
                'share_id' => $scope?->share->getKey(),
                'guest_key' => $scope?->guestKey,
                'uploaded_by' => $actorId,
                ...($source ?? new UploadSource)->columns(),
            ]);

            $this->countReceived($session);

            return $session;
        });
    }

    /**
     * One more file received through an upload link, as a single atomic
     * UPDATE that leaves the link's updated_at alone (it is not a change
     * the owner made).
     */
    private function countReceived(UploadSession $session): void
    {
        if ($session->share_id === null || in_array($session->outcome, [WriteResult::SKIPPED, WriteResult::UNCHANGED], true)) {
            return;
        }

        Share::query()->whereKey($session->share_id)->toBase()->increment('uploads_count');
    }

    /** Continue an incomplete session that a new init matched. */
    private function resume(UploadSession $session, ?string $policy, ?UploadedFile $thumb, ?string $replaceEtag = null, ?UploadSource $source = null): UploadSession
    {
        $changes = [];

        // The client that continues the upload is the one doing it now
        // (a reloaded tab has a new key; a visitor's session keeps none).
        if ($source !== null && $session->share_id === null) {
            $changes += $source->columns();
        }

        // Asked again (with a new policy, after the folder came back...):
        // the last failure no longer stands.
        if ($session->error !== null) {
            $changes['error'] = null;
        }

        // The latest choice wins: after a 409 at finalize the client opens
        // the same upload again with the policy the person picked.
        if ($policy !== null && $policy !== $session->on_conflict) {
            $changes['on_conflict'] = $policy;
        }

        // So does the precondition (a 412 is answered by opening the same
        // upload again as keep_both, without one).
        if ($replaceEtag !== $session->replace_etag) {
            $changes['replace_etag'] = $replaceEtag;
        }

        if ($thumb !== null && $session->thumb_path === null && $session->uploaded_by === null) {
            $changes['thumb_path'] = $this->storeThumb((int) $session->user_id, $thumb);
        }

        $session->fill($changes);
        // Refreshes updated_at, so a resumed upload does not expire.
        $session->touch();

        if ($session->blob_path !== null || $session->isFullyReceived()) {
            return $this->settle($session);
        }

        return $session;
    }

    /**
     * The incomplete, unexpired session of exactly this file, if any: one
     * of the owner's own uploads, one the same account opened in the
     * owner's shared folder, or one the same visitor opened through the
     * same link, never another kind.
     */
    private function resumable(int $userId, ?string $parentId, string $name, int $size, ?CarbonImmutable $modifiedAt, ?PublicUploadScope $scope = null, ?string $expectedSha = null, ?int $actorId = null): ?UploadSession
    {
        $ttl = max(1, (int) config('tidebox.upload_session_ttl_hours'));

        return UploadSession::query()
            ->where('user_id', $userId)
            ->when(
                $scope === null,
                fn ($query) => $query->whereNull('share_id')->where(fn ($by) => $actorId === null
                    ? $by->whereNull('uploaded_by')
                    : $by->where('uploaded_by', $actorId)),
                fn ($query) => $query->where('share_id', $scope?->share->getKey())->where('guest_key', $scope?->guestKey),
            )
            ->where('name', $name)
            ->where('size', $size)
            ->whereNull('completed_at')
            ->when(
                $parentId === null,
                fn ($query) => $query->whereNull('parent_id'),
                fn ($query) => $query->where('parent_id', $parentId),
            )
            ->when(
                $modifiedAt === null,
                fn ($query) => $query->whereNull('client_modified_at'),
                fn ($query) => $query->where('client_modified_at', $modifiedAt),
            )
            // A different file with the same name, size and time must not
            // continue another's bytes: the announced checksum must match.
            ->when(
                $expectedSha === null,
                fn ($query) => $query->whereNull('expected_sha256'),
                fn ($query) => $query->where('expected_sha256', $expectedSha),
            )
            ->where('updated_at', '>', now()->subHours($ttl))
            ->orderByDesc('updated_at')
            ->first();
    }

    /**
     * Make the recorded offset and the part file agree, and return the
     * hash state of the bytes that count.
     *
     *  - part longer than the offset (a request died after writing but
     *    before recording): cut it back;
     *  - part shorter (the machine went down before the bytes reached the
     *    disk): believe the file and rebuild the hash by reading it;
     *  - hash state missing or unreadable (PHP was upgraded): rebuild it.
     *
     * @param  resource  $part
     */
    private function reconcile(UploadSession $session, $part): HashContext
    {
        $recorded = (int) $session->received;
        $actual = (int) (fstat($part)['size'] ?? 0);

        if ($actual > $recorded) {
            if (! ftruncate($part, $recorded)) {
                throw new StorageWriteFailed('Cannot cut back the part file of upload '.$session->id.'.');
            }
        }

        $hash = $actual < $recorded ? null : $this->loadHash($session);

        if ($hash === null) {
            $received = min($actual, $recorded);
            $hash = $this->rehash($part, $received);
            $this->saveProgress($session, $received, $hash);
        }

        return $hash;
    }

    /**
     * Copy $length bytes of the request body to the end of the part file,
     * hashing them, and record the new offset. Bytes that did arrive are
     * kept even when the body ends early.
     *
     * @param  resource  $part
     * @param  resource  $body
     */
    private function receive(UploadSession $session, $part, $body, int $length, HashContext $hash): void
    {
        // A client that goes away must not leave unrecorded bytes behind.
        ignore_user_abort(true);
        @set_time_limit(0);

        $start = (int) $session->received;

        if (fseek($part, $start) !== 0) {
            throw new StorageWriteFailed('Cannot seek in the part file of upload '.$session->id.'.');
        }

        $remaining = $length;
        $idle = 0;

        try {
            while ($remaining > 0) {
                $block = fread($body, min(self::BLOCK, $remaining));

                if ($block === false) {
                    break;
                }

                if ($block === '') {
                    if (feof($body) || (stream_get_meta_data($body)['timed_out'] ?? false) || ++$idle > 50) {
                        break;
                    }

                    usleep(100_000);

                    continue;
                }

                $idle = 0;
                $this->write($part, $block);
                hash_update($hash, $block);
                $remaining -= strlen($block);
            }

            if (! fflush($part)) {
                throw new StorageWriteFailed('Cannot flush the part file of upload '.$session->id.'.');
            }
        } catch (StorageWriteFailed $e) {
            // Keep what was written completely; a partial block beyond it
            // is cut back by the next reconcile.
            try {
                $this->saveProgress($session, $start + ($length - $remaining), $hash);
            } catch (Throwable $inner) {
                report($inner);
            }

            throw $e;
        }

        $this->saveProgress($session, $start + ($length - $remaining), $hash);

        if ($remaining > 0) {
            // The body ended before Content-Length: the client goes on
            // from what the server has.
            throw new UploadRejected(409, 'offset_mismatch', ['offset' => (int) $session->received]);
        }
    }

    /**
     * Every byte is in the part, which this request holds locked: make it
     * a blob and attach it.
     *
     * Order matters for crash safety: the part is synced, the blob path is
     * recorded in the session, and only then is the part moved into the
     * store. Whatever request comes next finds either the part or the blob.
     *
     * @param  resource  $part
     */
    private function finalizeWithPart(UploadSession $session, $part, string $partPath, HashContext $hash): UploadSession
    {
        ignore_user_abort(true);
        @set_time_limit(0);

        $this->blobs->assertAvailable();

        if (! fflush($part) || ! fsync($part)) {
            throw new StorageWriteFailed('Cannot sync the part file of upload '.$session->id.'.');
        }

        $sha256 = hash_final(hash_copy($hash));

        $this->assertChecksum($session, $sha256);

        $mime = $this->blobs->detectMime($partPath, (string) $session->name, $session->mime);
        $blobPath = $this->blobs->newPath((int) $session->user_id);

        UploadSession::query()->whereKey($session->id)->update([
            'blob_path' => $blobPath,
            'sha256' => $sha256,
            'mime' => $mime,
            'hash_state' => null,
            'updated_at' => now(),
        ]);

        $session->forceFill([
            'blob_path' => $blobPath,
            'sha256' => $sha256,
            'mime' => $mime,
            'hash_state' => null,
        ])->syncOriginal();

        return StoreMutationLock::shared(function () use ($session, $partPath, $sha256, $blobPath) {
            $this->blobs->adoptLocalFile($partPath, (int) $session->user_id, $sha256, $blobPath);

            return $this->register($session);
        });
    }

    /**
     * Finish a session whose blob path is recorded: the move into the store
     * happened, or was about to. Completes the move when the part is still
     * there; gives the session up when neither the blob nor the part holds
     * the bytes any more.
     */
    private function finishStored(UploadSession $session): UploadSession
    {
        $partPath = $this->partPath($session);
        $part = is_file($partPath) ? @fopen($partPath, 'r+b') : false;

        try {
            if ($part !== false && ! flock($part, LOCK_EX | LOCK_NB)) {
                throw new UploadRejected(423, 'locked');
            }

            $session->refresh();

            if ($session->isComplete()) {
                return $session;
            }

            ignore_user_abort(true);
            @set_time_limit(0);

            if ($session->sha256 !== null) {
                $this->assertChecksum($session, (string) $session->sha256);
            }

            return StoreMutationLock::shared(function () use ($session, $part, $partPath) {
                $blobPath = (string) $session->blob_path;

                if ($this->blobHasSize($blobPath, (int) $session->size)) {
                    // Moved already; what is left under the part name is a
                    // second link to the same bytes or a stale copy.
                    if ($part !== false) {
                        @unlink($partPath);
                    }

                    return $this->register($session);
                }

                $partSize = $part !== false ? (int) (fstat($part)['size'] ?? -1) : -1;

                if ($partSize !== (int) $session->size || $session->sha256 === null) {
                    $this->abandon($session, 'upload_lost');

                    throw new UploadRejected(410, 'upload_lost');
                }

                // A copy that died half-way.
                File::discardUnreferencedBlobs([$blobPath]);

                $this->blobs->adoptLocalFile($partPath, (int) $session->user_id, $session->sha256, $blobPath);

                return $this->register($session);
            });
        } finally {
            if ($part !== false) {
                flock($part, LOCK_UN);
                fclose($part);
            }
        }
    }

    /**
     * Attach the session's blob to the tree with its policy and mark the
     * session complete. Runs once per session at a time; a repeated call
     * after success returns the same file.
     */
    private function register(UploadSession $session): UploadSession
    {
        $lock = Cache::lock($this->lockName($session), 600);

        if (! $lock->get()) {
            throw new UploadRejected(423, 'locked');
        }

        try {
            $session->refresh();

            if ($session->isComplete()) {
                return $session;
            }

            $userId = (int) $session->user_id;

            // An upload into a folder shared with the uploader: the share
            // may have been removed or turned to "view" meanwhile.
            // Released, not just marked: the bytes and the reservation on
            // the owner's quota go with the session.
            if ($session->uploaded_by !== null && ! $this->uploaderMayWrite($session)) {
                $this->abandon($session, 'parent_missing');

                throw new UploadRejected(409, 'parent_missing');
            }

            // An earlier attempt attached the bytes and died before it
            // could mark the session: never make a second file of them.
            $owner = File::query()
                ->where('user_id', $userId)
                ->where('disk_path', $session->blob_path)
                ->first();

            if ($owner !== null) {
                return $this->complete($session, $owner, WriteResult::CREATED);
            }

            try {
                $this->tree->resolveFolder($session->parent_id, $userId);

                // Checked again now that the bytes are here: the file may
                // have changed while they were arriving.
                if ($session->replace_etag !== null && $session->on_conflict === WriteOptions::REPLACE) {
                    $this->assertReplaceable($userId, $session->parent_id, (string) $session->name, $session->replace_etag, $session->id);
                }

                $result = $this->writer->store($userId, $session->parent_id, (string) $session->name, new StoredBlob(
                    (string) $session->blob_path,
                    (int) $session->size,
                    $session->sha256,
                    $session->mime,
                ), new WriteOptions(
                    mime: $session->mime,
                    modifiedAt: $session->client_modified_at,
                    onConflict: $session->on_conflict ?? WriteOptions::FAIL,
                    thumbPath: $session->thumb_path,
                ));
            } catch (InvalidParent $e) {
                // The bytes stay until the session expires: restoring the
                // folder and asking again finishes the upload.
                $this->markError($session, 'parent_missing');

                throw new UploadRejected(409, 'parent_missing', [], $e);
            } catch (UploadRejected $e) {
                $this->markError($session, $e->reason);

                throw $e;
            } catch (QuotaExceeded $e) {
                // The final check under the quota lock refused the file
                // (other writes took the space meanwhile): the bytes of
                // this upload are deleted with the session, never kept as
                // a blob nothing refers to.
                $this->abandon($session, 'quota_exceeded');

                throw $e;
            } catch (NameConflict $e) {
                $existing = $this->tree->liveChild($userId, $session->parent_id, (string) $session->name);
                $this->markError($session, $e->reason === 'type_conflict' ? 'type_conflict' : 'conflict');

                throw new UploadRejected(
                    409,
                    $e->reason === 'type_conflict' ? 'type_conflict' : 'conflict',
                    ['existing' => $existing !== null ? FileData::from($existing) : null, 'upload_id' => $session->id],
                    $e,
                );
            }

            return $this->complete($session, $result->file, $result->outcome);
        } finally {
            $lock->release();
        }
    }

    private function complete(UploadSession $session, File $file, string $outcome): UploadSession
    {
        DB::transaction(function () use ($session, $file, $outcome): void {
            $session->forceFill([
                'completed_at' => now(),
                'file_id' => $file->id,
                'outcome' => $outcome,
                'received' => (int) $session->size,
                'hash_state' => null,
                'error' => null,
                // The thumbnail belongs to the file now, or was discarded.
                'thumb_path' => null,
            ])->save();

            $this->countReceived($session);
        });

        return $session;
    }

    /**
     * The client announced a checksum and the bytes do not have it: the
     * upload is discarded (part, blob and session), never stored.
     *
     * @throws UploadRejected 422 checksum_mismatch
     */
    private function assertChecksum(UploadSession $session, string $sha256): void
    {
        if ($session->expected_sha256 === null || hash_equals(strtolower((string) $session->expected_sha256), strtolower($sha256))) {
            return;
        }

        $this->abandon($session, 'checksum_mismatch');

        throw new UploadRejected(422, 'checksum_mismatch');
    }

    /**
     * With a replace precondition, the live file of that name must still
     * have the content etag the client saw.
     *
     * @throws UploadRejected 412 precondition_failed with the item there now
     */
    private function assertReplaceable(int $userId, ?string $parentId, string $name, ?string $replaceEtag, ?string $uploadId = null): void
    {
        if ($replaceEtag === null) {
            return;
        }

        $existing = $this->tree->liveChild($userId, $parentId, $name);

        if ($existing !== null && $existing->type === 'file' && $existing->etag() === $replaceEtag) {
            return;
        }

        $extra = ['existing' => $existing !== null ? FileData::from($existing) : null];

        if ($uploadId !== null) {
            $extra['upload_id'] = $uploadId;
        }

        throw new UploadRejected(412, 'precondition_failed', $extra);
    }

    /** A lower-case hex SHA-256, or null when absent or malformed. */
    private function cleanSha256(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/\A[0-9a-fA-F]{64}\z/', $value) !== 1) {
            return null;
        }

        return strtolower($value);
    }

    /** Remove a session that has nothing left to finish from ($reason: the error the client gets). */
    private function abandon(UploadSession $session, string $reason): void
    {
        if ($session->blob_path !== null) {
            File::discardUnreferencedBlobs([$session->blob_path]);
        }

        $this->discardThumb($session->thumb_path);
        @unlink($this->partPath($session));
        $session->delete();
        $this->activity->ended($session, UploadActivity::FAILED, $reason);
    }

    /**
     * Why the bytes of a session could not become a file (shown by the
     * live activity). Leaves updated_at alone: no progress was made.
     */
    private function markError(UploadSession $session, string $code): void
    {
        UploadSession::query()->whereKey($session->id)->toBase()->update(['error' => mb_substr($code, 0, 32)]);
        $session->forceFill(['error' => $code])->syncOriginal();
    }

    /** Whether the blob is in the store with exactly that size. */
    private function blobHasSize(string $path, int $size): bool
    {
        try {
            $disk = $this->blobs->disk();

            return $disk->exists($path) && (int) $disk->size($path) === $size;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Record the offset and the hash state of a session in one UPDATE.
     */
    private function saveProgress(UploadSession $session, int $received, ?HashContext $hash): void
    {
        $state = $hash === null ? null : base64_encode(serialize($hash));

        UploadSession::query()->whereKey($session->id)->update([
            'received' => $received,
            'hash_state' => $state,
            'updated_at' => now(),
        ]);

        $session->forceFill(['received' => $received, 'hash_state' => $state])->syncOriginal();
    }

    /** The saved hash state, or null when there is none or it cannot be read. */
    private function loadHash(UploadSession $session): ?HashContext
    {
        if ((int) $session->received === 0) {
            return hash_init('sha256');
        }

        $state = $session->hash_state;

        if (! is_string($state) || $state === '') {
            return null;
        }

        try {
            $raw = base64_decode($state, true);
            $hash = $raw === false ? false : @unserialize($raw, ['allowed_classes' => [HashContext::class]]);
        } catch (Throwable) {
            return null;
        }

        return $hash instanceof HashContext ? $hash : null;
    }

    /**
     * The hash state of the first $length bytes of the part.
     *
     * @param  resource  $part
     */
    private function rehash($part, int $length): HashContext
    {
        @set_time_limit(0);

        $hash = hash_init('sha256');

        if ($length === 0) {
            return $hash;
        }

        if (fseek($part, 0) !== 0) {
            throw new StorageWriteFailed('Cannot read back a part file.');
        }

        $remaining = $length;

        while ($remaining > 0) {
            $block = fread($part, min(self::BLOCK, $remaining));

            if ($block === false || $block === '') {
                throw new StorageWriteFailed('A part file ended before its recorded size.');
            }

            hash_update($hash, $block);
            $remaining -= strlen($block);
        }

        return $hash;
    }

    /**
     * Where a relative folder path leads, without creating anything:
     *  - exists:  every folder is there; 'id' is the last one (null = root)
     *  - missing: some folder does not exist yet (nothing can clash there)
     *  - blocked: a live file has the name of a folder of the path
     *  - invalid: a segment is not a valid name, or there are too many
     *
     * @param  array<string, array{0: string, 1?: string}>  $cache
     * @return array{state: string, id?: ?string, path?: string, reason?: string}
     */
    private function locate(int $userId, ?string $base, string $path, array &$cache): array
    {
        if ($path === '') {
            return ['state' => 'exists', 'id' => $base];
        }

        $segments = explode('/', $path);

        if (count($segments) > FileTree::MAX_PATH_SEGMENTS) {
            return ['state' => 'invalid', 'reason' => 'too_deep', 'path' => $path];
        }

        $current = $base;
        $written = '';

        foreach ($segments as $segment) {
            $written = $written === '' ? $segment : $written.'/'.$segment;

            try {
                $name = FileName::clean($segment);
            } catch (InvalidFileName $e) {
                return ['state' => 'invalid', 'reason' => $e->reason, 'path' => $written];
            }

            $key = ($current ?? '').'/'.$name;

            if (! isset($cache[$key])) {
                $child = $this->tree->liveChild($userId, $current, $name);

                $cache[$key] = match (true) {
                    $child === null => ['missing'],
                    $child->type === 'folder' => ['folder', (string) $child->id],
                    default => ['file'],
                };
            }

            $found = $cache[$key];

            if ($found[0] === 'missing') {
                return ['state' => 'missing'];
            }

            if ($found[0] === 'file') {
                return ['state' => 'blocked', 'path' => $written];
            }

            $current = $found[1];
        }

        return ['state' => 'exists', 'id' => $current];
    }

    /** "a/b/" and "/a/b" are "a/b"; Windows separators become "/". */
    private function cleanRelativePath(mixed $path): string
    {
        if (! is_string($path)) {
            return '';
        }

        return trim(str_replace('\\', '/', $path), '/');
    }

    /**
     * The browser's File.lastModified (milliseconds since the epoch) as a
     * time to the second. Null when absent or absurd; a time more than a
     * day ahead comes from a wrong clock and is clamped to now.
     */
    private function clientModifiedAt(mixed $raw): ?CarbonImmutable
    {
        if (! is_numeric($raw)) {
            return null;
        }

        $seconds = (int) floor(((float) $raw) / 1000);

        if ($seconds <= 0 || $seconds > self::MAX_TIMESTAMP) {
            return null;
        }

        $time = CarbonImmutable::createFromTimestampUTC($seconds);
        $now = CarbonImmutable::now()->startOfSecond();

        return $time->greaterThan($now->addDay()) ? $now : $time;
    }

    private function cleanMime(mixed $mime): ?string
    {
        if (! is_string($mime)) {
            return null;
        }

        $mime = strtolower(trim(explode(';', $mime, 2)[0]));

        return preg_match('#\A[a-z0-9][a-z0-9!\#$&^_.+-]*/[a-z0-9][a-z0-9!\#$&^_.+-]*\z#', $mime) === 1 && strlen($mime) <= 127
            ? $mime
            : null;
    }

    /**
     * Bytes announced by the user's open (incomplete, unexpired) upload
     * sessions: space that is promised but not in any file yet.
     *
     * For the owner's own uploads only their own sessions count: what
     * visitors of an upload link announce must not be able to block the
     * owner (the binding quota check when a file is stored still counts
     * everything). A visitor's upload counts every open session, the
     * owner's included.
     *
     * With $allAccounts the same sessions of every account are summed:
     * what is promised out of the server allocation they share. With one
     * account it is the same figure.
     */
    private function pendingBytes(int $userId, ?PublicUploadScope $scope = null, bool $allAccounts = false): int
    {
        return (int) $this->openSessions($allAccounts ? null : $userId)
            ->when($scope === null, fn ($query) => $query->whereNull('share_id'))
            ->sum('size');
    }

    /**
     * The limits on open sessions that apply to a new one: the owner's own
     * uploads have theirs; an account uploading into folders shared with
     * it has one of its own (across every owner), and all the accounts
     * uploading into one owner's shared folders share a second one on that
     * owner. That second one is apart from the owner's own, so people the
     * owner shared with can never keep the owner from uploading. A visitor
     * has one of their own and shares one with every other visitor of the
     * link. Each entry makes a fresh query.
     *
     * @return list<array{0: Closure(): Builder<UploadSession>, 1: int}>
     */
    private function sessionLimits(int $userId, ?PublicUploadScope $scope, ?int $actorId = null): array
    {
        if ($scope === null && $actorId !== null) {
            return [
                [fn (): Builder => $this->openSessions(null)->whereNull('share_id')->where('uploaded_by', $actorId), self::MAX_OPEN_SESSIONS],
                [fn (): Builder => $this->openSessions($userId)->whereNull('share_id')->whereNotNull('uploaded_by'), self::MAX_OPEN_SESSIONS],
            ];
        }

        if ($scope === null) {
            return [[fn (): Builder => $this->openSessions($userId)->whereNull('share_id')->whereNull('uploaded_by'), self::MAX_OPEN_SESSIONS]];
        }

        $shareId = $scope->share->getKey();

        return [
            [fn (): Builder => $this->openSessions($userId)->where('share_id', $shareId)->where('guest_key', $scope->guestKey), self::MAX_GUEST_SESSIONS],
            [fn (): Builder => $this->openSessions($userId)->where('share_id', $shareId), self::MAX_SHARE_SESSIONS],
        ];
    }

    /**
     * The user's incomplete sessions that have not expired (null: those of
     * every account).
     *
     * @return Builder<UploadSession>
     */
    private function openSessions(?int $userId): Builder
    {
        $ttl = max(1, (int) config('tidebox.upload_session_ttl_hours'));

        return UploadSession::query()
            ->when($userId !== null, fn (Builder $query) => $query->where('user_id', $userId))
            ->whereNull('completed_at')
            ->where('updated_at', '>', now()->subHours($ttl));
    }

    /**
     * Before a new session is opened at the limit: sessions without any
     * progress for an hour belong to uploads that were given up (a closed
     * tab, a lost connection) and are cleared, oldest first, until there
     * is room. A session another request is working on is left alone.
     */
    private function makeRoomForSession(int $userId, ?PublicUploadScope $scope = null, ?int $actorId = null): void
    {
        foreach ($this->sessionLimits($userId, $scope, $actorId) as [$query, $max]) {
            $open = $query()->count();

            if ($open < $max) {
                continue;
            }

            $idle = $query()
                ->where('updated_at', '<', now()->subSeconds(self::IDLE_SESSION_SECONDS))
                ->orderBy('updated_at')
                ->limit($open - $max + 1)
                ->get();

            foreach ($idle as $session) {
                try {
                    $this->cancel($session);
                } catch (UploadRejected) {
                    // Someone is working on it after all.
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
    }

    /**
     * @throws UploadRejected 429 too_many_uploads
     */
    private function assertSessionRoom(int $userId, ?PublicUploadScope $scope = null, ?int $actorId = null): void
    {
        foreach ($this->sessionLimits($userId, $scope, $actorId) as [$query, $max]) {
            if ($query()->count() >= $max) {
                throw new UploadRejected(429, 'too_many_uploads', ['max' => $max]);
            }
        }
    }

    /**
     * An upload link takes at most PublicUploadScope::dailyBytes() in any 24
     * hours, all of its visitors together: a link that leaks cannot fill the
     * owner's disk overnight. Counts what was announced, finished or not;
     * an upload that was given up before it finished no longer counts.
     * Finished sessions of a link are kept for 24 hours whatever the visitor
     * asks (cancel(), tidebox:prune-uploads), so the window is complete.
     *
     * @throws UploadRejected 413 daily_limit
     */
    private function assertLinkDailyRoom(PublicUploadScope $scope, int $size): void
    {
        $max = PublicUploadScope::dailyBytes();

        if ($max === 0) {
            return;
        }

        $taken = (int) UploadSession::query()
            ->where('share_id', $scope->share->getKey())
            ->where('created_at', '>', now()->subDay())
            ->sum('size');

        if ($taken + $size > $max) {
            throw new UploadRejected(413, 'daily_limit', ['max' => $max]);
        }
    }

    /**
     * Refuse a chunk the scratch filesystem cannot take above its reserve
     * (the disk may have filled up since the upload was opened).
     *
     * @throws DiskFull
     */
    private function assertRoomForChunk(int $userId, int $length): void
    {
        $dir = $this->blobs->uploadDir($userId);
        $free = @disk_free_space($dir);

        if ($free === false) {
            return;
        }

        if ((int) $free - $length < max(0, (int) config('tidebox.min_free_disk_bytes'))) {
            throw new DiskFull;
        }
    }

    /**
     * Refuse an upload that would leave less than min_free_disk_bytes on
     * the scratch or the blob filesystem.
     *
     * @throws UploadRejected 507
     */
    private function assertFreeSpace(int $userId, int $size): void
    {
        $need = $size + max(0, (int) config('tidebox.min_free_disk_bytes'));
        $places = [$this->blobs->uploadDir($userId)];

        if ($this->blobs->isLocal()) {
            $places[] = $this->blobs->disk()->path('');
        }

        foreach ($places as $place) {
            $free = is_dir($place) ? @disk_free_space($place) : false;

            if ($free !== false && $free < $need) {
                throw new UploadRejected(507, 'disk_full', ['free' => (int) $free]);
            }
        }
    }

    /**
     * The thumbnail the browser made, stored next to the user's blobs. One
     * that cannot be stored is not worth failing the upload for.
     */
    private function storeThumb(int $userId, ?UploadedFile $thumb): ?string
    {
        if ($thumb === null) {
            return null;
        }

        try {
            $disk = config('tidebox.thumb_disk') ?: config('tidebox.disk');
            $path = $thumb->store('cloudspace/'.$userId.'/thumbs', $disk);

            return is_string($path) && $path !== '' ? $path : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Delete a thumbnail no file refers to. */
    private function discardThumb(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        try {
            if (! File::query()->where('thumb_path', $path)->exists()) {
                File::thumbStorage()->delete($path);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * What the people an owner shared with may reserve on the owner's
     * space, all together, with uploads still open: half of the room the
     * owner has left after the owner's own open uploads (nothing more when
     * the owner has no limit). Their unfinished uploads count against the
     * owner's quota like the owner's own, so without this cap they could
     * fill it with announcements alone until the sessions expire; with it
     * the owner always keeps at least half of the room.
     *
     * @throws UploadRejected 413 shared_reserve_full
     */
    private function assertRecipientReserve(int $ownerId, int $size): void
    {
        $remaining = QuotaGuard::remaining($ownerId);

        if ($remaining === null) {
            return;
        }

        $open = $this->openSessions($ownerId)->whereNull('share_id');
        $ownPending = (int) (clone $open)->whereNull('uploaded_by')->sum('size');
        $theirs = (int) (clone $open)->whereNotNull('uploaded_by')->sum('size');
        $cap = intdiv(max(0, $remaining - $ownPending), 2);

        if ($theirs + $size > $cap) {
            throw new UploadRejected(413, 'shared_reserve_full');
        }
    }

    /**
     * Bytes arrive (or are asked about) for an upload into someone else's
     * folder: the share must still allow it. When it no longer does, the
     * session is given up at once, releasing its part and its reservation.
     *
     * @throws UploadRejected 409 parent_missing
     */
    private function assertUploaderStillMayWrite(UploadSession $session): void
    {
        if ($session->uploaded_by === null || $this->uploaderMayWrite($session)) {
            return;
        }

        try {
            $this->cancel($session);
        } catch (UploadRejected) {
            // Another request holds it; the next one gives it up.
        }

        throw new UploadRejected(409, 'parent_missing');
    }

    /**
     * Give up the open uploads an account made into an owner's shared
     * folders that the account may no longer write to (a share removed,
     * turned to "Can view" or left). Returns how many were given up.
     */
    public function releaseRecipientUploads(int $ownerId, int $uploaderId): int
    {
        $released = 0;

        UploadSession::query()
            ->where('user_id', $ownerId)
            ->where('uploaded_by', $uploaderId)
            ->whereNull('completed_at')
            ->orderBy('created_at')
            ->each(function (UploadSession $session) use (&$released): void {
                if ($this->uploaderMayWrite($session)) {
                    return;
                }

                try {
                    $this->cancel($session);
                    $released++;
                } catch (UploadRejected) {
                    // Being written right now: append() refuses the next chunk.
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return $released;
    }

    /**
     * Whether the account that opened an upload into someone else's folder
     * may still add to it (an active account with "edit" there).
     */
    private function uploaderMayWrite(UploadSession $session): bool
    {
        $uploader = User::query()->find($session->uploaded_by);

        if ($uploader === null) {
            return false;
        }

        $access = app(FileAccess::class);
        $access->forget();

        try {
            return $access->writableFolderOwner($uploader, $session->parent_id) === (int) $session->user_id;
        } catch (InvalidParent) {
            return false;
        }
    }

    private function partPath(UploadSession $session): string
    {
        return $this->blobs->uploadDir((int) $session->user_id).'/'.$session->id.'.part';
    }

    private function lockName(UploadSession $session): string
    {
        return 'cloudspace:upload:'.$session->id;
    }

    /**
     * @return resource
     */
    private function open(string $path, string $mode)
    {
        $handle = @fopen($path, $mode);

        if ($handle === false) {
            throw new StorageWriteFailed("Cannot open {$path} ({$mode}).");
        }

        return $handle;
    }

    /**
     * Write all of $data; a short write is retried, a failed one throws.
     *
     * @param  resource  $out
     */
    private function write($out, string $data): void
    {
        $length = strlen($data);
        $offset = 0;

        while ($offset < $length) {
            $written = @fwrite($out, $offset === 0 ? $data : substr($data, $offset));

            if ($written === false || $written === 0) {
                throw new StorageWriteFailed('Writing a part file failed (is the disk full?).');
            }

            $offset += $written;
        }
    }
}
