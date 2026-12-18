<?php

namespace Tests\Feature\Files;

use App\Models\File;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

/**
 * Minimal characterisation of the legacy upload routes. They are replaced by
 * resumable upload sessions (W3-P1) and this class is rewritten by W4-P1.
 */
class UploadTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public const COVERS_ROUTES = ['files.upload', 'files.upload-chunk'];

    public function test_guests_cannot_upload(): void
    {
        $this->postJson(route('files.upload'), [
            'file' => UploadedFile::fake()->createWithContent('hello.txt', 'hello'),
        ])->assertUnauthorized();

        $this->postJson(route('files.upload-chunk'), $this->chunk('upload-0001', 0, 1, 5, 'hello.txt', 'hello'))
            ->assertUnauthorized();

        $this->assertDatabaseCount('files', 0);
    }

    public function test_a_file_is_uploaded_to_the_root(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson(route('files.upload'), [
                'file' => UploadedFile::fake()->createWithContent('hello.txt', 'hello world'),
            ])
            ->assertOk()
            ->assertJsonStructure(['id', 'name', 'type'])
            ->assertJsonPath('name', 'hello.txt')
            ->assertJsonPath('type', 'file');

        $file = File::findOrFail($response->json('id'));

        $this->assertSame($user->id, $file->user_id);
        $this->assertNull($file->parent_id);
        $this->assertSame(11, $file->size);
        $this->assertSame('hello world', $this->blobs()->get($file->disk_path));
    }

    public function test_a_file_is_uploaded_into_an_owned_folder(): void
    {
        $user = User::factory()->create();
        $folder = File::factory()->folder()->for($user)->create();

        $response = $this->actingAs($user)
            ->postJson(route('files.upload'), [
                'file' => UploadedFile::fake()->createWithContent('inside.txt', 'inside'),
                'parent_id' => $folder->id,
            ])
            ->assertOk();

        $this->assertSame($folder->id, File::findOrFail($response->json('id'))->parent_id);
    }

    public function test_an_upload_without_a_file_is_rejected(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson(route('files.upload'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('files', 0);
    }

    public function test_a_chunked_upload_is_assembled_from_its_parts(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson(route('files.upload-chunk'), $this->chunk('upload-0002', 0, 2, 11, 'big.txt', 'hello '))
            ->assertOk()
            ->assertJsonPath('status', 'partial');

        $this->assertDatabaseCount('files', 0);

        $response = $this->postJson(route('files.upload-chunk'), $this->chunk('upload-0002', 1, 2, 11, 'big.txt', 'world'))
            ->assertOk()
            ->assertJsonStructure(['id', 'name', 'type'])
            ->assertJsonPath('name', 'big.txt');

        $file = File::findOrFail($response->json('id'));

        $this->assertSame($user->id, $file->user_id);
        $this->assertSame(11, $file->size);
        $this->assertSame('hello world', $this->blobs()->get($file->disk_path));
    }

    public function test_a_chunked_upload_with_an_unsafe_name_is_rejected(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson(route('files.upload-chunk'), $this->chunk('upload-0003', 0, 1, 5, '../evil.txt', 'hello'))
            ->assertUnprocessable();

        $this->assertDatabaseCount('files', 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function chunk(string $uploadId, int $index, int $total, int $size, string $name, string $bytes): array
    {
        return [
            'upload_id' => $uploadId,
            'index' => $index,
            'total' => $total,
            'size' => $size,
            'name' => $name,
            'mime' => 'text/plain',
            'chunk' => UploadedFile::fake()->createWithContent('blob', $bytes),
        ];
    }
}
