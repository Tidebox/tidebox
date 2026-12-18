<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Models\User;
use App\Services\Ml\MlAnalyzer;
use App\Services\Ml\MlClient;
use App\Services\Ml\MlTasks;
use App\Services\Ml\MlUnavailable;
use Illuminate\Console\Command;

/**
 * Sends the photos that still need it to the ML service (docs/ml.md), for
 * the tasks each owner switched on and the service offers. Goes on from
 * where the last run stopped; a photo is analysed again only when its
 * content changes, after a reset in Settings > Intelligence, or (up to
 * three attempts) after a failure.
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
        {--chunk=100 : Rows read per database query}';

    protected $description = 'Analyse photos with the optional ML service';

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

        foreach (User::query()->orderBy('id')->pluck('id') as $userId) {
            $tasks = $analyzer->runnableTasks((int) $userId);

            if ($only !== []) {
                $tasks = array_values(array_intersect($tasks, $only));
            }

            if ($tasks === []) {
                $this->line("User {$userId}: no task to run (switched off, paused, or not available in the service).", verbosity: 'v');

                continue;
            }

            $after = null;

            while (true) {
                $rows = $analyzer->pendingQuery((int) $userId, $tasks)
                    ->when($after !== null, fn ($q) => $q->where('files.id', '>', $after))
                    ->orderBy('files.id')
                    ->limit($chunk)
                    ->get(['files.id', 'files.user_id', 'files.mime_type', 'files.size', 'files.disk_path', 'files.thumb_path']);

                if ($rows->isEmpty()) {
                    break;
                }

                foreach ($rows as $file) {
                    /** @var File $file */
                    if (($limit > 0 && $done + $failed >= $limit) || ($seconds > 0 && microtime(true) - $started > $seconds)) {
                        break 3;
                    }

                    $after = (string) $file->id;

                    try {
                        $result = $analyzer->analyse($file, $tasks);
                    } catch (MlUnavailable $e) {
                        $this->warn('Stopped: '.$e->getMessage());

                        break 3;
                    }

                    $result === null ? $failed++ : $done++;

                    // Each request leaves the picture's bytes in reference
                    // cycles (HTTP client streams) that PHP's collector only
                    // reaches after many more objects: without this a long
                    // scan climbs past a 128 MB memory_limit.
                    gc_collect_cycles();
                }
            }
        }

        $this->info("Analysed {$done} photo(s), {$failed} failed.");

        return self::SUCCESS;
    }
}
