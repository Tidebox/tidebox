<?php

namespace App\Services;

use App\Models\Device;
use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What the other clients of a user are doing right now, for the live
 * activity of the web app (GET /activity, polled every few seconds by
 * resources/js/composables/useLiveActivity.ts):
 *
 *  - the open upload sessions of the other clients (paired devices, other
 *    browser tabs, visitors of upload-only links) with their progress;
 *  - the sessions that ended since the poll before: completed (the row has
 *    completed_at), cancelled or failed (the row is deleted then, so those
 *    are remembered in the cache for EVENT_TTL seconds by ended());
 *  - where the change log (file_changes) is, and which folders and items
 *    changed since the seq the client last saw, so it can refresh what is
 *    on screen.
 *
 * Every poll is a handful of indexed reads (upload_sessions_open_idx, the
 * (user_id, completed_at) and (user_id, seq) indexes, one cache entry);
 * it writes only when committed change rows still wait for their seq.
 */
class UploadActivity
{
    public const CANCELLED = 'cancelled';

    public const FAILED = 'failed';

    /** Open sessions without progress for longer than this are not shown. */
    private const ACTIVE_WINDOW = 1800;

    /** Seconds without progress after which an open session counts as stalled. */
    private const STALLED_AFTER = 90;

    /** How far back the first poll (no cursor) looks for ended uploads. */
    private const ENDED_WINDOW = 600;

    /** A cursor older than this is moved up to it. */
    private const ENDED_MAX_AGE = 3600;

    /** Ended sessions per answer; the rest come with the next poll ("more"). */
    private const ENDED_LIMIT = 300;

    /** Open sessions per answer (the protocol allows 20 per user, 50 per link). */
    private const OPEN_LIMIT = 200;

    /** Change rows read per answer; past that the client refreshes anyway. */
    private const CHANGES_LIMIT = 500;

    /** Cancelled and failed uploads are remembered this long. */
    private const EVENT_TTL = 900;

    private const EVENT_MAX = 200;

    /** The cursor of ended uploads stays this many seconds behind the clock (late commits). */
    private const CURSOR_SLACK = 2;

