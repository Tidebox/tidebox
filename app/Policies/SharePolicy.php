<?php

namespace App\Policies;

use App\Models\Share;
use App\Models\User;

/** A share link belongs to whoever owns the shared file or folder. */
class SharePolicy
{
    public function view(User $user, Share $share): bool
    {
        return $this->owns($user, $share);
    }

    public function update(User $user, Share $share): bool
    {
        return $this->owns($user, $share);
    }

    public function delete(User $user, Share $share): bool
    {
        return $this->owns($user, $share);
    }

    private function owns(User $user, Share $share): bool
    {
        $file = $share->file;

        return $file !== null && $file->user_id === $user->id;
    }
}
