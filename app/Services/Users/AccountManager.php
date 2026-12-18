<?php

namespace App\Services\Users;

use App\Exceptions\Users\AccountActionRefused;
use App\Jobs\DeleteUserAccount;
use App\Models\AccountLink;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * What an admin may change on an account, for Settings > Users and
 * tidebox:user alike: the role, the personal quota, disabling and
 * enabling, and the deletion of a disabled account.
 *
 * The one rule both share: the installation always keeps an active
 * (not disabled) admin. Changes that could break it lock the admin rows
 * first (in id order, then the account's own row), so two of them at
 * once cannot demote or disable the last two admins together.
 */
final class AccountManager
{
    /** Bytes in the GB of a quota (the GiB of Settings > Storage). */
    public const GIB = 1024 ** 3;

    /** The largest personal quota accepted, in GB (1 PiB). */
    public const MAX_QUOTA_GB = 1024 ** 2;

    public function __construct(private readonly UserSessions $sessions) {}

    /**
     * Whether an admin other than $user is active: the condition to demote,
     * disable or delete $user when it is an admin.
     */
    public function otherActiveAdminExists(User $user): bool
    {
        return User::query()
            ->whereKeyNot($user->getKey())
            ->where('is_admin', true)
            ->whereNull('disabled_at')
            ->whereNull('deleting_at')
            ->exists();
    }

    /**
     * Make the account an admin or a member. Returns whether the role
     * changed. A demoted account's open invites are revoked (an admin
     * invite must come from an active admin).
     *
     * @throws AccountActionRefused
     */
    public function setRole(User $user, bool $admin, ?User $actor = null): bool
    {
        $changed = DB::transaction(function () use ($user, $admin): bool {
            if (! $admin) {
                $this->lockAdmins();
            }

            $fresh = $this->lockAccount($user);

            if ((bool) $fresh->is_admin === $admin) {
                return false;
            }

            if ($fresh->isBeingDeleted()) {
                throw AccountActionRefused::beingDeleted();
            }

            if (! $admin && ! $this->otherActiveAdminExists($fresh)) {
                throw AccountActionRefused::lastAdmin();
            }

            $fresh->forceFill(['is_admin' => $admin])->save();
            $user->setRawAttributes($fresh->getAttributes(), true);

            if (! $admin) {
                $this->revokeInvitesBy($fresh);
            }

            return true;
        });

        if ($changed) {
            Log::info($admin ? 'Account made an admin.' : 'Account made a member.', $this->context($user, $actor));
        }

        return $changed;
    }

    /**
     * Set the personal quota in bytes, or remove it (null or 0).
     *
     * @throws AccountActionRefused
     */
    public function setQuota(User $user, ?int $bytes, ?User $actor = null): void
    {
        $bytes = $bytes !== null && $bytes > 0 ? $bytes : null;

        DB::transaction(function () use ($user, $bytes): void {
            $fresh = $this->lockAccount($user);

            if ($fresh->isBeingDeleted()) {
                throw AccountActionRefused::beingDeleted();
            }

            $fresh->forceFill(['storage_quota' => $bytes])->save();
            $user->setRawAttributes($fresh->getAttributes(), true);
        });

        Log::info('Personal storage quota changed.', [...$this->context($user, $actor), 'bytes' => $bytes]);
    }

    /**
     * A quota typed in GB as bytes: null for "no quota" (null, empty or 0),
     * false when the value is not usable (negative, too large, or so small
     * that it rounds to nothing).
     */
    public static function quotaFromGb(mixed $gb): int|false|null
    {
        if ($gb === null || $gb === '') {
            return null;
        }

        if (! is_numeric($gb)) {
            return false;
        }

        $value = (float) $gb;

        if ($value < 0 || $value > self::MAX_QUOTA_GB) {
            return false;
        }

        if ($value == 0) {
            return null;
        }

        $bytes = (int) round($value * self::GIB);

        // A positive value that rounds to nothing would silently mean "no quota".
        return $bytes > 0 ? $bytes : false;
    }

    /**
     * Disable the account: it cannot sign in, and every session is
     * removed (the ones a store cannot list are signed out on their next
     * request). Device tokens and app passwords are kept but refused while
     * the account is disabled. Its open password reset links and the open
     * invites it made are revoked. Idempotent.
     *
     * @throws AccountActionRefused
     */
    public function disable(User $user, User $actor): void
    {
        if ((int) $user->getKey() === (int) $actor->getKey()) {
            throw AccountActionRefused::self();
        }

        $changed = DB::transaction(function () use ($user): bool {
            $this->lockAdmins();
            $fresh = $this->lockAccount($user);

            if ($fresh->isDisabled()) {
                return false;
            }

            if ($fresh->isAdmin() && ! $this->otherActiveAdminExists($fresh)) {
                throw AccountActionRefused::lastAdmin();
            }

            $fresh->forceFill(['disabled_at' => now()])->save();
            $user->setRawAttributes($fresh->getAttributes(), true);

            // Links that would act for the account or let it back in.
            $this->revokeInvitesBy($fresh);
            AccountLink::query()
                ->where('kind', AccountLink::PASSWORD_RESET)
                ->where('user_id', $fresh->getKey())
                ->whereNull('used_at')
                ->delete();

            return true;
        });

        $removed = $this->sessions->forget($user);

        if ($changed) {
            Log::info('Account disabled.', [...$this->context($user, $actor), 'sessions_removed' => $removed]);
        }
    }

    /**
     * Enable a disabled account again. Idempotent.
     *
     * @throws AccountActionRefused
     */
    public function enable(User $user, ?User $actor = null): void
    {
        $changed = DB::transaction(function () use ($user): bool {
            $fresh = $this->lockAccount($user);

            if ($fresh->isBeingDeleted()) {
                throw AccountActionRefused::beingDeleted();
            }

            if (! $fresh->isDisabled()) {
                return false;
            }

            $fresh->forceFill(['disabled_at' => null])->save();
            $user->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });

        if ($changed) {
            Log::info('Account enabled.', $this->context($user, $actor));
        }
    }

    /**
     * Delete a disabled account with everything it stores. The work is
     * queued (DeleteUserAccount) once, when the deletion is first asked
     * for; until it is done the account shows as being deleted. A run that
     * fails puts the account back to "disabled", so asking again queues a
     * new one.
     *
     * @throws AccountActionRefused
     */
    public function delete(User $user, User $actor): void
    {
        if ((int) $user->getKey() === (int) $actor->getKey()) {
            throw AccountActionRefused::self();
        }

        $started = DB::transaction(function () use ($user): bool {
            $fresh = $this->lockAccount($user);

            // Two steps on purpose: disabling is undone with one click,
            // deleting is not.
            if (! $fresh->isDisabled()) {
                throw AccountActionRefused::notDisabled();
            }

            $first = ! $fresh->isBeingDeleted();

            if ($first) {
                $fresh->forceFill(['deleting_at' => now()])->save();
            }

            $user->setRawAttributes($fresh->getAttributes(), true);

            return $first;
        });

        if (! $started) {
            return;
        }

        Log::info('Account deletion requested.', $this->context($user, $actor));

        DeleteUserAccount::dispatch((int) $user->getKey());
    }

    /** The account's row, locked until the transaction ends. */
    private function lockAccount(User $user): User
    {
        /** @var User $fresh */
        $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

        return $fresh;
    }

    /**
     * Lock every admin row, in id order, until the transaction ends. Taken
     * before the account's own row, so concurrent changes always lock in
     * the same order.
     */
    private function lockAdmins(): void
    {
        User::query()->where('is_admin', true)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /** Revoke the invites the account made that nobody used yet. */
    private function revokeInvitesBy(User $user): void
    {
        AccountLink::query()->openInvites()->where('created_by', $user->getKey())->delete();
    }

    /**
     * Ids only: the logs carry no address.
     *
     * @return array{user: int, by: int|null}
     */
    private function context(User $user, ?User $actor): array
    {
        return [
            'user' => (int) $user->getKey(),
            'by' => $actor === null ? null : (int) $actor->getKey(),
        ];
    }
}
