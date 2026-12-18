<?php

namespace App\Services;

use App\Exceptions\Api\ApiProblem;
use App\Http\Resources\Api\FileItem;
use App\Models\File;
use App\Support\FilePaths;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The change log behind GET /api/v1/changes.
 *
 * Database triggers on `files` write one file_changes row per changed row
 * (see the migration create_file_changes), whatever wrote it. Those rows
 * get their feed position `seq` only here, once they are committed and
 * visible: an id from the sequence is allocated at insert, so a
 * transaction that commits later can hold a smaller id than rows already
 * visible, and a reader that remembered "the highest id I saw" would skip
 * it for ever. stamp() hands out seq values under a lock on the state row,
 * in the order rows become visible to it; a row committed by a slow
 * transaction is simply stamped by a later run with a higher seq. So seq
 * order is commit order as readers see it, and no reader passes a row it
 * has not seen yet.
 *
 * Cursors are base64url("v1.<first 8 hex digits of log_id>.<seq>"). A new
 * log_id (reset, e.g. after a database restore) voids every cursor; rows
 * older than tidebox.changes_retention_days are pruned and cursors
 * from before them expire.
 */
class FileChangeLog
{
    /** Rows stamped per run unless told otherwise. */
    public const STAMP_MAX = 10000;

    /** Rows deleted per statement while pruning. */
    private const PRUNE_CHUNK = 5000;

    public const OPS = ['created', 'updated', 'moved', 'trashed', 'restored', 'deleted'];

    /**
     * Give the committed rows that have none a seq, in id order. Returns
     * how many were stamped.
     */
    public function stamp(int $max = self::STAMP_MAX): int
    {
        return DB::transaction(function () use ($max): int {
            // Serialises stampers: seq values are handed out one run at a time.
            $state = DB::table('file_change_state')->where('id', 1)->lockForUpdate()->first();

            if ($state === null) {
                return 0;
            }

            $base = (int) $state->last_seq;

            $stamped = DB::affectingStatement(<<<'SQL'
                UPDATE file_changes SET seq = ? + s.rn
                FROM (
                    SELECT id, row_number() OVER (ORDER BY id) AS rn
                    FROM file_changes
                    WHERE seq IS NULL
                    ORDER BY id
                    LIMIT ?
                ) AS s
                WHERE file_changes.id = s.id
                SQL, [$base, max(1, $max)]);

            if ($stamped > 0) {
                DB::table('file_change_state')->where('id', 1)->update([
                    'last_seq' => $base + $stamped,
                    'updated_at' => now(),
                ]);
            }

            return $stamped;
        });
    }

    /**
     * One page of the user's changes after $since: compacted to one entry
     * per item (its last op, at the highest seq), each with the item as it
     * is now (null when it no longer exists).
     *
     * @return array{changes: list<array<string, mixed>>, seq: int, has_more: bool}
     */
    public function read(int $userId, int $since, int $limit, bool $withAncestors = false): array
    {
        $this->stamp();

        $state = $this->state();
        $lastSeq = (int) $state->last_seq;

        $rows = DB::table('file_changes')
            ->where('user_id', $userId)
            ->where('seq', '>', $since)
            ->where('seq', '<=', $lastSeq)
            ->orderBy('seq')
            ->limit($limit)
            ->get(['seq', 'file_id', 'parent_id', 'op']);

        $full = $rows->count() >= $limit;

        // Everything up to last_seq is committed and stamped: when nothing
        // of this user was in range, the cursor moves to last_seq.
        $next = $full ? (int) $rows->last()->seq : max($since, $lastSeq);

        /** @var array<string, object> $latest file id => its last change in the window */
        $latest = [];

        foreach ($rows as $row) {
            $latest[strtolower((string) $row->file_id)] = $row;
        }

        uasort($latest, fn (object $a, object $b) => (int) $a->seq <=> (int) $b->seq);

        $items = collect();

        foreach (array_chunk(array_keys($latest), FileTree::CHUNK) as $chunk) {
            $items = $items->merge(
                FileItem::select(File::query())
                    ->where('user_id', $userId)
                    ->whereIn('id', $chunk)
                    ->get(),
            );
        }

        FileItem::withMedia($items);

        if ($withAncestors && $items->isNotEmpty()) {
            FilePaths::ancestorIds($items);
        }

        $items = $items->keyBy(fn (File $file) => strtolower((string) $file->id));

        $changes = [];

        foreach ($latest as $id => $row) {
            /** @var File|null $item */
            $item = $items->get($id);

            $changes[] = [
                'seq' => (int) $row->seq,
                'op' => (string) $row->op,
                'id' => $id,
                'parent_id' => $item !== null
                    ? ($item->parent_id === null ? null : (string) $item->parent_id)
                    : ($row->parent_id === null ? null : (string) $row->parent_id),
                'item' => $item !== null ? FileItem::from($item) : null,
            ];
        }

        $unstamped = ! $full && DB::table('file_changes')->whereNull('seq')->exists();

        return ['changes' => $changes, 'seq' => $next, 'has_more' => $full || $unstamped];
    }

