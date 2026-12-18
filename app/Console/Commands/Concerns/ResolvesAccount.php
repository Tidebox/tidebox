<?php

namespace App\Console\Commands\Concerns;

use App\Models\User;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * The --user option of the file commands: an e-mail address or an id, and
 * optional while the installation has exactly one account.
 */
trait ResolvesAccount
{
    /**
     * The account named by --user, or null after printing why there is none.
     */
    protected function resolveAccount(): ?User
    {
        $option = trim((string) $this->option('user'));

        if ($option === '') {
            $count = User::query()->count();

            if ($count === 1) {
                return User::query()->first();
            }

            $this->error($count === 0
                ? 'There is no account yet (create one with php artisan tidebox:user).'
                : 'There are several accounts: name one with --user=<e-mail or id>.');

            return null;
        }

        $user = ctype_digit($option)
            ? User::query()->find((int) $option)
            : (User::query()->where('email', $option)->first()
                ?? User::query()->whereRaw('lower(email) = ?', [Str::lower($option)])->orderBy('id')->first());

        if ($user === null) {
            $this->error('No account matches --user='.OutputFormatter::escape($option).'.');
        }

        return $user;
    }
}
