<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Services\FileSearch;
use App\Support\FilePaths;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Search, recently changed files and starred items: lists that span
 * folders, so every item carries its parent_path.
 */
class SearchController extends ApiController
{
    public const SEARCH_PAGE_DEFAULT = 100;

    public const SEARCH_PAGE_MAX = 500;

    public function __construct(private FileSearch $search) {}

    /** GET /api/v1/search: the parameters of the web search; an unusable value is a 422. */
    public function search(Request $request): JsonResponse
    {
        $input = $request->query();
        unset($input['page']);

        [$params] = $this->search->readParams($input, strict: true);

        if ($params['q'] === '' && ! $this->search->hasFilter($params) && $params['sort'] === null) {
            throw ValidationException::withMessages([
                'q' => 'Send search words, a filter or a sort.',
            ]);
        }

        $sort = $params['sort'] ?? 'name';
        unset($params['page']);

        return $this->listing(
            $request,
            $this->search->query($this->userId($request), $params, $sort),
            self::SEARCH_PAGE_DEFAULT,
            self::SEARCH_PAGE_MAX,
            ['search' => $params, 'sort' => $sort],
        );
    }

    /** GET /api/v1/recent: live files, most recently changed first. */
    public function recent(Request $request): JsonResponse
    {
        $params = FileSearch::emptyParams();

        return $this->listing(
            $request,
            $this->search->query($this->userId($request), $params, 'newest', filesOnly: true),
            self::SEARCH_PAGE_DEFAULT,
            self::SEARCH_PAGE_MAX,
            ['recent' => true],
        );
    }

    /** GET /api/v1/starred: live starred items of every folder, folders first, then by name. */
    public function starred(Request $request): JsonResponse
    {
        $query = FileItem::select(File::query())
            ->where('user_id', $this->userId($request))
            ->notTrashed()
            ->starred()
            ->searchOrder('name');

        return $this->listing($request, $query, FoldersController::PAGE_DEFAULT, FoldersController::PAGE_MAX, ['starred' => true]);
    }

    /**
     * @param  Builder<File>  $query
     * @param  array<string, mixed>  $params
     */
    private function listing(Request $request, $query, int $default, int $max, array $params): JsonResponse
    {
        [$items, $next] = $this->offsetPage($request, $query, $default, $max, $params);

        return response()->json([
            'items' => FileItem::collection(FilePaths::for($items)),
            'next_cursor' => $next,
        ]);
    }
}
