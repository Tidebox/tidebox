<?php

namespace App\Services\Users;

use App\Exceptions\Users\AccountActionRefused;
use App\Models\AccountLink;
use App\Models\AppPassword;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Invite links and password reset links (App\Models\AccountLink): made by
 * an admin, or by "Forgot password?", handed out by hand or by e-mail, used
 * once by the person they are for.
 *
 * Every use locks the link's row, so one link can never create two
 * accounts or set two passwords. A used, expired or unknown token is the
 * same null for the caller: the page says the same thing for all three.
 */
final class AccountLinks
{
    public function __construct(private readonly UserSessions $sessions) {}

    /**
     * Create an invite.
     *
     * @param  array{email?: string|null, name?: string|null, is_admin?: bool, storage_quota?: int|null}  $data
     * @return array{0: AccountLink, 1: string} the link and its token, which
     *                                          cannot be recovered afterwards
     */
    public function invite(User $by, array $data): array
    {
        $token = AccountLink::generateToken();
        $email = isset($data['email']) && trim((string) $data['email']) !== '' ? Str::lower(trim((string) $data['email'])) : null;
        $name = isset($data['name']) && trim((string) $data['name']) !== '' ? trim((string) $data['name']) : null;

        $link = new AccountLink;
        $link->forceFill([
            'kind' => AccountLink::INVITE,
            'token_hash' => AccountLink::hashToken($token),
            'created_by' => (int) $by->getKey(),
            'email' => $email,
            'name' => $name,
            'is_admin' => (bool) ($data['is_admin'] ?? false),
            'storage_quota' => ($data['storage_quota'] ?? null) ?: null,
            'expires_at' => now()->addDays(AccountLink::INVITE_DAYS),
        ])->save();

        Log::info('Invite created.', ['invite' => $link->id, 'by' => (int) $by->getKey(), 'admin' => $link->is_admin]);

        return [$link, $token];
    }

