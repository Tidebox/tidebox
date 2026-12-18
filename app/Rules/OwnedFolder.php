<?php

namespace App\Rules;

use App\Exceptions\Files\InvalidParent;
use App\Services\FileTree;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;

/**
 * The value is the id of a live folder of the user (the current user unless
 * one is given). Null means the root and is left to the "nullable" rule.
 *
 * Replaces "exists:files,id", which accepted other users' folders, trashed
 * folders and plain files as a destination.
 */
class OwnedFolder implements ValidationRule
{
    public function __construct(private ?int $userId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        $userId = $this->userId ?? Auth::id();

        if (! is_string($value) || $userId === null) {
            $fail(__('files.parent_invalid'));

            return;
        }

        try {
            app(FileTree::class)->resolveFolder($value, (int) $userId);
        } catch (InvalidParent) {
            $fail(__('files.parent_invalid'));
        }
    }
}