    /**
     * Remember an upload that ended without becoming a file (its row is
     * gone). Never throws: the upload protocol must not fail over this.
     */
    public function ended(UploadSession $session, string $status, ?string $reason = null): void
    {
        $userId = (int) $session->user_id;

        try {
            Cache::lock(self::lockKey($userId), 5)->block(2, function () use ($session, $status, $reason, $userId): void {
                $events = $this->events($userId);
                $cutoff = $this->nowMs() - self::EVENT_TTL * 1000;

                $events = array_values(array_filter($events, fn (array $event) => ($event['at'] ?? 0) >= $cutoff));
                $events[] = [
                    'id' => (string) $session->id,
                    'at' => $this->nowMs(),
                    'status' => $status,
                    'reason' => $reason,
                    'name' => (string) $session->name,
                    'size' => (int) $session->size,
                    'received' => (int) $session->received,
                    'parent_id' => $session->parent_id === null ? null : (string) $session->parent_id,
                    'device_id' => $session->device_id,
                    'client_key' => $session->client_key,
                    'client_label' => $session->client_label,
                    'share_id' => $session->share_id,
                    'created_at' => $this->ms($session->created_at),
                ];

                Cache::put(self::eventsKey($userId), array_slice($events, -self::EVENT_MAX), self::EVENT_TTL);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * One answer of GET /activity.
     *
     * @param  string|null  $clientKey  the polling tab: its own uploads are left out
     * @param  int|null  $since  the cursor of the previous answer (unix seconds)
     * @param  int|null  $seq  the change log position the client has seen
     * @return array<string, mixed>
     */
    public function snapshot(User $user, ?string $clientKey, ?int $since, ?int $seq): array
    {
        $userId = (int) $user->getKey();
        $now = CarbonImmutable::now();
        $browser = $clientKey !== null ? explode(':', $clientKey)[0] : null;

        $from = $since === null
            ? $now->subSeconds(self::ENDED_WINDOW)
            : CarbonImmutable::createFromTimestamp(max($since, $now->getTimestamp() - self::ENDED_MAX_AGE), $now->getTimezone());

        $notMine = function ($query) use ($clientKey): void {
            if ($clientKey !== null) {
                $query->where(fn ($q) => $q->whereNull('client_key')->orWhere('client_key', '!=', $clientKey));
            }
        };

        $columns = ['id', 'user_id', 'parent_id', 'name', 'size', 'received', 'file_id', 'outcome', 'completed_at',
            'share_id', 'device_id', 'client_key', 'client_label', 'error', 'created_at', 'updated_at'];

        $open = UploadSession::query()
            ->where('user_id', $userId)
            ->whereNull('completed_at')
            ->where('updated_at', '>=', $now->subSeconds(self::ACTIVE_WINDOW))
            ->where($notMine)
            ->orderBy('created_at')
            ->limit(self::OPEN_LIMIT)
            ->get($columns);

        $completed = UploadSession::query()
            ->where('user_id', $userId)
            ->where('completed_at', '>=', $from)
            ->where($notMine)
            ->orderBy('completed_at')
            ->orderBy('id')
            ->limit(self::ENDED_LIMIT + 1)
            ->get($columns);

        $more = $completed->count() > self::ENDED_LIMIT;

        if ($more) {
            $completed = $completed->take(self::ENDED_LIMIT);
            $last = $completed->last()->completed_at->getTimestamp();
            // A whole page in one second: step past it rather than loop.
            $cursor = $last === $from->getTimestamp() ? $last + 1 : $last;
        } else {
            $cursor = $now->getTimestamp() - self::CURSOR_SLACK;
        }

        $fromMs = $from->getTimestamp() * 1000;
        $events = array_values(array_filter(
            $this->events($userId),
            fn (array $event) => ($event['at'] ?? 0) >= $fromMs
                && ($clientKey === null || ($event['client_key'] ?? null) !== $clientKey),
        ));

        $uploads = $open->map(fn (UploadSession $session) => $this->presentSession($session, $now))->all();
        $ended = array_merge(
            $completed->map(fn (UploadSession $session) => $this->presentSession($session, $now))->all(),
            array_map(fn (array $event) => $this->presentEvent($event), $events),
        );

        // "Firefox · Linux" for the browser tabs, from any of their rows.
        $labels = [];

        foreach ([...$open->all(), ...$completed->all(), ...$events] as $row) {
            $key = $row instanceof UploadSession ? $row->client_key : ($row['client_key'] ?? null);
            $label = $row instanceof UploadSession ? $row->client_label : ($row['client_label'] ?? null);

            if ($key !== null && $label !== null) {
                $labels['tab:'.$key] = (string) $label;
            }
        }

        [$sources, $folders] = $this->describe(array_merge($uploads, $ended), $browser, $labels);

        foreach ([&$uploads, &$ended] as &$list) {
            foreach ($list as &$row) {
                $row['folder'] = $row['parent_id'] === null ? null : ($folders[$row['parent_id']] ?? false);
            }
        }

        unset($list, $row);

        return [
            'now' => $this->nowMs(),
            'cursor' => $cursor,
            'more' => $more,
            'sources' => $sources,
            'uploads' => $uploads,
            'ended' => $ended,
            ...$this->changes($userId, $seq),
        ];
    }

    /**
     * Where the change log is and, when the client said where it was, what
     * changed since: the folders that got, lost or changed an item (null
     * parent = "root") and the ids of the items. A move only names the
     * folder it went to: the client also looks for the ids in its listing.
     *
     * @return array{seq: int, changes: array<string, mixed>|null}
     */
    private function changes(int $userId, ?int $seq): array
    {
        if (DB::table('file_changes')->whereNull('seq')->exists()) {
            app(FileChangeLog::class)->stamp();
        }

        $state = DB::table('file_change_state')->where('id', 1)->first();
        $last = (int) ($state->last_seq ?? 0);

        if ($seq === null || $state === null) {
            return ['seq' => $last, 'changes' => null];
        }

        if ($seq > $last || $seq < (int) $state->pruned_through) {
            return ['seq' => $last, 'changes' => ['reset' => true, 'overflow' => false, 'folders' => [], 'ids' => []]];
        }

        if ($seq === $last) {
            return ['seq' => $last, 'changes' => ['reset' => false, 'overflow' => false, 'folders' => [], 'ids' => []]];
        }

        $rows = DB::table('file_changes')
            ->where('user_id', $userId)
            ->where('seq', '>', $seq)
            ->where('seq', '<=', $last)
            ->orderBy('seq')
            ->limit(self::CHANGES_LIMIT)
            ->get(['seq', 'file_id', 'parent_id']);

        $overflow = $rows->count() >= self::CHANGES_LIMIT;

        return [
            'seq' => $overflow ? (int) $rows->last()->seq : $last,
            'changes' => [
                'reset' => false,
                'overflow' => $overflow,
                'folders' => $rows->map(fn (object $row) => $row->parent_id === null ? 'root' : strtolower((string) $row->parent_id))->unique()->values()->all(),
                'ids' => $rows->map(fn (object $row) => strtolower((string) $row->file_id))->unique()->values()->all(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function presentSession(UploadSession $session, CarbonImmutable $now): array
    {
        $started = $this->ms($session->created_at);
        $updated = $this->ms($session->updated_at);
        $seconds = max(1, (int) (($updated - $started) / 1000));

        if ($session->completed_at !== null) {
            $status = 'completed';
        } elseif ($session->error !== null) {
            $status = 'error';
        } elseif ($session->updated_at !== null && $session->updated_at->getTimestamp() < $now->getTimestamp() - self::STALLED_AFTER) {
            $status = 'stalled';
        } else {
            $status = 'active';
        }

        return [
            'id' => (string) $session->id,
            'source' => $this->sourceKey($session->device_id, $session->share_id, $session->client_key),
            'name' => (string) $session->name,
            'size' => (int) $session->size,
            'received' => $session->completed_at !== null ? (int) $session->size : (int) $session->received,
            'parent_id' => $session->parent_id === null ? null : strtolower((string) $session->parent_id),
            'status' => $status,
            'reason' => $session->error,
            'outcome' => $session->outcome,
            'file_id' => $session->file_id === null ? null : strtolower((string) $session->file_id),
            'started_at' => $started,
            'updated_at' => $updated,
            'ended_at' => $session->completed_at !== null ? $this->ms($session->completed_at) : null,
            // Average since the start; the client refines it from poll to poll.
            'rate' => (int) round((int) $session->received / $seconds),
        ];
    }

    /** @return array<string, mixed> */
    private function presentEvent(array $event): array
    {
        return [
            'id' => (string) $event['id'],
            'source' => $this->sourceKey($event['device_id'] ?? null, $event['share_id'] ?? null, $event['client_key'] ?? null),
            'name' => (string) ($event['name'] ?? ''),
            'size' => (int) ($event['size'] ?? 0),
            'received' => (int) ($event['received'] ?? 0),
            'parent_id' => isset($event['parent_id']) ? strtolower((string) $event['parent_id']) : null,
            'status' => (string) $event['status'],
            'reason' => $event['reason'] ?? null,
            'outcome' => null,
            'file_id' => null,
            'started_at' => (int) ($event['created_at'] ?? $event['at']),
            'updated_at' => (int) $event['at'],
            'ended_at' => (int) $event['at'],
            'rate' => 0,
        ];
    }

    private function sourceKey(?string $deviceId, ?string $shareId, ?string $clientKey): string
    {
        return match (true) {
            $shareId !== null => 'link:'.strtolower($shareId),
            $deviceId !== null => 'device:'.strtolower($deviceId),
            $clientKey !== null => 'tab:'.$clientKey,
            default => 'browser',
        };
    }

    /**
     * The sources and the destination folders named by the rows, in three
     * small lookups.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $labels  source key => browser label
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, string>}
     */
    private function describe(array $rows, ?string $browser, array $labels): array
    {
        $keys = array_values(array_unique(array_column($rows, 'source')));
        $parents = array_values(array_unique(array_filter(array_column($rows, 'parent_id'))));

        $ids = fn (string $prefix) => array_values(array_map(
            fn (string $key) => substr($key, strlen($prefix)),
            array_filter($keys, fn (string $key) => str_starts_with($key, $prefix)),
        ));

        $deviceIds = $ids('device:');
        $shareIds = $ids('link:');

        /** @var Collection<string, Device> $devices */
        $devices = $deviceIds === [] ? collect() : Device::query()
            ->whereIn('id', $deviceIds)
            ->get(['id', 'name', 'platform'])
            ->keyBy(fn (Device $device) => strtolower((string) $device->id));

        /** @var Collection<string, Share> $shares */
        $shares = $shareIds === [] ? collect() : Share::query()
            ->whereIn('id', $shareIds)
            ->with('file:id,name')
            ->get(['id', 'file_id'])
            ->keyBy(fn (Share $share) => strtolower((string) $share->id));

        $folders = $parents === [] ? [] : File::query()
            ->whereIn('id', $parents)
            ->where('is_trashed', false)
            ->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [strtolower((string) $id) => (string) $name])
            ->all();

        $sources = [];

        foreach ($keys as $key) {
            [$kind, $id] = array_pad(explode(':', $key, 2), 2, null);

            $sources[$key] = match ($kind) {
                'device' => [
                    'kind' => 'device',
                    'name' => $devices->get((string) $id)?->name,
                    'platform' => $devices->get((string) $id)?->platform ?? 'other',
                ],
                'link' => [
                    'kind' => 'link',
                    'name' => $shares->get((string) $id)?->file?->name,
                    'platform' => null,
                ],
                'tab' => [
                    'kind' => 'browser',
                    'name' => $labels[$key] ?? null,
                    'platform' => null,
                    'same_browser' => $browser !== null && str_starts_with((string) $id, $browser.':'),
                ],
                default => ['kind' => 'browser', 'name' => null, 'platform' => null, 'same_browser' => false],
            };
        }

        return [$sources, $folders];
    }

    /** @return list<array<string, mixed>> */
    private function events(int $userId): array
    {
        $events = Cache::get(self::eventsKey($userId));

        return is_array($events) ? array_values(array_filter($events, 'is_array')) : [];
    }

    private function ms(?DateTimeInterface $time): int
    {
        return $time === null ? $this->nowMs() : (int) $time->format('Uv');
    }

    private function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private static function eventsKey(int $userId): string
    {
        return 'upload-activity:'.$userId;
    }

    private static function lockKey(int $userId): string
    {
        return 'upload-activity-lock:'.$userId;
    }
}
