<?php

namespace App\Policies;

use App\Models\Album;
use App\Models\User;

/** Albums are private to their owner: nobody else may see or change one. */
class AlbumPolicy
{
    public function view(User $user, Album $album): bool
    {
        return $album->user_id === $user->id;
    }

    public function update(User $user, Album $album): bool
    {
        return $album->user_id === $user->id;
    }

    public function delete(User $user, Album $album): bool
    {
        return $album->user_id === $user->id;
    }
}
