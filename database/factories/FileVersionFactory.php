<?php

namespace Database\Factories;

use App\Models\File;
use App\Models\FileVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FileVersion>
 */
class FileVersionFactory extends Factory
{
    protected $model = FileVersion::class;

    /**
     * A version row whose blob does not exist on disk.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'file_id' => File::factory(),
            'version' => 1,
            'disk_path' => FileFactory::blobPath('versions'),
            'size' => 0,
        ];
    }

    /** Write the content as a blob on the faked cloudspace disk. */
    public function withContent(string $content): static
    {
        return $this->afterMaking(function (FileVersion $version) use ($content) {
            $path = FileFactory::blobPath(File::query()->whereKey($version->file_id)->value('user_id') ?? 'versions');

            FileFactory::fakedDisk()->put($path, $content);

            $version->forceFill([
                'disk_path' => $path,
                'size' => strlen($content),
            ]);
        });
    }
}
