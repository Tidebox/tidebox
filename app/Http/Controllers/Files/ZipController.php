<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\User;
use App\Services\FileZipper;
use App\Services\Sharing\FileAccess;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Zip downloads of the owner (or of items shared with the user): one
 * folder, or a selection.
 *
 * The archive is streamed while it is built (see FileZipper::streamTo): the
 * download starts at once and nothing is written to a temporary file. There
 * is no Content-Length, so an interrupted ZIP download cannot be resumed.
 */
class ZipController extends Controller
{
    /** Largest selection one request may download. */
    public const MAX_ITEMS = 500;

    public function folder(Request $request, File $file, FileZipper $zipper): Response
    {
        $this->authorize('view', $file);
        abort_unless($file->isFolder() && ! $file->is_trashed, 404);

        return self::streamResponse($zipper, [$file], $file->name.'.zip', self::zoneFrom($request));
    }

    /** GET /files/bulk-download?ids[]=...: kept for links; the UI posts instead. */
    public function bulk(Request $request, FileZipper $zipper): Response
    {
        return $this->selection($request, $zipper);
    }

    /** POST /files/bulk-download: the selection travels in the body, not the URL. */
    public function bulkPost(Request $request, FileZipper $zipper): Response
    {
        return $this->selection($request, $zipper);
    }

    /**
     * The session's CSRF token, for the hidden form the browser submits to
     * start a POST download (the page itself does not carry the token). Only
     * same-origin scripts can read the answer.
     */
    public function token(Request $request): JsonResponse
    {
        return response()
            ->json(['token' => $request->session()->token()])
            ->header('Cache-Control', 'private, no-store');
    }

    private function selection(Request $request, FileZipper $zipper): Response
    {
        $access = app(FileAccess::class);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'ids.*' => ['required', 'string', 'uuid'],
            'tz' => ['nullable', 'string', 'max:64'],
        ], [
            'ids.max' => __('zip.too_many', ['max' => self::MAX_ITEMS]),
        ]);

        $ids = array_values(array_unique(array_map('strtolower', $data['ids'])));

        /** @var User $user */
        $user = Auth::user();

        // The user's own items, and items of folders shared with them.
        $files = $access->visible($user, $ids);

        abort_if($files->isEmpty(), 404, __('zip.nothing'));

        // Keep the order of the selection.
        $position = array_flip($ids);
        $files = $files->sortBy(fn (File $file) => $position[$file->id] ?? PHP_INT_MAX)->values();

        $first = $files->first();

        // A single file needs no zip.
        if ($files->count() === 1 && ! $first->isFolder()) {
            return app(StreamController::class)->download($first, $request);
        }

        $zone = self::zoneFrom($request);

        $name = $files->count() === 1
            ? $first->name.'.zip'
            : 'tidebox-'.now()->setTimezone($zone)->format('Ymd-His').'.zip';

        return self::streamResponse($zipper, $files, $name, $zone);
    }

    /**
     * The streamed ZIP response, shared with the public share download.
     *
     * @param  iterable<File>  $files
     */
    public static function streamResponse(FileZipper $zipper, iterable $files, string $name, ?DateTimeZone $zone = null): StreamedResponse
    {
        $response = response()->streamDownload(function () use ($zipper, $files, $zone, $name): void {
            // A large archive takes as long as the transfer does.
            set_time_limit(0);

            $out = fopen('php://output', 'wb');

            try {
                $zipper->streamTo($out, $files, $zone);
            } catch (Throwable $e) {
                // The status line is long gone: the client is left with a
                // truncated archive, which every unzip tool reports as
                // damaged. Record why.
                Log::error('ZIP download stopped before the end of the archive', [
                    'archive' => $name,
                    'items' => is_countable($files) ? count($files) : null,
                    'aborted' => connection_aborted() === 1,
                    'exception' => $e,
                ]);
            } finally {
                if (is_resource($out)) {
                    fclose($out);
                }
            }
        }, self::downloadName($name), [
            'Content-Type' => 'application/zip',
            'X-Accel-Buffering' => 'no',
            'Cache-Control' => 'private, no-store',
        ]);

        return $response;
    }

    /**
     * The zone the entry times are written in: the browser's own zone when
     * the request names a valid one (?tz=Europe/Rome), else the server's
     * default for media (tidebox.media_timezone).
     */
    public static function zoneFrom(Request $request): DateTimeZone
    {
        $tz = $request->input('tz');

        if (is_string($tz) && $tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            return new DateTimeZone($tz);
        }

        return FileZipper::defaultZone();
    }

    /** A Content-Disposition file name that the header helper accepts. */
    private static function downloadName(string $name): string
    {
        $name = str_replace(['/', '\\', "\r", "\n", "\0"], '_', $name);

        return trim($name) === '' || $name === '.zip' ? 'tidebox.zip' : $name;
    }
}
