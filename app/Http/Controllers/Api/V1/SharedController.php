<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Models\FileGrant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/shared (people_sharing): the files and folders other accounts
 * of the server shared with the user, newest share first, as on the web
 * app's "Shared with me". Their content is browsed with the usual folder
 * endpoints; FileAccess decides what the user may do there.
 */
class SharedController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);

        // Shares of active owners on their own live items; items under a
        // folder in the trash are dropped by the annotation below.
        $query = FileGrant::query()
            ->where('grantee_id', $user->getKey())
            ->whereHas('owner', fn (Builder $owner) => $owner->whereNull('disabled_at')->whereNull('deleting_at'))
            ->whereHas('file', fn (Builder $file) => $file
                ->whereColumn('files.user_id', 'file_grants.owner_id')
                ->notTrashed())
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        [$grants, $next] = $this->offsetPage($request, $query, FoldersController::PAGE_DEFAULT, FoldersController::PAGE_MAX, ['shared' => true]);

        $files = FileItem::select(File::query())
            ->whereIn('id', $grants->map(fn (FileGrant $grant) => (string) $grant->file_id)->all())
            ->get()
            ->keyBy(fn (File $file) => strtolower((string) $file->id));

        $ordered = $grants
            ->map(function (FileGrant $grant) use ($files): ?File {
                $file = $files->get(strtolower((string) $grant->file_id));
                $file?->setAttribute('shared_at', $grant->created_at);

                return $file;
            })
            ->filter()
            ->values();

        return response()->json([
            'items' => FileItem::collection($this->annotateShared($request, $ordered)),
            'next_cursor' => $next,
        ]);
    }
}
