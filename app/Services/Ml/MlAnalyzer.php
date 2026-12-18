<?php

namespace App\Services\Ml;

use App\Models\File;
use App\Models\MlAnalysis;
use App\Models\MlSetting;
use App\Services\BlobStore;
use App\Services\ThumbnailGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends the owner's photos to the ML service and keeps the books
 * (ml_analyses): which file was analysed for which task, from which blob,
 * and what failed.
 *
 * Photos only, once they have a thumbnail. The picture sent is the 2048 px
 * preview rendition when the photo has one, else the original when it is
 * a small JPEG, PNG or WebP, else the 480 px thumbnail: never a large or
 * exotic original, which the app already decoded safely once.
 *
 * What a task returns is stored by that task's own code: MlEmbeddings
 * (clip, P2), MlTexts (ocr, P3), MlFaces (faces, P4).
 */
class MlAnalyzer
{
    /** Originals sent as they are: small, common still formats. */
    private const DIRECT_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly MlClient $client,
        private readonly BlobStore $blobs,
        private readonly ThumbnailGenerator $thumbnails,
        private readonly MlEmbeddings $embeddings,
        private readonly MlTexts $texts,
        private readonly MlFaces $faces,
    ) {}

    public function settings(int $userId): MlSetting
    {
        return MlSetting::query()->firstOrNew(['user_id' => $userId]);
    }

    /**
     * Tasks the owner has switched on, within what the instance allows.
     *
     * @return list<string>
     */
    public function enabledTasks(int $userId): array
    {
        return MlTasks::enabled($this->settings($userId)->tasks);
    }

    /**
     * Tasks to run now: switched on, not paused, and available in the
     * service.
     *
     * @return list<string>
     */
    public function runnableTasks(int $userId): array
    {
        if (! $this->client->configured() || $this->settings($userId)->paused) {
            return [];
        }

        return array_values(array_intersect($this->enabledTasks($userId), $this->client->availableTasks()));
    }

    /**
     * The photos of a user, analysable at all.
     *
     * @return Builder<File>
     */
    public function photos(int $userId): Builder
    {
        return File::query()
            ->where('files.user_id', $userId)
            ->where('files.type', 'file')
            ->notTrashed()
            ->whereNotNull('files.disk_path')
            ->where('files.mime_type', 'like', 'image/%')
            ->whereNotNull('files.thumb_path');
    }

    /**
     * Photos still to analyse for at least one of the tasks: no row for
     * the current content, or a failed row with attempts left.
     *
     * @param  list<string>  $tasks
     * @return Builder<File>
     */
    public function pendingQuery(int $userId, array $tasks): Builder
    {
        return $this->photos($userId)->where(function (Builder $q) use ($tasks): void {
            foreach ($tasks as $task) {
                $q->orWhereNotExists(fn (QueryBuilder $sub) => $this->settled($sub, $task));
            }
        });
    }

    /**
     * Per task: photos analysed, failed for good, and waiting.
     *
     * @return array<string, array{done: int, failed: int, pending: int}>
     */
    public function counts(int $userId): array
    {
        $photos = (clone $this->photos($userId))->count();
        $rows = DB::table('ml_analyses')
            ->join('files', 'files.id', '=', 'ml_analyses.file_id')
            ->where('ml_analyses.user_id', $userId)
            ->where('files.is_trashed', false)
            ->whereColumn('ml_analyses.source_path', 'files.disk_path')
            ->groupBy('ml_analyses.task', 'ml_analyses.state')
            ->selectRaw('ml_analyses.task, ml_analyses.state, count(*) as n, sum(case when ml_analyses.attempts >= ? then 1 else 0 end) as final', [MlAnalysis::MAX_ATTEMPTS])
            ->get();

        // Photos analysed in the last hour: the pace the page estimates
        // the time left from.
        $lastHour = DB::table('ml_analyses')
            ->where('user_id', $userId)
            ->where('state', MlAnalysis::STATE_DONE)
            ->where('analysed_at', '>=', now()->subHour())
            ->groupBy('task')
            ->selectRaw('task, count(*) as n')
            ->pluck('n', 'task');

        $counts = [];

        foreach (MlTasks::ALL as $task) {
            $done = (int) $rows->where('task', $task)->where('state', MlAnalysis::STATE_DONE)->sum('n');
            $failed = (int) $rows->where('task', $task)->where('state', MlAnalysis::STATE_FAILED)->sum('final');
            $counts[$task] = [
                'done' => $done,
                'failed' => $failed,
                'pending' => max(0, $photos - $done - $failed),
                'last_hour' => (int) ($lastHour[$task] ?? 0),
            ];
        }

        return $counts;
    }

    /**
     * Photos analysed per hour and task over the last $days days, for the
     * chart of Settings > Intelligence: [{at: hour start in UTC, ISO 8601,
     * task, n}], oldest first. Analyses forgotten by "analyse again" are
     * gone from it too.
     *
     * @return list<array{at: string, task: string, n: int}>
     */
    public function history(int $userId, int $days = 30): array
    {
        $hour = DB::connection()->getDriverName() === 'pgsql'
            ? "to_char(date_trunc('hour', analysed_at), 'YYYY-MM-DD\"T\"HH24:00:00\"Z\"')"
            : "strftime('%Y-%m-%dT%H:00:00Z', analysed_at)";

        return DB::table('ml_analyses')
            ->where('user_id', $userId)
            ->where('state', MlAnalysis::STATE_DONE)
            ->where('analysed_at', '>=', now()->subDays($days)->startOfHour())
            ->groupByRaw("{$hour}, task")
            ->orderByRaw($hour)
            ->selectRaw("{$hour} as at, task, count(*) as n")
            ->get()
            ->map(fn (object $row): array => ['at' => (string) $row->at, 'task' => (string) $row->task, 'n' => (int) $row->n])
            ->all();
    }

    /** Forgets every analysis of a task, so its photos are analysed again. */
    public function reset(int $userId, string $task): int
    {
        if ($task === MlTasks::CLIP) {
            $this->embeddings->forget($userId);
        }

        if ($task === MlTasks::OCR) {
            $this->texts->forget($userId);
        }

        if ($task === MlTasks::FACES) {
            $this->faces->forget($userId);
        }

        return MlAnalysis::query()->where('user_id', $userId)->where('task', $task)->delete();
    }

    /**
     * Analyses one photo for the tasks it still needs among $tasks.
     * Returns the tasks done, or null when the photo failed.
     *
     * @param  list<string>  $tasks
     * @return list<string>|null
     *
     * @throws MlUnavailable when the service cannot be used (nothing is written)
     */
    public function analyse(File $file, array $tasks): ?array
    {
        $settled = MlAnalysis::query()
            ->where('file_id', $file->id)
            ->where('source_path', $file->disk_path)
            ->where(fn (Builder $q) => $q->where('state', MlAnalysis::STATE_DONE)->orWhere('attempts', '>=', MlAnalysis::MAX_ATTEMPTS))
            ->pluck('task')
            ->all();
        $wanted = array_values(array_diff($tasks, $settled));

        if ($wanted === []) {
            return [];
        }

        try {
            [$bytes, $name] = $this->picture($file);
            $answer = $this->client->analyze($bytes, $name, $wanted);
        } catch (MlRejected $e) {
            $this->record($file, $wanted, MlAnalysis::STATE_FAILED, $e->reason.': '.$e->getMessage());

            return null;
        } catch (MlUnavailable $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->record($file, $wanted, MlAnalysis::STATE_FAILED, $e->getMessage());

            return null;
        }

        $done = [];

        foreach (array_intersect($wanted, array_keys($answer['results'])) as $task) {
            $result = (array) $answer['results'][$task];

            try {
                $model = $this->keep($file, $task, $result, $answer['width'], $answer['height']);
            } catch (Throwable $e) {
                $this->record($file, [$task], MlAnalysis::STATE_FAILED, 'store: '.$e->getMessage());

                continue;
            }

            $this->record($file, [$task], MlAnalysis::STATE_DONE, null, $model);
            $done[] = $task;
        }

        return $done;
    }

    /**
     * The picture to send: [bytes, file name].
     *
     * @return array{0: string, 1: string}
     */
    private function picture(File $file): array
    {
        $disk = File::thumbStorage();
        $rendition = $this->thumbnails->existingRendition($file);

        if ($rendition !== null) {
            return [(string) $disk->get($rendition), 'preview.webp'];
        }

        $mime = strtolower((string) $file->mime_type);

        if (in_array($mime, self::DIRECT_MIMES, true) && (int) $file->size <= ThumbnailGenerator::RENDITION_MIN_BYTES) {
            $bytes = @file_get_contents($this->blobs->absolutePath((string) $file->disk_path));

            if (is_string($bytes) && $bytes !== '') {
                return [$bytes, 'original.'.substr($mime, 6)];
            }
        }

        $thumb = (string) $file->thumb_path;

        if ($thumb === '' || ! $disk->exists($thumb)) {
            throw new \RuntimeException('No picture to send yet.');
        }

        return [(string) $disk->get($thumb), 'thumb.webp'];
    }

    /**
     * Stores what a task found; returns the model that found it.
     *
     * @param  array<string, mixed>  $result
     */
    private function keep(File $file, string $task, array $result, int $width, int $height): ?string
    {
        $model = isset($result['model']) ? (string) $result['model'] : null;

        if ($task === MlTasks::CLIP) {
            $this->embeddings->store($file, (string) $model, (array) ($result['vector'] ?? []));
        }

        if ($task === MlTasks::OCR) {
            $this->texts->store($file, $result);
        }

        if ($task === MlTasks::FACES) {
            $this->faces->store($file, $result, $width, $height);
        }

        return $model;
    }

    /** @param  list<string>  $tasks */
    private function record(File $file, array $tasks, string $state, ?string $error, ?string $model = null): void
    {
        foreach ($tasks as $task) {
            $row = MlAnalysis::query()->firstOrNew(['file_id' => $file->id, 'task' => $task]);
            $sameContent = $row->exists && $row->source_path === $file->disk_path;

            $row->fill([
                'user_id' => $file->user_id,
                'state' => $state,
                'source_path' => $file->disk_path,
                'model' => $model === null ? null : mb_substr($model, 0, 128),
                'attempts' => $state === MlAnalysis::STATE_FAILED && $sameContent ? $row->attempts + 1 : 1,
                'error' => $error === null ? null : mb_substr($error, 0, 255),
                'analysed_at' => now(),
            ])->save();
        }
    }

    /** A row that settles a photo for a task: done, or failed for good. */
    private function settled(QueryBuilder $sub, string $task): void
    {
        $sub->selectRaw('1')
            ->from('ml_analyses')
            ->whereColumn('ml_analyses.file_id', 'files.id')
            ->whereColumn('ml_analyses.source_path', 'files.disk_path')
            ->where('ml_analyses.task', $task)
            ->where(fn (QueryBuilder $q) => $q
                ->where('ml_analyses.state', MlAnalysis::STATE_DONE)
                ->orWhere('ml_analyses.attempts', '>=', MlAnalysis::MAX_ATTEMPTS));
    }
}
