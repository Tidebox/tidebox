<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Pagination\ApiCursor;
use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Services\Duplicates\Dismissals;
use App\Services\Duplicates\DuplicateGroups;
use App\Services\Duplicates\SimilarFinder;
use App\Support\PhotoFields;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Photo cleanup (capability photo_cleanup, docs/mobile-api.md): groups of
 * shots of one moment (bursts; similar shots with the ML service) with
 * the measured quality of each shot and the one to keep, as the
 * Duplicates page shows them (App\Services\Duplicates\DuplicateGroups).
 *
 * The app trashes the shots the owner lets go with POST files/trash (undo
 * with trash/restore); dismiss keeps a group as it is so it is not offered
 * again.
 */
class PhotoCleanupController extends ApiController
{
    public const PAGE_DEFAULT = 20;

    public const PAGE_MAX = 50;

    /** GET /api/v1/photos/bursts?tier=bursts|similar&limit=&cursor= */
    public function index(Request $request, SimilarFinder $finder, DuplicateGroups $present): JsonResponse
    {
        PhotoFields::useRequestLocale($request);
        $userId = $this->userId($request);
        $tier = $this->tier($request);

        $all = $finder->groups($userId, $tier);
        $limit = ApiCursor::limit($request, self::PAGE_DEFAULT, self::PAGE_MAX);
        $params = ['cleanup' => $tier];
        $offset = ApiCursor::offset(ApiCursor::from($request), $params);
        $groups = $present->similar($userId, $tier, array_slice($all, $offset, $limit));

        // The members as photo items, read once for the whole page.
        $ids = array_merge(...array_map(fn (array $g): array => array_column($g['members'], 'id'), $groups ?: [['members' => []]]));
        $items = $ids === [] ? new EloquentCollection : FileItem::select(File::query()
            ->where('files.user_id', $userId)
            ->whereIn('files.id', $ids), 'files')
            ->get()
            ->keyBy(fn (File $file): string => strtolower((string) $file->id));
        $photos = array_combine($items->keys()->all(), FileItem::photos($items->values()));

        return response()->json([
            'tier' => $tier,
            'total' => count($all),
            'groups' => array_map(fn (array $group): array => [
                'key' => $group['key'],
                'count' => (int) $group['copies'],
                'bytes' => (int) array_sum(array_column($group['members'], 'size')),
                'suggested' => $group['suggested'],
                'reasons' => $group['reasons'],
                'items' => array_values(array_filter(array_map(fn (array $m): ?array => isset($photos[strtolower($m['id'])]) ? [
                    ...$photos[strtolower($m['id'])],
                    'quality' => $m['quality'],
                    'notes' => $m['notes'],
                    'shared' => $m['shares_count'] > 0 || $m['shared_via'] !== null,
                ] : null, $group['members']))),
            ], $groups),
            'next_cursor' => $offset + $limit < count($all) ? ApiCursor::encode(['o' => $offset + $limit], $params) : null,
        ]);
    }

    /**
     * POST /api/v1/photos/bursts/dismiss {tier?, ids}: keeps the group the
     * shots belong to as it is (every id must be in one current group).
     */
    public function dismiss(Request $request, DuplicateGroups $present): JsonResponse
    {
        $data = $request->validate([
            'tier' => ['sometimes', 'string', Rule::in(SimilarFinder::SHOT_TIERS)],
            'ids' => ['required', 'array', 'min:1', 'max:'.DuplicateGroups::MEMBERS_MAX],
            'ids.*' => ['required', 'uuid'],
        ]);
        $tier = (string) ($data['tier'] ?? SimilarFinder::TIER_BURSTS);
        $group = $present->dismiss($this->userId($request), $tier, self::ids($data['ids']));

        if ($group === null) {
            throw new ApiProblem(409, 'group_changed', 'These shots are not one group any more. Reload the list.');
        }

        return response()->json([
            'tier' => $tier,
            'signature' => Dismissals::signature($group),
            'ids' => array_map('strtolower', $group),
        ]);
    }

    /** POST /api/v1/photos/bursts/undismiss {tier?, signature}: the undo of dismiss. */
    public function undismiss(Request $request, Dismissals $dismissals): JsonResponse
    {
        $data = $request->validate([
            'tier' => ['sometimes', 'string', Rule::in(SimilarFinder::SHOT_TIERS)],
            'signature' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/'],
        ]);
        $tier = (string) ($data['tier'] ?? SimilarFinder::TIER_BURSTS);
        $dismissals->forget($this->userId($request), $tier, (string) $data['signature']);

        return response()->json(['tier' => $tier, 'signature' => $data['signature']]);
    }

    /** The ?tier= of the list: bursts (default) or similar. */
    private function tier(Request $request): string
    {
        $tier = $request->query('tier', SimilarFinder::TIER_BURSTS);

        if (! is_string($tier) || ! in_array($tier, SimilarFinder::SHOT_TIERS, true)) {
            throw new ApiProblem(422, 'validation_failed', 'The tier must be bursts or similar.', ['errors' => ['tier' => ['The tier must be bursts or similar.']]]);
        }

        return $tier;
    }
}
