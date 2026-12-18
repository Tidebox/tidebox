<?php

namespace Database\Factories;

use App\Models\File;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;

/**
 * Names are lower-case on purpose: sqlite and PostgreSQL collate mixed-case
 * names differently, and tests must not depend on that order.
 *
 * @extends Factory<File>
 */
class FileFactory extends Factory
{
    protected $model = File::class;

    /**
     * A blob-less text file in the root of a new user.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'parent_id' => null,
            'name' => 'file-'.Str::lower(Str::random(10)).'.txt',
            'type' => 'file',
            'mime_type' => 'text/plain',
            'size' => 0,
            'disk_path' => null,
            'thumb_path' => null,
            'is_starred' => false,
            'is_trashed' => false,
            'trashed_at' => null,
        ];
    }

    public function file(): static
    {
        return $this->state(fn () => [
            'type' => 'file',
        ]);
    }

    public function folder(): static
    {
        return $this->state(fn () => [
            'name' => 'folder-'.Str::lower(Str::random(10)),
            'type' => 'folder',
            'mime_type' => null,
            'size' => null,
            'disk_path' => null,
            'thumb_path' => null,
        ]);
    }

    /** Place the item inside the given folder, owned by the folder's owner. */
    public function in(File $folder): static
    {
        return $this->state(fn () => [
            'user_id' => $folder->user_id,
            'parent_id' => $folder->id,
        ]);
    }

    public function trashed(?DateTimeInterface $at = null): static
    {
        return $this->state(fn () => [
            'is_trashed' => true,
            'trashed_at' => $at ?? now(),
        ]);
    }

    public function starred(): static
    {
        return $this->state(fn () => [
            'is_starred' => true,
        ]);
    }

    /** A PNG row. Chain withContent(FileFactory::png()) when the bytes matter. */
    public function image(): static
    {
        return $this->state(fn () => [
            'name' => 'image-'.Str::lower(Str::random(10)).'.png',
            'type' => 'file',
            'mime_type' => 'image/png',
        ]);
    }

    /**
     * Write the content as a blob on the faked cloudspace disk and point the
     * row at it. Runs after nested factories are resolved, so the blob lands
     * under the real owner's directory, and before the row is saved.
     */
    public function withContent(string $content): static
    {
        return $this->afterMaking(function (File $file) use ($content) {
            $path = static::blobPath($file->user_id);

            static::fakedDisk()->put($path, $content);

            $file->forceFill([
                'type' => 'file',
                'disk_path' => $path,
                'size' => strlen($content),
            ]);
        });
    }

    /** Store separate thumbnail bytes for the row (same rules as withContent). */
    public function withThumb(string $content): static
    {
        return $this->afterMaking(function (File $file) use ($content) {
            $path = 'cloudspace/'.$file->user_id.'/thumbs/'.Str::random(40);

            static::fakedDisk()->put($path, $content);

            $file->forceFill(['thumb_path' => $path]);
        });
    }

    /** The bytes of a valid 1x1 PNG. */
    public static function png(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );
    }

    /** The bytes of a valid 2x2 PNG, different from png(), for thumbnails. */
    public static function thumbPng(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQI12OUqzjBwMDAxMDAwMDAAAAP6AFiEFTNzQAAAABJRU5ErkJggg=='
        );
    }

    public static function blobPath(int|string|null $userId): string
    {
        return 'cloudspace/'.$userId.'/'.Str::random(40);
    }

    /**
     * The cloudspace disk, but only when it has been replaced by
     * Storage::fake(): factories must never write into real storage.
     */
    public static function fakedDisk(): Filesystem
    {
        $name = config('tidebox.disk', 'local');
        $disk = Storage::disk($name);

        $root = method_exists($disk, 'path') ? $disk->path('') : '';

        if (! str_starts_with($root, storage_path('framework/testing/disks'))) {
            throw new LogicException(
                "The [{$name}] disk is not faked; use Tests\\Concerns\\InteractsWithFiles before creating file content."
            );
        }

        return $disk;
    }
}
