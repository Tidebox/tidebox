<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Resources\FileData;
use App\Services\FileSearch;
use App\Support\FilePaths;
use App\Support\ListingExtras;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\Support\Header;

/**
 * Search over everything the user owns that is not in the trash.
 *
 * GET /search takes:
 *   q        words that must all appear in the name (case- and, on
 *            PostgreSQL, accent-insensitive), at most 200 characters and
 *            6 words
 *   type     folder, image, video, audio, pdf, document, archive, text
 *   date     today, week (7 days), month (30 days), year (365 days)
 *   from/to  content date range, YYYY-MM-DD, both inclusive
 *   size     small (< 1 MB), medium (1-100 MB), large (100 MB-1 GB), huge (>= 1 GB)
 *   starred  1 for starred items only
 *   sort     name (default, folders first), newest, oldest, largest
 *   page     1-based page of 100 items, only through a partial reload
 *
 * Without q, a filter or an explicit sort the request goes to /files; a
 * sort alone is a valid search (/search?sort=newest lists the most recently
 * changed items). The order is decided here only: the client does not sort
 * search results.
 */
class SearchController extends Controller
{
    public const PER_PAGE = 100;

    public const MAX_QUERY_LENGTH = FileSearch::MAX_QUERY_LENGTH;

    public const MAX_TERMS = FileSearch::MAX_TERMS;

    public const SORTS = FileSearch::SORTS;

    public const DATES = FileSearch::DATES;

    public function __construct(private FileSearch $search) {}

    public function index(Request $request): Response|RedirectResponse
    {
        [$params, $invalid] = $this->search->readParams($request->query());

        $partial = $request->hasHeader(Header::PARTIAL_COMPONENT);

        // A hard refresh of a "load more" URL would show page N alone: go
        // back to the first page. Invalid values are dropped from the URL so
        // that it says what is actually shown. Other parameters (an open
        // preview, for example) are kept.
        if ($invalid !== [] || ($params['page'] > 1 && ! $partial)) {
            $query = array_diff_key($request->query(), array_flip([...$invalid, 'page']));

            if ($partial && $params['page'] > 1 && ! in_array('page', $invalid, true)) {
                $query['page'] = $params['page'];
            }

            return redirect()->to($request->url().($query === [] ? '' : '?'.http_build_query($query)));
        }

        $hasFilter = $this->search->hasFilter($params);

        if ($params['q'] === '' && ! $hasFilter && $params['sort'] === null) {
            return redirect()->route('files.index');
        }

        $sort = $params['sort'] ?? 'name';
        $page = $params['page'];

        $rows = $this->search->query((int) Auth::id(), $params, $sort)
            ->offset(($page - 1) * self::PER_PAGE)
            ->limit(self::PER_PAGE + 1)
            ->get();

        $hasMore = $rows->count() > self::PER_PAGE;
        $rows = ListingExtras::for(FilePaths::for($rows->take(self::PER_PAGE)->values()));
        $items = FileData::collection($rows);

        return Inertia::render('files/Index', [
            'folder' => null,
            // Later pages are appended to what the browser already shows
            // (matched by id, so a row that moved between pages is not
            // listed twice). The first page always replaces the list, also
            // on a partial reload after a rename, a move or a delete.
            'items' => $page > 1 ? Inertia::merge($items)->matchOn('id') : $items,
            // Always sent, also on a partial reload that asked only for the
            // items, so that "load more" never continues from a stale page.
            'has_more' => Inertia::always($hasMore),
            'page' => Inertia::always($page),
            'filters' => [
                'type' => $params['type'],
                'date' => $params['date'],
                'from' => $params['from'],
                'to' => $params['to'],
                'size' => $params['size'],
                'starred' => $params['starred'],
                'sort' => $sort,
            ],
            'breadcrumbs' => [$this->rootCrumb($params['q'], $hasFilter, $sort)],
            'view' => 'search',
            'query' => $params['q'],
        ]);
    }

    /**
     * Title of the results: the query when there is one, otherwise what the
     * listing is (filtered items, recently changed items, everything).
     *
     * @return array<string, mixed>
     */
    private function rootCrumb(string $q, bool $hasFilter, string $sort): array
    {
        return match (true) {
            $q !== '' => FileData::rootCrumb('files.resultsFor', ['q' => $q]),
            $hasFilter => FileData::rootCrumb('search.filtered'),
            $sort === 'newest' => FileData::rootCrumb('search.recent'),
            default => FileData::rootCrumb('search.everything'),
        };
    }
}
