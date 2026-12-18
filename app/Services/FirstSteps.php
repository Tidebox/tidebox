<?php

namespace App\Services;

use App\Models\AppPassword;
use App\Models\Device;
use App\Models\File;
use App\Models\User;

/**
 * The "First steps" notice of the files page after the first-run wizard:
 * four things a new owner usually does, each ticked as soon as it is done.
 * Null (no notice) once closed, or when all four are done.
 */
final class FirstSteps
{
    /**
     * @return array{files: bool, phone: bool, computer: bool, security: bool}|null
     */
    public static function for(?User $user): ?array
    {
        if ($user === null || $user->first_steps_dismissed_at !== null) {
            return null;
        }

        $id = (int) $user->getKey();

        $steps = [
            'files' => File::query()->where('user_id', $id)->where('is_trashed', false)->exists(),
            'phone' => Device::query()->where('user_id', $id)->active()->exists(),
            // A WebDAV client: an app password that no paired phone holds.
            'computer' => AppPassword::query()
                ->where('user_id', $id)
                ->whereNotIn('id', Device::query()->whereNotNull('app_password_id')->select('app_password_id'))
                ->exists(),
            'security' => $user->two_factor_confirmed_at !== null || $user->passkeys()->exists(),
        ];

        return in_array(false, $steps, true) ? $steps : null;
    }
}
