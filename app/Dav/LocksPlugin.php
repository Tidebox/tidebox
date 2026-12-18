<?php

namespace App\Dav;

use App\Support\FileName;
use Sabre\DAV\Locks\Plugin;

/**
 * sabre's lock plugin (DAV class 2: LOCK, UNLOCK, the "2" in the DAV
 * header, 423 for writes without the token, lockdiscovery in PROPFIND)
 * with one correction to the clean-up after a delete or a move.
 *
 * sabre removes every lock under a path once something there was
 * "unbound". In Tidebox a MOVE over an existing file keeps the
 * destination file (OverwritePlugin): the client that locked it still
 * holds the document, so its lock must stay. The clean-up is skipped
 * while an item still exists at the path; a real delete or the source of
 * a move clears the locks as before. sabre's check also took a sibling
 * whose name starts with the same letters ("a/b" cleared "a/bc"); here
 * only the path itself and what is inside it count.
 */
class LocksPlugin extends Plugin
{
    /**
     * @param  string  $path
     */
    public function afterUnbind($path): void
    {
        $path = (string) $path;

        if ($this->server->tree->nodeExists($path)) {
            return;
        }

        $normalized = trim(FileName::normalize($path), '/');

        foreach ($this->getLocks($path, true) as $lock) {
            $uri = (string) $lock->uri;

            $inside = $normalized === ''
                || $uri === $normalized
                || str_starts_with($uri, $normalized.'/');

            // A lock on a parent folder stays.
            if (! $inside) {
                continue;
            }

            $this->unlockNode($path, $lock);
        }
    }
}
