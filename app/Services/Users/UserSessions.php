<?php

namespace App\Services\Users;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The browser sessions of an account, in whatever store the server keeps
 * them: counted (tidebox:user) or removed (new password, disabled
 * account). Stores that cannot be searched by account answer null.
 */
final class UserSessions
{
    /**
     * Remove every session of the account. Returns how many were removed,
     * or null when the session store cannot be searched by account.
     */
    public function forget(User $user): ?int
    {
        return match ((string) config('session.driver')) {
            'database' => $this->databaseSessions($user)?->delete(),
            'file' => $this->fileSessions($user, delete: true),
            'array' => 0,
            default => null,
        };
    }

    /** How many sessions the account has, or null when the store cannot tell. */
    public function count(User $user): ?int
    {
        return match ((string) config('session.driver')) {
            'database' => $this->databaseSessions($user)?->count(),
            'file' => $this->fileSessions($user, delete: false),
            default => null,
        };
    }

    private function databaseSessions(User $user): ?Builder
    {
        $connection = config('session.connection');
        $table = (string) config('session.table', 'sessions');

        if (! Schema::connection($connection)->hasTable($table)) {
            return null;
        }

        return DB::connection($connection)->table($table)->where('user_id', $user->getAuthIdentifier());
    }

    /**
     * Count (and optionally delete) the session files that belong to the
     * account. A session file holds the whole session; the signed-in user is
     * stored under the guard's own key.
     */
    private function fileSessions(User $user, bool $delete): ?int
    {
        $directory = (string) config('session.files');

        if ($directory === '' || ! is_dir($directory)) {
            return 0;
        }

        $guard = Auth::guard((string) config('fortify.guard', 'web'));

        if (! method_exists($guard, 'getName')) {
            return null;
        }

        $key = $guard->getName();
        $json = config('session.serialization', 'php') === 'json';
        $encrypted = (bool) config('session.encrypt', false);
        $found = 0;

        foreach (scandir($directory) ?: [] as $entry) {
            $path = $directory.DIRECTORY_SEPARATOR.$entry;

            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.') || ! is_file($path)) {
                continue;
            }

            $raw = @file_get_contents($path);

            if (! is_string($raw) || $raw === '') {
                continue;
            }

            if ($encrypted) {
                try {
                    $raw = Crypt::decrypt($raw);
                } catch (DecryptException) {
                    continue;
                }
            }

            $data = $json
                ? json_decode((string) $raw, true)
                : @unserialize((string) $raw, ['allowed_classes' => false]);

            if (! is_array($data) || ! array_key_exists($key, $data)) {
                continue;
            }

            if ((string) $data[$key] !== (string) $user->getAuthIdentifier()) {
                continue;
            }

            if (! $delete || @unlink($path)) {
                $found++;
            }
        }

        return $found;
    }
}
