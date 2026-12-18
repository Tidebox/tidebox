<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Models\User;
use App\Services\Ml\MlAnalyzer;
use App\Services\Ml\MlClient;
use App\Services\Ml\MlTasks;
use App\Services\Ml\MlUnavailable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Sends the photos that still need it to the ML service (docs/ml.md), for
 * the tasks each owner switched on and the service offers. Goes on from
 * where the last run stopped; a photo is analysed again only when its
 * content changes, after a reset in Settings > Intelligence, or (up to
 * three attempts) after a failure.
 *
 * Accounts take turns of a few photos each (--chunk), so one large
 * library cannot hold back the others, and each run starts with the
 * account after the one served last.
 *
 * Does nothing, successfully, when the service is not configured: the
 * scheduler runs it on every instance.
 */
class MlScan extends Command
{
    protected $signature = 'tidebox:ml-scan
        {--task=* : Only these tasks (clip, ocr, faces)}
        {--limit=0 : Analyse at most this many photos (0: all)}
        {--seconds=0 : Start no new photo after this many seconds (0: no limit)}
        {--chunk=10 : Photos per account per turn (rows read per database query)}';

    protected $description = 'Analyse photos with the optional ML service';

    /** The account whose turn comes first in the next run (lowest id from here, then around). */
    private const NEXT_USER_KEY = 'cloudspace:ml-scan:next-user';

    public function handle(MlClient $client, MlAnalyzer $analyzer): int
    {
        if (! $client->configured()) {
            $this->line('The ML service is not configured (TIDEBOX_ML_URL): nothing to do.');

            return self::SUCCESS;
        }

        $only = array_values(array_filter((array) $this->option('task'), fn ($t) => MlTasks::valid((string) $t)));
        $limit = max(0, (int) $this->option('limit'));
        $seconds = max(0, (int) $this->option('seconds'));
        $chunk = max(1, min(1000, (int) $this->option('chunk')));
        $started = microtime(true);
        $done = 0;
        $failed = 0;

        // Every account that has something to do gets a turn of up to
        // $chunk photos, round after round, each going on from its own
        // cursor, so one large library cannot take the whole budget of a
        // run. The first turn goes to the account after the one served
        // last time: a budget smaller than one turn per account still
        // reaches every account in a few runs.
        $ids = User::query()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id);
        $from = (int) Cache::get(self::NEXT_USER_KEY, 0);
        $turns = [];
        $served = null;

        foreach ([...$ids->filter(fn (int $id) => $id >= $from), ...$ids->filter(fn (int $id) => $id < $from)] as $userId) {
            $tasks = $analyzer->runnableTasks($userId);

            if ($only !== []) {
                $tasks = array_values(array_intersect($tasks, $only));
            }

            if ($tasks === []) {
                $this->line("User {$userId}: no task to run (switched off, paused, or not available in the service).", verbosity: 'v');

                continue;
            }

            $turns[$userId] = ['tasks' => $tasks, 'after' => null];
        }

        while ($turns !== []) {
            foreach ($turns as $userId => $turn) {
                $rows = $analyzer->pendingQuery($userId, $turn['tasks'])
                    ->when($turn['after'] !== null, fn ($q) => $q->where('files.id', '>', $turn['after']))
                    ->orderBy('files.id')
                    ->limit($chunk)
                    ->get(['files.id', 'files.user_id', 'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path']);

                foreach ($rows as $file) {
                    /** @var File $file */
                    if (($limit > 0 && $done + $failed >= $limit) || ($seconds > 0 && microtime(true) - $started > $seconds)) {
                        break 3;
                    }

                    $turns[$userId]['after'] = (string) $file->id;

                    try {
                        $result = $analyzer->analyse($file, $turn['tasks']);
                    } catch (MlUnavailable $e) {
                        $this->warn('Stopped: '.$e->getMessage());

                        break 3;
                    }

                    $result === null ? $failed++ : $done++;

                    if ($served !== $userId) {
                        $served = $userId;
                        Cache::forever(self::NEXT_USER_KEY, $userId + 1);
                    }

                    // Each request leaves the picture's bytes in reference
                    // cycles (HTTP client streams) that PHP's collector only
                    // reaches after many more objects: without this a long
                    // scan climbs past a 128 MB memory_limit.
                    gc_collect_cycles();
                }

                // A short turn means nothing is left after the cursor.
                if ($rows->count() < $chunk) {
                    unset($turns[$userId]);
                }
            }
        }

        $this->info("Analysed {$done} photo(s), {$failed} failed.");

        return self::SUCCESS;
    }
}
