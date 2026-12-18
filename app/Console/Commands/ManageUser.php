<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Throwable;

/**
 * The owner's way to create and recover the account from the shell.
 *
 * Tidebox is a single-owner installation: the web interface offers no
 * registration, no "forgot password" and no account deletion, so everything
 * that would need them is done here, by whoever has shell access to the
 * server.
 *
 *   php artisan tidebox:user me@example.com --name="Me"
 *       creates the account (asks for the password twice, hidden)
 *   php artisan tidebox:user me@example.com
 *       shows the state of the account
 *   php artisan tidebox:user me@example.com --reset-password
 *       sets a new password and signs the account out everywhere
 *   php artisan tidebox:user me@example.com --disable-2fa
 *       removes two-factor authentication and every passkey
 *
 * The command never deletes an account and never touches a file.
 */
class ManageUser extends Command
{
    private const PASSWORD_ATTEMPTS = 3;

    protected $signature = 'tidebox:user
        {email : E-mail address of the account}
        {--name= : Display name (used on creation; renames an existing account)}
        {--reset-password : Set a new password and sign the account out everywhere}
        {--disable-2fa : Remove two-factor authentication and every passkey of the account}
        {--password-stdin : Read the password from standard input (one line) instead of asking for it}
        {--force : Allow creating the account although another account already exists}';

