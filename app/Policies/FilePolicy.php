<?php

namespace App\Policies;

use App\Models\File;
use App\Models\User;
use App\Services\Sharing\FileAccess;
use Illuminate\Auth\Access\Response;

/**
 * The web app's rules for one file or folder. The owner may do everything;
 * an account the item is shared with (App\Models\FileGrant) gets what
 * App\Services\Sharing\FileAccess allows. The mobile API and WebDAV do not
 * use this policy: they only ever reach the account's own rows.
 *
 * An item the account does not reach at all (someone else's, not shared
 * with it) answers 404, as if it did not exist: its id reveals nothing.
 * An item it reaches but may not do this with answers 403.
 */
class FilePolicy
{
    public function __construct(private FileAccess $access) {}

    /** Open, preview, download, copy out and details. */
    public function view(User $user, File $file): Response
    {
        return $this->decide($user, $file, 'view');
    }

    /** New content, versions, add items inside a folder. */
    public function update(User $user, File $file): Response
    {
        return $this->decide($user, $file, 'edit');
    }

    /** Rename and folder appearance: never the root of a share. */
    public function rename(User $user, File $file): Response
    {
        return $this->decide($user, $file, 'manage');
    }

    /** Move inside the shared tree: never the root of a share. */
    public function move(User $user, File $file): Response
    {
        return $this->decide($user, $file, 'manage');
    }

    /** Move to the (owner's) trash: never the root of a share. */
    public function delete(User $user, File $file): Response
    {
        return $this->decide($user, $file, 'manage');
    }

    /** Public links and people: the owner only (no resharing). */
    public function share(User $user, File $file): Response
    {
        return $this->decide($user, $file, 'owner');
    }

    /**
     * What stays the owner's alone: the star, deleting versions, the
     * folder's photos in the Photos view.
     */
    public function own(User $user, File $file): Response
    {
        return $this->decide($user, $file, 'owner');
    }

    public function restore(User $user, File $file): Response
    {
        return $this->decide($user, $file, 'owner');
    }

    public function forceDelete(User $user, File $file): Response
    {
        return $this->decide($user, $file, 'owner');
    }

    private function decide(User $user, File $file, string $ability): Response
    {
        if ((int) $file->user_id === (int) $user->id) {
            return Response::allow();
        }

        if ($this->access->permission($user, $file) === null) {
            return Response::denyAsNotFound();
        }

        return $this->access->allows($user, $file, $ability)
            ? Response::allow()
            : Response::deny();
    }
}
