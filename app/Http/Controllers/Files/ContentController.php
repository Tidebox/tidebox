<?php

namespace App\Http\Controllers\Files;

use App\Exceptions\Files\IncompleteUpload;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Http\Controllers\Controller;
use App\Http\Resources\FileData;
use App\Models\File;
use App\Rules\SafeFileName;
use App\Rules\WritableFolder;
use App\Services\BlobStore;
use App\Services\FileWriter;
use App\Services\Sharing\FileAccess;
use App\Services\WriteOptions;
use App\Services\WriteResult;
use App\Support\FileName;
use App\Support\StoreMutationLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The in-browser text editor.
 *
 *  - update: new content for a text file. The body is the raw bytes
 *    (application/octet-stream), so no middleware that trims or nulls
 *    input ever touches it: what the editor sends is stored byte for byte.
 *    If-Match carries the ETag the editor loaded; a file that changed in
 *    the meantime is a 409 with the current ETag, never a silent overwrite.
 *  - createText: an empty text file in a folder of the owner (or in a
 *    folder another account shared for editing: the file is theirs).
 *  - state: the current ETag and size of a file (cheap; the editor also
 *    calls it to get a fresh XSRF cookie after a 419).
 *
 * Every write goes through FileWriter (quota, versions, usage). Editor
 * saves coalesce (see File::replaceContents()); the header
 * "X-Keep-Version: 1" turns that off for one save, so the content being
 * replaced is always kept as a version (Overwrite after a conflict).
 *
 * JSON errors carry a stable `code` and an English `message`:
 *   not_editable (422)      folder, trashed file, or gone while saving
 *   too_large (413)         above tidebox.editor_max_bytes
 *   invalid_encoding (422)  the body is not valid UTF-8
 *   conflict (409)          If-Match does not name the current content
 *   quota_exceeded (422)    the new content does not fit in the quota
 *   storage_unavailable (503), write_failed (500)
 */
class ContentController extends Controller
{
    /** Types outside text/* that hold text all the same. */
    private const TEXT_TYPES = [
        'application/json',
        'application/x-ndjson',
        'application/xml',
        'application/javascript',
        'application/x-javascript',
        'application/ecmascript',
        'application/typescript',
        'application/yaml',
        'application/x-yaml',
        'application/toml',
        'application/sql',
        'application/x-sql',
        'application/x-sh',
        'application/x-shellscript',
        'application/x-php',
        'application/x-httpd-php',
        'application/x-ruby',
        'application/x-perl',
        'application/x-tex',
        'application/x-subrip',
    ];

    public function __construct(private FileWriter $writer, private BlobStore $blobs) {}

    /**
     * PUT /files/{file}/content: replace the content of a text file.
     */
    public function update(Request $request, File $file): JsonResponse
    {
        $this->authorize('update', $file);

        if ($file->isFolder() || $file->is_trashed) {
            return $this->error('not_editable', __('editor.not_editable'), 422);
        }

        $max = max(0, (int) config('tidebox.editor_max_bytes'));
        $declared = $request->header('Content-Length');

        // Refused before a byte of the body is read when the client says
        // up front that it is too large.
        if (is_numeric($declared) && (int) $declared > $max) {
            return $this->tooLarge($max);
        }

        $body = $this->readBody($request, $max);

        if ($body === null) {
            return $this->tooLarge($max);
        }

        if (! mb_check_encoding($body, 'UTF-8')) {
            return $this->error('invalid_encoding', __('editor.invalid_encoding'), 422);
        }

        $ifMatch = $request->header('If-Match');
        $ifMatch = is_string($ifMatch) && trim($ifMatch) !== '' ? $ifMatch : null;

        // Quick answer for the common stale case; the decisive comparison
        // runs again below under the row lock.
        if ($ifMatch !== null && ! self::etagMatches($ifMatch, $file->etag())) {
            return $this->conflict($file->etag());
        }

        $stream = fopen('php://temp/maxmemory:'.(8 * 1024 * 1024), 'w+b');

        if ($stream === false) {
            return $this->error('write_failed', __('storage.write_failed'), 500);
        }

        try {
            fwrite($stream, $body);
            rewind($stream);
            unset($body);

            // Saves coalesce (a burst keeps one version from before it),
            // except when the editor overwrites a version saved elsewhere
            // after a conflict: that one must stay in the history. Only the
            // owner may ask for that; someone the file is shared with
            // always coalesces (File::replaceContents()).
            $options = new WriteOptions(
                mime: $this->textMimeFor($file),
                expectedSize: (int) fstat($stream)['size'],
                coalesce: $request->header('X-Keep-Version') !== '1'
                    || (int) $file->user_id !== (int) $request->user()->getKey(),
            );

            // The shared store lock is taken around the transaction (not
            // only around the blob write inside FileWriter), so the new blob
            // is referenced by a committed row before an orphan sweep may
            // look at the store. The row lock makes the If-Match check and
            // the write one step for concurrent saves.
            $outcome = StoreMutationLock::shared(fn () => DB::transaction(function () use ($file, $ifMatch, $stream, $options) {
                /** @var File|null $row */
                $row = File::query()->whereKey($file->getKey())->lockForUpdate()->first();

                if ($row === null || $row->is_trashed || $row->type !== 'file') {
                    throw new InvalidSource;
                }

                if ($ifMatch !== null && ! self::etagMatches($ifMatch, $row->etag())) {
                    return $row->etag();
                }

                return $this->writer->overwrite($row, $stream, $options);
            }));
        } catch (InvalidSource) {
            return $this->error('not_editable', __('editor.not_editable'), 422);
        } catch (QuotaExceeded $e) {
            return $this->error($e->reason, $e->getMessage(), 422);
        } catch (IncompleteUpload $e) {
            report($e);

            return $this->error('write_failed', __('storage.write_failed'), 500);
        } catch (StoreUnavailable $e) {
            report($e);

            return $this->error($e->reason, $e->getMessage(), 503);
        } catch (StorageWriteFailed $e) {
            report($e);

            return $this->error($e->reason, $e->userMessage(), 500);
        } finally {
            fclose($stream);
        }

        if (is_string($outcome)) {
            return $this->conflict($outcome);
        }

        /** @var WriteResult $outcome */
        File::flushUsage((int) $outcome->file->user_id);
        $saved = $outcome->file->fresh() ?? $outcome->file;

        return response()
            ->json([
                'file' => FileData::from($saved),
                'etag' => $saved->etag(),
                'outcome' => $outcome->outcome,
            ])
            ->header('ETag', $saved->etag());
    }

