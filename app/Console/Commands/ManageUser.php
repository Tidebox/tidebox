<?php

namespace App\Console\Commands;

use App\Exceptions\Users\AccountActionRefused;
use App\Models\User;
use App\Services\Users\AccountManager;
use App\Services\Users\UserSessions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Throwable;

/**
 * The way to create and recover accounts from the shell.
 *
 * The web interface offers no registration and no "forgot password" by
 * e-mail (admins invite people and make password reset links under
 * Settings > Users), so recovering an account is done here, by whoever
 * has shell access to the server.
 *
 *   php artisan tidebox:user me@example.com --name="Me"
 *       creates the account (asks for the password twice, hidden); the
 *       first account of the installation is an admin
 *   php artisan tidebox:user me@example.com
 *       shows the state of the account
 *   php artisan tidebox:user me@example.com --reset-password
 *       sets a new password and signs the account out everywhere
 *   php artisan tidebox:user me@example.com --disable-2fa
 *       removes two-factor authentication and every passkey
 *   php artisan tidebox:user me@example.com --admin | --no-admin
 *       makes the account an admin or a member (never leaves no active
 *       admin; the same rule as Settings > Users, AccountManager)
 *   php artisan tidebox:user me@example.com --quota=50 | --quota=none
 *       sets or clears the account's personal storage quota, in GB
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
        {--admin : Make the account an admin of the installation}
        {--no-admin : Make the account a member (another admin must remain)}
        {--quota= : Personal storage quota in GB (0 or "none" removes it)}
        {--force : Allow creating the account although another account already exists}';

    protected $description = 'Create an account, show its state, reset its password, remove its two-factor authentication, set its role or storage quota';

    /** Bytes in the GB of --quota (the GiB of Settings > Storage). */
    private const GIB = 1024 ** 3;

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

        if ($this->option('admin') && $this->option('no-admin')) {
            $this->error('Use either --admin or --no-admin, not both.');

            return self::INVALID;
        }

        $quota = $this->quotaOption();

        if ($quota === false) {
            return self::INVALID;
        }

        $user = $this->findUser($email);

        return $user === null
            ? $this->createUser($email, $name, $quota)
            : $this->updateUser($user, $name, $quota);
    }

    /**
     * --quota in bytes: null when not given, 0 to remove the quota, false
     * after printing why the value is not usable.
     */
    private function quotaOption(): int|false|null
    {
        $raw = $this->option('quota');

        if ($raw === null) {
            return null;
        }

        $raw = Str::lower(trim((string) $raw));

        if ($raw === 'none') {
            return 0;
        }

        if (! is_numeric($raw) || (float) $raw < 0 || (float) $raw > 1024 ** 2) {
            $this->error('--quota must be a number of GB (for example 50 or 0.5), or 0 / none to remove it.');

            return false;
        }

        $bytes = (int) round((float) $raw * self::GIB);

        // A positive value that rounds to nothing would silently mean "no quota".
        if ($bytes === 0 && (float) $raw > 0) {
            $this->error('--quota is too small: use 0 or none to remove the quota.');

            return false;
        }

        return $bytes;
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

    private function createUser(string $email, ?string $name, ?int $quota): int
    {
        $existing = User::query()->orderBy('id')->pluck('email');

        // The first account runs the installation: it cannot be a member.
        if ($existing->isEmpty() && $this->option('no-admin')) {
            $this->error('The first account of the installation is always an admin: run the command without --no-admin.');

            return self::INVALID;
        }

        if ($existing->isNotEmpty() && ! $this->option('force')) {
            $this->error("No account has the address {$email}, and this installation already has an account:");

            foreach ($existing->take(10) as $address) {
                $this->line("  - {$address}");
            }

            if ($existing->count() > 10) {
                $this->line('  - ... and '.($existing->count() - 10).' more');
            }

            $this->line('');
            $this->line('If the address above is the one you wanted, run the command again with it.');
            $this->line('To really create another account (a member, unless --admin), add --force.');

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
            'is_admin' => $existing->isEmpty() || (bool) $this->option('admin'),
            'storage_quota' => $quota ?: null,
        ])->save();

        $this->info("Account created: {$user->name} <{$user->email}>"
            .($user->is_admin ? ', admin.' : ', member.'));

        if ($quota) {
            $this->line('Storage quota: '.Number::fileSize($quota, 1).'.');
        }
        $this->line('Sign in at '.rtrim((string) config('app.url'), '/').'/login');

        if ($this->option('disable-2fa')) {
            $this->line('A new account has no two-factor authentication and no passkey: nothing to remove.');
        }

        return self::SUCCESS;
    }

    private function updateUser(User $user, ?string $name, ?int $quota): int
    {
        $resetPassword = (bool) $this->option('reset-password');
        $disableTwoFactor = (bool) $this->option('disable-2fa');
        $rename = $name !== null && $name !== $user->name;
        $role = match (true) {
            (bool) $this->option('admin') => true,
            (bool) $this->option('no-admin') => false,
            default => null,
        };

        if (! $resetPassword && ! $disableTwoFactor && ! $rename && $role === null && $quota === null) {
            $this->showStatus($user);

            return self::SUCCESS;
        }

        // The installation always keeps an active admin: checked before
        // anything is changed (and again under the lock, AccountManager).
        if ($role === false && $user->is_admin && ! $this->accounts()->otherActiveAdminExists($user)) {
            $this->error("{$user->email} is the only active admin: make another account an admin first (--admin).");

            return self::FAILURE;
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

        // Name, quota and role in one transaction, before the password and
        // two-factor changes: a refused role change (the last admin, seen
        // under the lock) leaves the account exactly as it was.
        $wasAdmin = (bool) $user->is_admin;

        try {
            DB::transaction(function () use ($user, $rename, $name, $quota, $role): void {
                // The shared rule: two runs (or a run and the web page) at
                // once cannot demote the last two admins.
                if ($role !== null) {
                    $this->accounts()->setRole($user, $role);
                }

                $changes = array_filter([
                    'name' => $rename ? $name : null,
                    'storage_quota' => $quota,
                ], fn ($value) => $value !== null);

                if ($changes !== []) {
                    if (array_key_exists('storage_quota', $changes)) {
                        $changes['storage_quota'] = $changes['storage_quota'] ?: null;
                    }

                    $user->forceFill($changes)->save();
                }
            });
        } catch (AccountActionRefused $e) {
            $this->error($e->reason === AccountActionRefused::LAST_ADMIN
                ? "{$user->email} is the only active admin: make another account an admin first (--admin)."
                : $e->getMessage());

            return self::FAILURE;
        }

        if ($rename) {
            $this->info("Name changed to {$user->name}.");
        }

        if ($quota !== null) {
            $this->info($quota
                ? "Storage quota of {$user->email}: ".Number::fileSize($quota, 1).'.'
                : "{$user->email} has no personal storage quota any more.");
        }

        if ($role !== null) {
            $this->info(match (true) {
                $role === $wasAdmin => $role ? "{$user->email} is already an admin." : "{$user->email} is already a member.",
                $role => "{$user->email} is now an admin.",
                default => "{$user->email} is now a member.",
            });
        }

        if ($password !== null) {
            $this->resetPassword($user, $password);
        }

        if ($disableTwoFactor) {
            $this->disableTwoFactor($user);
        }

        return self::SUCCESS;
    }

    private function accounts(): AccountManager
    {
        return app(AccountManager::class);
    }

    private function sessions(): UserSessions
    {
        return app(UserSessions::class);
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

        $sessions = $this->sessions()->forget($user);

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
            ['Role', $user->is_admin ? 'admin' : 'member'],
            ['Status', match (true) {
                $user->isBeingDeleted() => 'being deleted',
                $user->isDisabled() => 'disabled since '.$user->disabled_at?->toDateTimeString(),
                default => 'active',
            }],
            ['Storage quota', $user->storage_quota ? Number::fileSize((int) $user->storage_quota, 1) : 'none'],
            ['Two-factor', $twoFactor],
            ['Passkeys', Schema::hasTable('passkeys') ? (string) $user->passkeys()->count() : '0'],
        ];

        $sessions = $this->sessions()->count($user);

        if ($sessions !== null) {
            $rows[] = ['Signed-in browsers', (string) $sessions];
        }

        $this->table(['Account', ''], $rows);
        $this->line('Nothing was changed. Options: --name=..., --reset-password, --disable-2fa, --admin, --no-admin, --quota=<GB|none>.');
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
}