    /** The cursor of the present moment (everything committed so far is behind it). */
    public function currentCursor(): string
    {
        $this->stamp();

        return $this->cursor((int) $this->state()->last_seq);
    }

    public function cursor(int $seq): string
    {
        $token = 'v1.'.$this->logPrefix().'.'.$seq;

        return rtrim(strtr(base64_encode($token), '+/', '-_'), '=');
    }

    /**
     * The seq a cursor stands for.
     *
     * @throws ApiProblem 400 invalid_cursor, 410 cursor_expired (reason: reset or pruned)
     */
    public function parseCursor(string $cursor): int
    {
        $raw = strlen($cursor) <= 128 && preg_match('/\A[A-Za-z0-9_-]+\z/', $cursor) === 1
            ? base64_decode(strtr($cursor, '-_', '+/'), true)
            : false;

        if (! is_string($raw) || preg_match('/\Av1\.([0-9a-f]{8})\.(\d{1,18})\z/', $raw, $m) !== 1) {
            throw ApiProblem::invalidCursor();
        }

        $state = $this->state();
        $seq = (int) $m[2];

        if ($m[1] !== $this->logPrefix($state) || $seq > (int) $state->last_seq) {
            throw self::expired('reset');
        }

        if ($seq < (int) $state->pruned_through) {
            throw self::expired('pruned');
        }

        return $seq;
    }

    /**
     * Delete stamped rows older than $days days, in chunks, and remember
     * the highest seq deleted (cursors before it expire). Returns how many
     * rows went.
     */
    public function prune(int $days): int
    {
        $this->stamp();

        $before = Carbon::now()->subDays(max(1, $days));
        $deleted = 0;
        $highest = 0;

        while (true) {
            $chunk = DB::table('file_changes')
                ->whereNotNull('seq')
                ->where('created_at', '<', $before)
                ->orderBy('id')
                ->limit(self::PRUNE_CHUNK)
                ->get(['id', 'seq']);

            if ($chunk->isEmpty()) {
                break;
            }

            $highest = max($highest, (int) $chunk->max('seq'));

            DB::transaction(function () use ($chunk, $highest): void {
                DB::table('file_changes')->whereIn('id', $chunk->pluck('id')->all())->delete();

                DB::table('file_change_state')
                    ->where('id', 1)
                    ->where('pruned_through', '<', $highest)
                    ->update(['pruned_through' => $highest, 'updated_at' => now()]);
            });

            $deleted += $chunk->count();

            if ($chunk->count() < self::PRUNE_CHUNK) {
                break;
            }
        }

        return $deleted;
    }

    /** A new log id: every cursor handed out so far is void ("reset"). */
    public function reset(): void
    {
        DB::table('file_change_state')->where('id', 1)->update([
            'log_id' => (string) Str::uuid(),
            'updated_at' => now(),
        ]);
    }

    /** Days the log is kept (tidebox.changes_retention_days). */
    public static function retentionDays(): int
    {
        return max(1, (int) config('tidebox.changes_retention_days', 30));
    }

    private function state(): object
    {
        $state = DB::table('file_change_state')->where('id', 1)->first();

        if ($state === null) {
            throw new \RuntimeException('The change log has no state row; run the migrations.');
        }

        return $state;
    }

    private function logPrefix(?object $state = null): string
    {
        $state ??= $this->state();

        return substr(str_replace('-', '', strtolower((string) $state->log_id)), 0, 8);
    }

    private static function expired(string $reason): ApiProblem
    {
        return new ApiProblem(410, 'cursor_expired', 'The cursor is no longer valid. List the offline folders again and continue with a fresh cursor.', ['reason' => $reason]);
    }
}