    /**
     * GET /files/{file}/content/state: what the editor needs to know about
     * the current content without loading it.
     */
    public function state(File $file): JsonResponse
    {
        $this->authorize('view', $file);

        return response()->json([
            'id' => $file->id,
            'etag' => $file->etag(),
            'size' => (int) $file->size,
            'modified_at' => ($file->modified_at ?? $file->updated_at)?->toISOString(),
            'is_trashed' => (bool) $file->is_trashed,
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * POST /files/text {name, parent_id}: a new, empty text file.
     */
    public function createText(Request $request, FileAccess $access): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', new SafeFileName],
            'parent_id' => ['nullable', 'string', new WritableFolder],
        ]);

        // A folder shared for editing gets a file of its owner.
        $user = $access->writableFolderOwner($request->user(), $data['parent_id'] ?? null);

        $name = FileName::normalize((string) $data['name']);
        $parentId = $data['parent_id'] ?? null;

        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            return $this->error('write_failed', __('storage.write_failed'), 500);
        }

        try {
            $result = $this->writer->writeStream($user, $parentId, $name, $stream, new WriteOptions(
                mime: $this->textMimeForName($name),
                onConflict: WriteOptions::FAIL,
                expectedSize: 0,
            ));
        } catch (NameConflict $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage()]);
        } catch (InvalidFileName $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage()]);
        } catch (InvalidParent) {
            throw ValidationException::withMessages(['parent_id' => __('files.parent_invalid')]);
        } catch (QuotaExceeded $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage()]);
        } catch (StoreUnavailable $e) {
            report($e);

            return $this->error($e->reason, $e->getMessage(), 503);
        } catch (StorageWriteFailed $e) {
            report($e);

            return $this->error($e->reason, $e->userMessage(), 500);
        } finally {
            fclose($stream);
        }

        return response()->json(['file' => FileData::from($result->file)], 201);
    }

    /**
     * Whether an If-Match header names this ETag. A compressing proxy
     * turns strong ETags into weak ones, so a W/ prefix is ignored on
     * either side; "*" matches any current content.
     */
    public static function etagMatches(string $header, string $etag): bool
    {
        $current = self::bareEtag($etag);

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            if ($candidate === '*') {
                return true;
            }

            if ($candidate !== '' && hash_equals($current, self::bareEtag($candidate))) {
                return true;
            }
        }

        return false;
    }

    private static function bareEtag(string $etag): string
    {
        $etag = trim($etag);

        if (str_starts_with($etag, 'W/') || str_starts_with($etag, 'w/')) {
            $etag = substr($etag, 2);
        }

        return trim($etag, '"');
    }

    /**
     * The whole request body, or null when it holds more than $max bytes.
     */
    private function readBody(Request $request, int $max): ?string
    {
        $input = $request->getContent(true);

        if (! is_resource($input)) {
            $body = (string) $input;

            return strlen($body) > $max ? null : $body;
        }

        $body = '';

        while (! feof($input)) {
            $chunk = fread($input, 65536);

            if ($chunk === false) {
                break;
            }

            $body .= $chunk;

            if (strlen($body) > $max) {
                return null;
            }
        }

        return $body;
    }

    /**
     * The media type to store with edited content: the one the file has
     * when it is a text type, otherwise the one its name gives. Sniffing
     * the bytes is no help for text and makes an emptied file
     * "application/x-empty", which no viewer would open as text again.
     */
    private function textMimeFor(File $file): string
    {
        $current = strtolower((string) $file->mime_type);

        return self::isTextMime($current) ? $current : $this->textMimeForName((string) $file->name);
    }

    /** A text media type for a file name; text/plain when the name says nothing. */
    private function textMimeForName(string $name): string
    {
        $dot = strrpos($name, '.');
        $extension = $dot === false ? '' : strtolower(substr($name, $dot + 1));

        // ".ts" is TypeScript here, not MPEG transport stream video.
        if ($extension === 'ts') {
            return 'application/typescript';
        }

        // No file on disk: the name alone decides, text/plain otherwise.
        $mime = strtolower($this->blobs->detectMime('', $name, 'text/plain'));

        return self::isTextMime($mime) ? $mime : 'text/plain';
    }

    private static function isTextMime(string $mime): bool
    {
        return str_starts_with($mime, 'text/')
            || str_ends_with($mime, '+xml')
            || str_ends_with($mime, '+json')
            || in_array($mime, self::TEXT_TYPES, true);
    }

    private function tooLarge(int $max): JsonResponse
    {
        return response()->json([
            'code' => 'too_large',
            'message' => __('editor.too_large', ['max' => number_format($max / 1048576, 1).' MiB']),
            'max_bytes' => $max,
        ], 413);
    }

    private function conflict(string $etag): JsonResponse
    {
        return response()
            ->json([
                'code' => 'conflict',
                'message' => __('editor.conflict'),
                'etag' => $etag,
            ], 409)
            ->header('ETag', $etag);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
