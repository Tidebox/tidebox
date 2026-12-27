<?php

namespace App\Http\Controllers\Settings;

use App\Exceptions\Files\PathBlocked;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\Import;
use App\Services\FileTree;
use App\Services\Import\ImportRefused;
use App\Services\Import\ImportReport;
use App\Services\Import\Imports;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Settings > Import: bring the archives of another service into one's own
 * account (App\Services\Import, docs/import.md). For every account; only
 * the imports, files and archives of the signed-in person are ever reached.
 *
 * The queue worker does the work; the page follows it with show(). What
 * cannot be done answers {code} (ImportRefused).
 */
class ImportsController extends Controller
{
    public function __construct(private readonly Imports $imports, private readonly ImportReport $report) {}

    /** GET settings/import */
    public function index(Request $request): InertiaResponse
    {
        $userId = $this->userId($request);

        return Inertia::render('settings/Import', [
            'current' => function () use ($userId): ?array {
                $import = $this->report->current($userId);

                return $import === null ? null : $this->report->describe($import);
            },
            'past' => fn (): array => $this->report->past($userId),
            'waiting' => fn (): array => $this->report->waitingArchives($userId),
            // Where uploads go, once it is there.
            'folder' => fn (): ?string => Imports::archivesFolder($userId)?->id,
        ]);
    }

    /** GET settings/import/archives?q=: ZIP files that are in the account already. */
    public function archives(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:255']]);

        return $this->answer(['archives' => $this->report->archives($this->userId($request), trim((string) ($data['q'] ?? '')))]);
    }

    /** POST settings/import/folder: the folder archives are uploaded to, made when it is not there. */
    public function folder(Request $request, FileTree $tree): JsonResponse
    {
        $userId = $this->userId($request);
        $folder = Imports::archivesFolder($userId);

        try {
            return $this->answer([
                'id' => $folder === null ? $tree->ensurePath($userId, null, __('import.archives')) : (string) $folder->id,
                'name' => $folder === null ? __('import.archives') : $folder->name,
            ]);
        } catch (PathBlocked) {
            return $this->answer(['code' => 'folder_blocked'], 409);
        }
    }

    /** POST settings/import {source, files}: begin to read these archives. */
    public function store(Request $request): JsonResponse
    {
        if (count((array) $request->input('files')) > Imports::MAX_ARCHIVES) {
            return $this->answer(['code' => ImportRefused::TOO_MANY], 422);
        }

        $data = $request->validate([
            'source' => ['required', Rule::in(Import::SOURCES)],
            'files' => ['required', 'array', 'min:1'],
            'files.*' => ['required', 'uuid'],
        ]);

        $files = File::query()->where('user_id', $this->userId($request))->whereIn('id', $data['files'])->get()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return $this->attempt(function () use ($request, $data, $files): Import {
            if ($files->count() !== count(array_unique($data['files']))) {
                throw new ImportRefused(ImportRefused::NO_ARCHIVE, 'An archive is not in the account any more.');
            }

            return $this->imports->create($this->userId($request), $data['source'], $files->all());
        });
    }

    /** GET settings/import/{import}: polled while it works. */
    public function show(Request $request, string $import): JsonResponse
    {
        return $this->answer($this->report->describe($this->import($request, $import)));
    }

    /** GET settings/import/{import}/room: the space it needs. */
    public function room(Request $request, string $import): JsonResponse
    {
        return $this->answer($this->report->room($this->import($request, $import)));
    }

    /** GET settings/import/{import}/entries?list=&offset=: the files behind a number of the page. */
    public function entries(Request $request, string $import): JsonResponse
    {
        $data = $request->validate([
            'list' => ['required', Rule::in(ImportReport::LISTS)],
            'offset' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        return $this->answer($this->report->entriesOf($this->import($request, $import), $data['list'], (int) ($data['offset'] ?? 0)));
    }

    /** POST settings/import/{import}/start: store what was found. */
    public function start(Request $request, string $import): JsonResponse
    {
        $options = $request->validate([
            'albums' => ['sometimes', 'boolean'],
            'favourites' => ['sometimes', 'boolean'],
            'archived_photos' => ['sometimes', 'boolean'],
            'delete_archives' => ['sometimes', 'boolean'],
        ]);
        $import = $this->import($request, $import);

        return $this->attempt(fn (): Import => $this->imports->start($import, $options));
    }

    /** POST settings/import/{import}/stop */
    public function stop(Request $request, string $import): JsonResponse
    {
        $import = $this->import($request, $import);

        return $this->attempt(fn (): Import => $this->imports->stop($import));
    }

    /** POST settings/import/{import}/resume */
    public function resume(Request $request, string $import): JsonResponse
    {
        $import = $this->import($request, $import);

        return $this->attempt(fn (): Import => $this->imports->resume($import));
    }

    /** DELETE settings/import/{import}: forget it. What it stored stays, and so do the archives. */
    public function destroy(Request $request, string $import): JsonResponse
    {
        try {
            $this->imports->remove($this->import($request, $import));
        } catch (ImportRefused $e) {
            return $this->answer(['code' => $e->reason], 409);
        }

        return $this->answer([]);
    }

    /** @param  Closure(): Import  $action */
    private function attempt(Closure $action): JsonResponse
    {
        try {
            return $this->answer($this->report->describe($action()));
        } catch (ImportRefused $e) {
            $conflict = in_array($e->reason, [ImportRefused::BUSY, ImportRefused::STATE, ImportRefused::LOCKED], true);

            return $this->answer(['code' => $e->reason], $conflict ? 409 : 422);
        }
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }

    private function import(Request $request, string $id): Import
    {
        return $this->report->of($this->userId($request))->findOrFail($id);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()->getKey();
    }
}
