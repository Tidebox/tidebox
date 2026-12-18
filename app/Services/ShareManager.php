<?php

namespace App\Services;

use App\Models\File;
use App\Models\Share;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The owner's public links: the rules, creating, editing and revoking, and
 * the shape a link is shown in. Shared by the web app (SharesController)
 * and the mobile API (Api\V1\SharesController).
 */
class ShareManager
{
    public function __construct(private UploadSessionService $uploads) {}

    /**
     * The validation rules of create and update. On update nothing is
     * required: an absent key keeps the stored value.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(bool $creating): array
    {
        return [
            'permission' => [$creating ? 'required' : 'sometimes', 'string', Rule::in(Share::PERMISSIONS)],
            'password' => ['sometimes', 'nullable', 'string', 'min:4', 'max:255'],
            'remove_password' => ['sometimes', 'boolean'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'permission.required' => __('sharing.validation.permission'),
            'permission.string' => __('sharing.validation.permission'),
            'permission.in' => __('sharing.validation.permission'),
            'password.min' => __('sharing.validation.password_min', ['min' => 4]),
            'password.max' => __('sharing.validation.password_max', ['max' => 255]),
            'expires_at.date' => __('sharing.validation.expiry_invalid'),
            'expires_at.after' => __('sharing.validation.expiry_past'),
        ];
    }

    /**
     * A new link to a live item. $data is validated with rules(true).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException file_id (trashed) or permission (upload on a file)
     */
    public function create(File $file, array $data): Share
    {
        if ($file->is_trashed) {
            throw ValidationException::withMessages(['file_id' => __('sharing.validation.file_trashed')]);
        }

        $this->ensurePermissionFits((string) $data['permission'], $file);

        $share = new Share([
            'file_id' => $file->id,
            'permission' => $data['permission'],
            'password' => filled($data['password'] ?? null) ? bcrypt((string) $data['password']) : null,
            'expires_at' => $this->expiry($data['expires_at'] ?? null),
        ]);
        $share->save();
        $share->setRelation('file', $file);

        return $share;
    }

    /**
     * Edit a link. Every field is optional: an absent key leaves the value
     * as it is. password sets a new one, $removePassword drops it, and
     * expires_at null means "never expires". A link that stops taking
     * uploads gives up what visitors were still sending (files already
     * stored stay).
     *
     * @param  array<string, mixed>  $data  validated with rules(false)
     *
     * @throws ValidationException permission (upload on a file)
     */
    public function update(Share $share, array $data, bool $removePassword = false): Share
    {
        $stopsUploads = false;

        if (array_key_exists('permission', $data)) {
            $this->ensurePermissionFits((string) $data['permission'], $share->file);
            $stopsUploads = $share->permission === 'upload' && $data['permission'] !== 'upload';
            $share->permission = $data['permission'];
        }

        if ($removePassword) {
            $share->password = null;
        } elseif (filled($data['password'] ?? null)) {
            $share->password = bcrypt((string) $data['password']);
        }

        if (array_key_exists('expires_at', $data)) {
            $share->expires_at = $this->expiry($data['expires_at']);
        }

        $share->save();

        if ($stopsUploads) {
            $this->uploads->cancelForShares([(string) $share->getKey()]);
        }

        return $share;
    }

    /**
     * Revoke a link. Unfinished uploads of visitors go first, with their
     * partial bytes; the rows would otherwise vanish with the link and
     * leave the bytes to the hourly sweep.
     */
    public function revoke(Share $share): void
    {
        $this->uploads->cancelForShares([(string) $share->getKey()]);

        $share->delete();
    }

    /**
     * Revoke several links at once.
     *
     * @param  list<string>  $ids  ids of links of the owner
     */
    public function revokeMany(array $ids): void
    {
        $this->uploads->cancelForShares($ids);

        Share::query()->whereIn('id', $ids)->delete();
    }

    /**
     * 'upload' links only make sense on folders.
     *
     * @throws ValidationException
     */
    public function ensurePermissionFits(string $permission, ?File $file): void
    {
        if ($permission === 'upload' && ($file === null || ! $file->isFolder())) {
            throw ValidationException::withMessages(['permission' => __('sharing.validation.upload_folder_only')]);
        }
    }

    /**
     * The instant the user picked, stored in UTC. A value with an offset
     * ('2030-01-01T18:00:00+02:00') is converted, not re-labelled.
     */
    public function expiry(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value)->utc();
    }

    /**
     * Counts of the owner's links: all of them, and those that open today
     * (not expired, item not in the trash).
     *
     * @return array{total: int, active: int}
     */
    public function counts(int $userId): array
    {
        return [
            'total' => Share::query()->ownedBy($userId)->count(),
            'active' => Share::query()
                ->whereHas('file', fn ($q) => $q
                    ->where('user_id', $userId)
                    ->where('is_trashed', false))
                ->active()
                ->count(),
        ];
    }

    /**
     * One link as the Sharing page, the share dialog and the API show it.
     * $date formats the dates (the web sends toISOString()).
     *
     * @param  (Closure(?DateTimeInterface): ?string)|null  $date
     * @return array<string, mixed>
     */
    public function row(Share $share, ?Closure $date = null): array
    {
        $date ??= static fn (?DateTimeInterface $value): ?string => $value === null ? null : Carbon::instance($value)->toISOString();
        $file = $share->file;

        return [
            'id' => $share->id,
            'token' => $share->token,
            'permission' => $share->permission,
            'expires_at' => $date($share->expires_at),
            'is_expired' => $share->isExpired(),
            'has_password' => $share->isPasswordProtected(),
            'access_count' => (int) $share->access_count,
            'uploads_count' => (int) $share->uploads_count,
            'url' => $share->publicUrl(),
            'created_at' => $date($share->created_at),
            'updated_at' => $date($share->updated_at),
            'file' => $file === null ? null : [
                'id' => $file->id,
                'name' => $file->name,
                'type' => $file->type,
                'mime_type' => $file->mime_type,
                'parent_id' => $file->parent_id,
                'is_trashed' => (bool) $file->is_trashed,
            ],
        ];
    }
}
