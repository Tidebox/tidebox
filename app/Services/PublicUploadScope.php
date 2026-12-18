<?php

namespace App\Services;

use App\Models\File;
use App\Models\Share;
use App\Models\User;

/**
 * Where a visitor of an upload-only link may put files, and who the visitor
 * is. Built by App\Http\Controllers\PublicUploadController once the link
 * has passed every guard; App\Services\UploadSessionService uses it instead
 * of a signed-in user:
 *
 *  - the files belong to the owner of the shared folder and land directly
 *    in it (no other folder, no sub-path);
 *  - a name that is taken is never replaced: the new file is kept next to
 *    the old one as "name (2).ext";
 *  - the sessions are bound to the link and to the visitor (guestKey, the
 *    sha1 of their session id), so nobody else can see, continue or cancel
 *    them.
 */
final readonly class PublicUploadScope
{
    public function __construct(
        public Share $share,
        public File $folder,
        public User $owner,
        public string $guestKey,
    ) {}

    /**
     * Largest single file a visitor may send (bytes): the configured public
     * limit, and never above the server's own upload limit. 0 = no limit of
     * its own (the quota and the free disk still apply).
     */
    public static function maxBytes(): int
    {
        $public = max(0, (int) config('tidebox.public_upload_max_bytes'));
        $server = max(0, (int) config('tidebox.upload_max_file_size'));

        if ($public === 0) {
            return $server;
        }

        return $server === 0 ? $public : min($public, $server);
    }

    /**
     * Bytes one upload link accepts in any 24 hours, all visitors together
     * (tidebox.public_upload_daily_bytes). 0 = no limit of its own.
     */
    public static function dailyBytes(): int
    {
        return max(0, (int) config('tidebox.public_upload_daily_bytes'));
    }
}
