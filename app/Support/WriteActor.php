<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Who is writing right now: the signed-in account, or the account a
 * queued job works for (run()). Used where the owner of a file and the
 * account changing it may differ, a folder shared with "Can edit": such a
 * writer's saves never decide how much of the owner's history is kept
 * (File::replaceContents()).
 */
final class WriteActor
{
    private static bool $pinned = false;

    private static ?int $id = null;

    /** The account writing, null when nobody is signed in (console, queue). */
    public static function id(): ?int
    {
        if (self::$pinned) {
            return self::$id;
        }

        return Auth::hasUser() ? (int) Auth::id() : null;
    }

    /** Run $callback as written by $id (a queued job's requester). */
    public static function run(?int $id, callable $callback): mixed
    {
        [$pinned, $previous] = [self::$pinned, self::$id];
        self::$pinned = true;
        self::$id = $id;

        try {
            return $callback();
        } finally {
            self::$pinned = $pinned;
            self::$id = $previous;
        }
    }

    /** Whether the writer is an account other than the owner. */
    public static function isRecipientOf(int $ownerId): bool
    {
        $id = self::id();

        return $id !== null && $id !== $ownerId;
    }
}
