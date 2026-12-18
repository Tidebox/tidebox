<?php

namespace App\Services\Sharing;

use App\Models\File;
use App\Models\FileGrant;
use App\Models\User;
use App\Services\UploadSessionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * People sharing: the owner gives other accounts of the server access to a
 * file or folder ("view" or "edit"), changes or removes it; a grantee can
 * take an item off their own list. No e-mail is sent: a new share simply
 * shows up under "Shared with me".
 */
class FileGrants
{
    /** Most accounts the people picker returns per search. */
    public const SEARCH_MAX = 20;

    /**
     * The people an item is shared with, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(File $file): array
    {
        return FileGrant::query()
            ->where('file_id', $file->getKey())
            ->where('owner_id', $file->user_id)
            ->with('grantee:id,name,email,disabled_at,deleting_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (FileGrant $grant): array => $this->row($grant))
            ->values()
            ->all();
    }

    /**
     * Active accounts of the server, other than $owner, whose name or
     * e-mail contains $q (any case), by name.
     *
     * @return list<array{id: int, name: string, email: string}>
     */
    public function candidates(User $owner, string $q): array
    {
        $q = mb_strtolower(trim($q), 'UTF-8');
        $pattern = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return User::query()
            ->whereKeyNot($owner->getKey())
            ->whereNull('disabled_at')
            ->whereNull('deleting_at')
            ->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereRaw("lower(name) like ? escape '!'", [$pattern])
                ->orWhereRaw("lower(email) like ? escape '!'", [$pattern])))
            ->orderByRaw('lower(name)')
            ->orderBy('id')
            ->limit(self::SEARCH_MAX)
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user): array => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => (string) $user->email,
            ])
            ->values()
            ->all();
    }

    /**
     * Share $file with an account, or change the permission it already
     * has. Only the owner's live items, only active accounts.
     *
     * @throws ValidationException
     */
    public function grant(User $owner, File $file, int $granteeId, string $permission): FileGrant
    {
        if ($file->is_trashed) {
            throw ValidationException::withMessages(['file' => __('grants.file_trashed')]);
        }

        if (! in_array($permission, FileGrant::PERMISSIONS, true)) {
            throw ValidationException::withMessages(['permission' => __('grants.permission')]);
        }

        $grantee = User::query()
            ->whereKey($granteeId)
            ->whereNull('disabled_at')
            ->whereNull('deleting_at')
            ->first();

        if ($grantee === null || (int) $grantee->id === (int) $owner->id) {
            throw ValidationException::withMessages(['user_id' => __('grants.user_invalid')]);
        }

        $grant = FileGrant::query()->updateOrCreate(
            ['file_id' => $file->getKey(), 'grantee_id' => $grantee->id],
            ['owner_id' => $owner->id, 'permission' => $permission, 'created_by' => $owner->id],
        );

        app(FileAccess::class)->forget();

        return $grant->load('grantee:id,name,email,disabled_at,deleting_at');
    }

    /** @throws ValidationException */
    public function update(FileGrant $grant, string $permission): FileGrant
    {
        if (! in_array($permission, FileGrant::PERMISSIONS, true)) {
            throw ValidationException::withMessages(['permission' => __('grants.permission')]);
        }

        $grant->update(['permission' => $permission]);
        app(FileAccess::class)->forget();
        $this->releaseUploads($grant);

        return $grant->load('grantee:id,name,email,disabled_at,deleting_at');
    }

    /** Remove one person's access (the owner), or leave a share (the grantee). */
    public function revoke(FileGrant $grant): void
    {
        $grant->delete();
        app(FileAccess::class)->forget();
        $this->releaseUploads($grant);
    }

    /**
     * After a share was narrowed or removed: the uploads the grantee still
     * had open into the owner's folders that they can no longer write to
     * are given up, and so is what they reserved on the owner's space.
     */
    private function releaseUploads(FileGrant $grant): void
    {
        app(UploadSessionService::class)->releaseRecipientUploads((int) $grant->owner_id, (int) $grant->grantee_id);
    }

    /**
     * The items shared with $user that they can open now (the owner is
     * active, nothing on the way is in the trash), newest share first,
     * each with `can`, `owner_name` and `grant` set for FileData.
     *
     * @return Collection<int, File>
     */
    public function sharedWith(User $user, int $max): Collection
    {
        $grants = FileGrant::query()
            ->where('grantee_id', $user->id)
            ->whereHas('owner', fn (Builder $owner) => $owner->whereNull('disabled_at')->whereNull('deleting_at'))
            ->with('file')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($max)
            ->get()
            ->filter(fn (FileGrant $grant) => $grant->file !== null
                && (int) $grant->file->user_id === (int) $grant->owner_id
                && ! $grant->file->is_trashed);

        $files = app(FileAccess::class)->annotate($user, $grants->map(fn (FileGrant $grant) => $grant->file)->values());
        $byFile = $grants->keyBy(fn (FileGrant $grant) => strtolower((string) $grant->file_id));

        return $files->each(function (File $file) use ($byFile): void {
            $grant = $byFile->get(strtolower((string) $file->id));

            $file->setAttribute('grant', [
                'id' => (string) $grant->id,
                'permission' => $grant->permission,
                'created_at' => $grant->created_at?->toISOString(),
            ]);
        });
    }

    /**
     * The items the owner shared with people, newest share first, each
     * with its people: for the Sharing page.
     *
     * @return list<array{file: array<string, mixed>, grants: list<array<string, mixed>>}>
     */
    public function ownedBy(int $ownerId, int $max): array
    {
        $grants = FileGrant::query()
            ->where('owner_id', $ownerId)
            ->whereHas('file', fn (Builder $file) => $file->where('user_id', $ownerId))
            ->with([
                'file:id,user_id,parent_id,name,type,mime_type,is_trashed',
                'grantee:id,name,email,disabled_at,deleting_at',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($max)
            ->get();

        $items = [];

        foreach ($grants as $grant) {
            $key = strtolower((string) $grant->file_id);

            $items[$key] ??= [
                'file' => [
                    'id' => (string) $grant->file->id,
                    'parent_id' => $grant->file->parent_id,
                    'name' => (string) $grant->file->name,
                    'type' => $grant->file->type,
                    'mime_type' => $grant->file->mime_type,
                    'is_trashed' => (bool) $grant->file->is_trashed,
                ],
                'grants' => [],
            ];

            $items[$key]['grants'][] = $this->row($grant);
        }

        return array_values($items);
    }

    /**
     * One grant as the share dialog shows it.
     *
     * @return array<string, mixed>
     */
    public function row(FileGrant $grant): array
    {
        $grantee = $grant->grantee;

        return [
            'id' => (string) $grant->id,
            'permission' => $grant->permission,
            'created_at' => $grant->created_at?->toISOString(),
            'user' => [
                'id' => (int) $grant->grantee_id,
                'name' => (string) ($grantee->name ?? ''),
                'email' => (string) ($grantee->email ?? ''),
                // A disabled account keeps its grant but reaches nothing.
                'active' => $grantee !== null && ! $grantee->isDisabled() && ! $grantee->isBeingDeleted(),
            ],
        ];
    }
}
