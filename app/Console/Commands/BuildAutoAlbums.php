<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AutoAlbums;
use Illuminate\Console\Command;
use Throwable;

/**
 * Rebuilds the cached automatic albums (trips, events, places, years,
 * kinds, cameras; App\Services\AutoAlbums) of every user whose gallery
 * changed since the last build. Cheap when nothing changed: one signature
 * query per user. Scheduled hourly.
 */
class BuildAutoAlbums extends Command
{
    protected $signature = 'tidebox:auto-albums
        {--force : Rebuild even when nothing changed}
        {--user= : Only this user id}';

    protected $description = 'Rebuild the automatic photo albums of users whose gallery changed';

    public function handle(AutoAlbums $albums): int
    {
        $failed = 0;

        $users = User::query()
            ->when($this->option('user'), fn ($q, $id) => $q->whereKey((int) $id))
            ->pluck('id');

        foreach ($users as $id) {
            try {
                $started = microtime(true);
                $built = $albums->refresh((int) $id, (bool) $this->option('force'));

                if ($built) {
                    $count = count($albums->cached((int) $id)['albums']);
                    $this->line(sprintf('User %d: %d album(s) in %.1f s.', $id, $count, microtime(true) - $started));
                } else {
                    $this->line("User {$id}: unchanged.");
                }
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->error("User {$id}: {$e->getMessage()}");
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
