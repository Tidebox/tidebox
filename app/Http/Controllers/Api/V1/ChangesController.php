<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Pagination\ApiCursor;
use App\Services\FileChangeLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/changes?since=&limit=&with_ancestors=: what happened to the
 * account's files and folders, in commit order (see App\Services\FileChangeLog).
 */
class ChangesController extends ApiController
{
    public const PAGE_DEFAULT = 500;

    public const PAGE_MAX = 1000;

    public function __invoke(Request $request, FileChangeLog $log): JsonResponse
    {
        $request->validate([
            'with_ancestors' => ['sometimes', 'nullable', 'in:true,false,1,0'],
        ]);

        $limit = ApiCursor::limit($request, self::PAGE_DEFAULT, self::PAGE_MAX);
        $since = ApiCursor::from($request, 'since') ?? ApiCursor::from($request, 'cursor');

        if ($since === null || $since === '') {
            return response()->json(['cursor' => $log->currentCursor(), 'has_more' => false, 'changes' => []]);
        }

        $page = $log->read(
            $this->userId($request),
            $log->parseCursor($since),
            $limit,
            filter_var($request->query('with_ancestors'), FILTER_VALIDATE_BOOLEAN),
        );

        return response()->json([
            'cursor' => $log->cursor($page['seq']),
            'has_more' => $page['has_more'],
            'changes' => $page['changes'],
        ]);
    }
}