    protected $description = 'Create the owner account, show its state, reset its password or remove its two-factor authentication';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));

        if (! $this->validates(['email' => $email], ['email' => ['required', 'string', 'email', 'max:255']])) {
            return self::INVALID;
        }

        $name = $this->option('name');

        if ($name !== null) {
            $name = trim((string) $name);

            if (! $this->validates(['name' => $name], ['name' => ['required', 'string', 'max:255']])) {
                return self::INVALID;
            }
        }

        $user = $this->findUser($email);

        return $user === null
            ? $this->createUser($email, $name)
            : $this->updateUser($user, $name);
    }

    /**
     * The account with this address. Sign-in lowercases the address, so the
     * lookup ignores case too; an exact match wins when both exist.
     */
    private function findUser(string $email): ?User
    {
        return User::query()->where('email', $email)->first()
            ?? User::query()->whereRaw('lower(email) = ?', [$email])->orderBy('id')->first();
    }

    private function createUser(string $email, ?string $name): int
    {
        $existing = User::query()->orderBy('id')->pluck('email');

        if ($existing->isNotEmpty() && ! $this->option('force')) {
            $this->error("No account has the address {$email}, and this installation already has an account:");

            foreach ($existing->take(10) as $address) {
                $this->line("  - {$address}");
            }

            if ($existing->count() > 10) {
                $this->line('  - ... and '.($existing->count() - 10).' more');
            }

            $this->line('');
            $this->line('Tidebox is meant for a single owner. If the address above is the one you wanted,');
            $this->line('run the command again with it. To really create a second account, add --force.');

            return self::FAILURE;
        }

        if ($name === null) {
            $name = $this->defaultName($email);

            if ($this->input->isInteractive() && ! $this->option('password-stdin')) {
                $name = trim((string) $this->ask('Display name', $name));

                if (! $this->validates(['name' => $name], ['name' => ['required', 'string', 'max:255']])) {
                    return self::INVALID;
                }
            }
        }

        $password = $this->obtainPassword("Password for {$email}");

        if ($password === null) {
            return self::FAILURE;
        }

        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            // Hashed by the model cast.
            'password' => $password,
            // The instance sends no mail: the address counts as verified.
            'email_verified_at' => now(),
        ])->save();

        $this->info("Account created: {$user->name} <{$user->email}>.");
        $this->line('Sign in at '.rtrim((string) config('app.url'), '/').'/login');

        if ($this->option('disable-2fa')) {
            $this->line('A new account has no two-factor authentication and no passkey: nothing to remove.');
        }

        return self::SUCCESS;
    }

    private function updateUser(User $user, ?string $name): int
    {
        $resetPassword = (bool) $this->option('reset-password');
        $disableTwoFactor = (bool) $this->option('disable-2fa');
        $rename = $name !== null && $name !== $user->name;

        if (! $resetPassword && ! $disableTwoFactor && ! $rename) {
            $this->showStatus($user);

            return self::SUCCESS;
        }

        // The password is asked before anything is changed, so a cancelled
        // or failed prompt leaves the account exactly as it was.
        $password = null;

        if ($resetPassword) {
            $password = $this->obtainPassword("New password for {$user->email}");

            if ($password === null) {
                return self::FAILURE;
            }
        }

        if ($rename) {
            $user->forceFill(['name' => $name])->save();
            $this->info("Name changed to {$user->name}.");
        }

        if ($password !== null) {
            $this->resetPassword($user, $password);
        }

        if ($disableTwoFactor) {
            $this->disableTwoFactor($user);
        }

        return self::SUCCESS;
    }

    private function resetPassword(User $user, string $password): void
    {
        $user->forceFill([
            'password' => $password,
            // A new token makes every "remember me" cookie worthless.
            'remember_token' => Str::random(60),
        ])->save();

        // A reset link requested earlier must not outlive the reset.
        try {
            $table = (string) config('auth.passwords.users.table', 'password_reset_tokens');

            if (Schema::hasTable($table)) {
                DB::table($table)->whereRaw('lower(email) = ?', [Str::lower((string) $user->email)])->delete();
            }
        } catch (Throwable $e) {
            report($e);
        }

        $this->info("Password changed for {$user->email}.");

        $sessions = $this->forgetSessions($user);

        if ($sessions === null) {
            $driver = (string) config('session.driver');

            $this->warn("Sessions are kept in the '{$driver}' store, which cannot be searched by account:");
            $this->warn('browsers that are signed in now stay signed in until their session expires.');
        } else {
            $this->line($sessions === 0
                ? 'No browser was signed in.'
                : "Signed out everywhere ({$sessions} ".Str::plural('session', $sessions).' removed).');
        }
    }

    private function disableTwoFactor(User $user): void
    {
        $hadTwoFactor = $user->two_factor_secret !== null
            || $user->two_factor_recovery_codes !== null
            || $user->two_factor_confirmed_at !== null;

        // Fortify's own action: clears two_factor_secret,
        // two_factor_recovery_codes and two_factor_confirmed_at.
        app(DisableTwoFactorAuthentication::class)($user);

        $passkeys = Schema::hasTable('passkeys') ? (int) $user->passkeys()->delete() : 0;

        if (! $hadTwoFactor && $passkeys === 0) {
            $this->line("{$user->email} had no two-factor authentication and no passkey.");

            return;
        }

        $this->info("Two-factor authentication removed for {$user->email}"
            .($passkeys > 0 ? ", {$passkeys} ".Str::plural('passkey', $passkeys).' deleted.' : '.'));
        $this->line('The account now signs in with e-mail and password only. Set them up again under Settings > Security.');
    }

    private function showStatus(User $user): void
    {
        $twoFactor = match (true) {
            $user->two_factor_confirmed_at !== null => 'on',
            $user->two_factor_secret !== null => 'started, not confirmed',
            default => 'off',
        };

        $rows = [
            ['Name', (string) $user->name],
            ['E-mail', (string) $user->email],
            ['Created', $user->created_at?->toDateTimeString() ?? '-'],
            ['Two-factor', $twoFactor],
            ['Passkeys', Schema::hasTable('passkeys') ? (string) $user->passkeys()->count() : '0'],
        ];

        $sessions = $this->countSessions($user);

        if ($sessions !== null) {
            $rows[] = ['Signed-in browsers', (string) $sessions];
        }

        $this->table(['Account', ''], $rows);
        $this->line('Nothing was changed. Options: --name=..., --reset-password, --disable-2fa.');
    }

    /**
     * Ask for a password (hidden, twice) or read it from standard input, and
     * check it against the application's password policy. Null when no
     * acceptable password was given; the reason has been printed.
     */
    private function obtainPassword(string $label): ?string
    {
        if ($this->option('password-stdin')) {
            $password = $this->readPasswordFromStdin();

            if ($password === null) {
                $this->error('No password arrived on standard input.');

                return null;
            }

            return $this->passwordIsAcceptable($password) ? $password : null;
        }

        if (! $this->input->isInteractive()) {
            $this->error('A password is needed, and this run cannot ask for it.');
            $this->line('Run the command in a terminal, or pipe the password in with --password-stdin.');

            return null;
        }

        for ($attempt = 1; $attempt <= self::PASSWORD_ATTEMPTS; $attempt++) {
            $password = (string) $this->secret($label);

            if ($password === '') {
                $this->error('The password cannot be empty.');

                continue;
            }

            if (! $this->passwordIsAcceptable($password)) {
                continue;
            }

            if ((string) $this->secret('Repeat the password') !== $password) {
                $this->error('The two passwords are not the same.');

                continue;
            }

            return $password;
        }

        $this->error('No password was set after '.self::PASSWORD_ATTEMPTS.' attempts. Nothing was changed.');

        return null;
    }

    /**
     * One line from standard input, without its line ending. Spaces are part
     * of the password and are kept.
     */
    private function readPasswordFromStdin(): ?string
    {
        $stream = defined('STDIN') ? STDIN : @fopen('php://stdin', 'r');

        if (! is_resource($stream)) {
            return null;
        }

        $line = fgets($stream);

        if ($line === false) {
            return null;
        }

        $line = rtrim($line, "\r\n");

        return $line === '' ? null : $line;
    }

    private function passwordIsAcceptable(string $password): bool
    {
        // The same policy as the "change password" form. In production it
        // includes the breached-password lookup, which needs outbound
        // internet; when the lookup cannot be reached Laravel lets the
        // password through.
        return $this->validates(
            ['password' => $password],
            ['password' => ['required', 'string', 'max:255', Password::defaults()]],
        );
    }

    /**
     * Run a validation and print every failure. True when the data is valid.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     */
    private function validates(array $data, array $rules): bool
    {
        $validator = Validator::make($data, $rules);

        if (! $validator->fails()) {
            return true;
        }

        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }

        return false;
    }

    private function defaultName(string $email): string
    {
        $local = Str::before($email, '@');
        $name = Str::of($local)->replace(['.', '_', '-', '+'], ' ')->squish()->title()->toString();

        return $name !== '' ? $name : $email;
    }

    /**
     * Remove every session of the account. Returns how many were removed, or
     * null when the session store cannot be searched by account.
     */
    private function forgetSessions(User $user): ?int
    {
        return match ((string) config('session.driver')) {
            'database' => $this->databaseSessions($user)?->delete(),
            'file' => $this->fileSessions($user, delete: true),
            'array' => 0,
            default => null,
        };
    }

    private function countSessions(User $user): ?int
    {
        return match ((string) config('session.driver')) {
            'database' => $this->databaseSessions($user)?->count(),
            'file' => $this->fileSessions($user, delete: false),
            default => null,
        };
    }

    private function databaseSessions(User $user): ?Builder
    {
        $connection = config('session.connection');
        $table = (string) config('session.table', 'sessions');

        if (! Schema::connection($connection)->hasTable($table)) {
            return null;
        }

        return DB::connection($connection)->table($table)->where('user_id', $user->getAuthIdentifier());
    }

    /**
     * Count (and optionally delete) the session files that belong to the
     * account. A session file holds the whole session; the signed-in user is
     * stored under the guard's own key.
     */
    private function fileSessions(User $user, bool $delete): ?int
    {
        $directory = (string) config('session.files');

        if ($directory === '' || ! is_dir($directory)) {
            return 0;
        }

        $guard = Auth::guard((string) config('fortify.guard', 'web'));

        if (! method_exists($guard, 'getName')) {
            return null;
        }

        $key = $guard->getName();
        $json = config('session.serialization', 'php') === 'json';
        $encrypted = (bool) config('session.encrypt', false);
        $found = 0;

        foreach (scandir($directory) ?: [] as $entry) {
            $path = $directory.DIRECTORY_SEPARATOR.$entry;

            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.') || ! is_file($path)) {
                continue;
            }

            $raw = @file_get_contents($path);

            if (! is_string($raw) || $raw === '') {
                continue;
            }

            if ($encrypted) {
                try {
                    $raw = Crypt::decrypt($raw);
                } catch (DecryptException) {
                    continue;
                }
            }

            $data = $json
                ? json_decode((string) $raw, true)
                : @unserialize((string) $raw, ['allowed_classes' => false]);

            if (! is_array($data) || ! array_key_exists($key, $data)) {
                continue;
            }

            if ((string) $data[$key] !== (string) $user->getAuthIdentifier()) {
                continue;
            }

            if (! $delete || @unlink($path)) {
                $found++;
            }
        }

        return $found;
    }
}
