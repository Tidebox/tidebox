<?php

namespace App\Services\Users;

use App\Models\AccountLink;
use App\Models\File;
use App\Models\User;
use App\Support\QuotaGuard;
use Illuminate\Support\Str;

/**
 * What Settings > Users lists: every account with its role, state and
 * space used, the invites nobody used yet, and the server allocation
 * every account shares.
 */
final class UserDirectory
{
    /**
     * @return array{
     *     accounts: list<array<string, mixed>>,
     *     invites: list<array<string, mixed>>,
     *     summary: array{accounts: int, active: int, used: int, allocation: int}
     * }
     */
    public function overview(User $viewer): array
    {
        $accounts = User::query()
            ->orderByDesc('is_admin')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (User $user): array => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'initial' => Str::upper(Str::substr(trim((string) $user->name) ?: (string) $user->email, 0, 1)),
                'is_admin' => $user->isAdmin(),
                'is_self' => (int) $user->id === (int) $viewer->id,
                'status' => match (true) {
                    $user->isBeingDeleted() => 'deleting',
                    $user->isDisabled() => 'disabled',
                    default => 'active',
                },
                // The cached figure every page shows (File::storageUsed).
                'used' => File::storageUsed((int) $user->id),
                'quota' => $user->storage_quota ? (int) $user->storage_quota : null,
                'created_at' => $user->created_at?->toIso8601String(),
                'disabled_at' => $user->disabled_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $invites = AccountLink::query()
            ->openInvites()
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (AccountLink $invite): array => [
                'id' => $invite->id,
                'email' => $invite->email,
                'name' => $invite->name,
                'is_admin' => $invite->is_admin,
                'quota' => $invite->storage_quota ?: null,
                'expires_at' => $invite->expires_at->toIso8601String(),
                'expired' => $invite->isExpired(),
                'created_at' => $invite->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'accounts' => $accounts,
            'invites' => $invites,
            'summary' => [
                'accounts' => count($accounts),
                'active' => count(array_filter($accounts, fn (array $account): bool => $account['status'] === 'active')),
                'used' => File::totalStorageUsed(),
                'allocation' => QuotaGuard::allocation(),
            ],
        ];
    }

    /**
     * Ids of the accounts being deleted.
     *
     * @return list<int>
     */
    public function beingDeleted(): array
    {
        return User::query()
            ->whereNotNull('deleting_at')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }
}