    /**
     * Give an unused invite a new token and a new validity: the old link
     * stops working. Null when the invite was used meanwhile.
     */
    public function renew(AccountLink $invite): ?string
    {
        $token = AccountLink::generateToken();

        $updated = AccountLink::query()
            ->whereKey($invite->getKey())
            ->where('kind', AccountLink::INVITE)
            ->whereNull('used_at')
            ->update([
                'token_hash' => AccountLink::hashToken($token),
                'expires_at' => now()->addDays(AccountLink::INVITE_DAYS),
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            return null;
        }

        $invite->refresh();

        return $token;
    }

    /** Revoke an unused invite: the link stops working at once. */
    public function revoke(AccountLink $invite): void
    {
        AccountLink::query()
            ->whereKey($invite->getKey())
            ->where('kind', AccountLink::INVITE)
            ->whereNull('used_at')
            ->delete();
    }

    /**
     * A new password reset link for the account. An earlier unused link of
     * the account stops working. With $signOutDevices the account's paired
     * phones are removed and its app passwords (WebDAV) deleted at once,
     * for a lost or stolen device; otherwise they keep working.
     *
     * Without $by the person asked for it with "Forgot password?": the link
     * is short-lived and replaces nothing yet. Once it was sent, call
     * replaceRequested().
     *
     * @return array{0: AccountLink, 1: string}
     *
     * @throws AccountActionRefused
     */
    public function passwordReset(User $user, ?User $by, bool $signOutDevices = false): array
    {
        if ($user->isBeingDeleted()) {
            throw AccountActionRefused::beingDeleted();
        }

        if ($user->isDisabled()) {
            throw AccountActionRefused::disabled();
        }

        $token = AccountLink::generateToken();

        $link = DB::transaction(function () use ($user, $by, $token): AccountLink {
            if ($by !== null) {
                self::forgetResets($user);
            }

            $link = new AccountLink;
            $link->forceFill([
                'kind' => AccountLink::PASSWORD_RESET,
                'token_hash' => AccountLink::hashToken($token),
                'user_id' => (int) $user->getKey(),
                'created_by' => $by?->getKey(),
                'expires_at' => $by === null ? now()->addMinutes(AccountLink::REQUESTED_RESET_MINUTES) : now()->addHours(AccountLink::RESET_HOURS),
            ])->save();

            return $link;
        });

        $devices = $signOutDevices ? $this->signOutDevices($user) : 0;

        Log::info('Password reset link created.', [
            'user' => (int) $user->getKey(),
            'by' => $by?->getKey(),
            'devices_removed' => $devices,
        ]);

        return [$link, $token];
    }

    /**
     * The link somebody asked for was sent: earlier ones asked for the same
     * way stop working. An admin's link stays, so nobody can void it by
     * typing the address.
     */
    public function replaceRequested(AccountLink $sent): void
    {
        AccountLink::query()
            ->where('kind', AccountLink::PASSWORD_RESET)
            ->where('user_id', $sent->user_id)
            ->whereNull('created_by')
            ->whereNull('used_at')
            ->whereKeyNot($sent->getKey())
            ->delete();
    }

    /**
     * Void every unused reset link of the account, whoever made it. The
     * User model calls it when the password or the address changes: a link
     * made before must not undo that.
     */
    public static function forgetResets(User $user): void
    {
        AccountLink::query()
            ->where('kind', AccountLink::PASSWORD_RESET)
            ->where('user_id', $user->getKey())
            ->whereNull('used_at')
            ->delete();
    }

    /**
     * Remove every paired phone of the account (Device::revoke(), which
     * also deletes the app password made with it) and delete its other app
     * passwords. Returns how many phones were removed.
     */
    private function signOutDevices(User $user): int
    {
        $removed = 0;

        Device::query()
            ->where('user_id', $user->getKey())
            ->active()
            ->orderBy('id')
            ->each(function (Device $device) use (&$removed): void {
                $device->revoke();
                $removed++;
            });

        AppPassword::query()->where('user_id', $user->getKey())->delete();

        return $removed;
    }

    /** The address of a link, for the admin to copy. */
    public function url(AccountLink $link, string $token): string
    {
        return $link->kind === AccountLink::INVITE
            ? route('invitation.show', ['token' => $token])
            : route('password-link.show', ['token' => $token]);
    }

    /**
     * The address of a link nobody signed in asked for: on APP_URL, never
     * on the host name the request came with, which the asker chooses.
     */
    public function mailUrl(AccountLink $link, string $token): string
    {
        $path = $link->kind === AccountLink::INVITE
            ? route('invitation.show', ['token' => $token], false)
            : route('password-link.show', ['token' => $token], false);

        return rtrim((string) config('app.url'), '/').$path;
    }

    /** The invite behind a token while it can be used, else null. */
    public function usableInvite(?string $token): ?AccountLink
    {
        $link = AccountLink::findByToken(AccountLink::INVITE, $token);

        return $link !== null && $link->isUsable() ? $link : null;
    }

    /**
     * The account a password reset token is for while the link can be
     * used (and the account can sign in), else null.
     */
    public function usableReset(?string $token): ?User
    {
        $link = AccountLink::findByToken(AccountLink::PASSWORD_RESET, $token);

        if ($link === null || ! $link->isUsable()) {
            return null;
        }

        $user = $link->user;

        return $user !== null && ! $user->isDisabled() && ! $user->isBeingDeleted() ? $user : null;
    }

    /**
     * Create the account an invite is for. The e-mail of the invite wins
     * over the typed one. Null when the invite cannot be used (any more).
     *
     * @param  array{name: string, email: string, password: string}  $data  validated
     *
     * @throws AccountActionRefused when another account has the address
     */
    public function acceptInvite(string $token, array $data): ?User
    {
        $user = DB::transaction(function () use ($token, $data): ?User {
            $invite = AccountLink::query()
                ->where('kind', AccountLink::INVITE)
                ->where('token_hash', AccountLink::hashToken($token))
                ->lockForUpdate()
                ->first();

            if ($invite === null || ! $invite->isUsable()) {
                return null;
            }

            // An admin invite carries its maker's rights: it is worth
            // nothing once that account is no longer an active admin
            // (demoting or disabling it also revokes its open invites).
            if ($invite->is_admin && ! $this->madeByActiveAdmin($invite)) {
                return null;
            }

            $email = $invite->email ?? Str::lower(trim($data['email']));

            // Addresses are unique ignoring case (the users_email_lower_unique
            // index backs this up for a request that slips in between).
            if (User::query()->whereRaw('lower(email) = ?', [Str::lower($email)])->exists()) {
                throw AccountActionRefused::emailTaken();
            }

            $user = new User;
            $user->forceFill([
                'name' => $data['name'],
                'email' => $email,
                // Hashed by the model cast.
                'password' => $data['password'],
                // An admin let the person in: the address counts as verified.
                'email_verified_at' => now(),
                'is_admin' => $invite->is_admin,
                'storage_quota' => $invite->storage_quota ?: null,
            ])->save();

            $invite->forceFill(['used_at' => now(), 'user_id' => (int) $user->getKey()])->save();

            return $user;
        });

        if ($user !== null) {
            Log::info('Invite accepted.', ['user' => (int) $user->getKey(), 'admin' => $user->isAdmin()]);
        }

        return $user;
    }

    /**
     * Set a new password with a reset link and sign the account out of
     * every browser. Paired phones and app passwords keep working (the
     * person forgot a password; nothing says a device was lost). Null when
     * the link cannot be used (any more).
     */
    public function resetPassword(string $token, string $password): ?User
    {
        $user = DB::transaction(function () use ($token, $password): ?User {
            $link = AccountLink::query()
                ->where('kind', AccountLink::PASSWORD_RESET)
                ->where('token_hash', AccountLink::hashToken($token))
                ->lockForUpdate()
                ->first();

            if ($link === null || ! $link->isUsable()) {
                return null;
            }

            $user = User::query()->whereKey($link->user_id)->lockForUpdate()->first();

            if ($user === null || $user->isDisabled() || $user->isBeingDeleted()) {
                return null;
            }

            // Before the password: saving that voids the links not used yet.
            $link->forceFill(['used_at' => now()])->save();

            $user->forceFill([
                'password' => $password,
                // A new token makes every "remember me" cookie worthless.
                'remember_token' => Str::random(60),
            ])->save();

            return $user;
        });

        if ($user !== null) {
            $removed = $this->sessions->forget($user);
            Log::info('Password set with a reset link.', ['user' => (int) $user->getKey(), 'sessions_removed' => $removed]);
        }

        return $user;
    }

    /** Whether the account that made the invite is still an active admin. */
    private function madeByActiveAdmin(AccountLink $invite): bool
    {
        if ($invite->created_by === null) {
            return false;
        }

        $creator = User::query()->find($invite->created_by);

        return $creator !== null && $creator->isAdmin() && ! $creator->isDisabled() && ! $creator->isBeingDeleted();
    }

    /**
     * Delete links that expired or were used more than
     * AccountLink::RETENTION_DAYS days ago. Returns how many.
     */
    public function prune(?int $days = null): int
    {
        $cutoff = now()->subDays(max(0, $days ?? AccountLink::RETENTION_DAYS));

        return AccountLink::query()
            ->where(fn ($query) => $query
                ->where('expires_at', '<', $cutoff)
                ->orWhere('used_at', '<', $cutoff))
            ->delete();
    }
}
