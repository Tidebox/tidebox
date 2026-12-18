<?php

namespace App\Rules;

use App\Exceptions\Files\InvalidParent;
use App\Models\User;
use App\Services\Sharing\FileAccess;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;

/**
 * The value is the id of a live folder the current user may add to: one
 * of their own, or one another account shared with them for editing (web
 * app only). Null means the user's root and is left to "nullable".
 *
 * The controller then asks FileAccess::writableFolderOwner() whose tree
 * the new items belong to.
 */
class WritableFolder implements ValidationRule
{
    /** @param  bool  $read  enough to read the folder (pickers), not to add */
    public function __construct(private bool $read = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        $user = Auth::user();

        if (! is_string($value) || ! $user instanceof User) {
            $fail(__('files.parent_invalid'));

            return;
        }

        $access = app(FileAccess::class);

        try {
            $this->read
                ? $access->readableFolderOwner($user, $value)
                : $access->writableFolderOwner($user, $value);
        } catch (InvalidParent) {
            $fail(__('files.parent_invalid'));
        }
    }
}
