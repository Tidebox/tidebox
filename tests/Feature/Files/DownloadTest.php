<?php

namespace Tests\Feature\Files;

use App\Models\File;
use App\Models\User;
use Database\Factories\FileFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

class DownloadTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public const COVERS_ROUTES = [
        'files.stream',
        'files.download',
        'files.thumb',
        'files.bulk-download',
    ];

    public function test_guests_are_redirected_to_login(): void
    {
        $file = File::factory()->image()->withContent(FileFactory::png())->create();

        $this->get(route('files.stream', $file))->assertRedirect(route('login'));
        $this->get(route('files.download', $file))->assertRedirect(route('login'));
        $this->get(route('files.thumb', $file))->assertRedirect(route('login'));
        $this->get(route('files.bulk-download', ['ids' => [$file->id]]))->assertRedirect(route('login'));
    }

    public function test_another_users_file_cannot_be_read(): void
    {
        $file = File::factory()->image()->withContent(FileFactory::png())->create();
        $folder = File::factory()->folder()->create();

        $this->actingAs(User::factory()->create());

        $this->get(route('files.stream', $file))->assertForbidden();
        $this->get(route('files.download', $file))->assertForbidden();
        $this->get(route('files.download', $folder))->assertForbidden();
        $this->get(route('files.thumb', $file))->assertForbidden();
        $this->get(route('files.bulk-download', ['ids' => [$file->id]]))->assertNotFound();
    }

    public function test_stream_returns_the_bytes_inline(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->withContent("line one\nline two\n")->create(['name' => 'notes.txt']);

        $response = $this->actingAs($user)->get(route('files.stream', $file))->assertOk();

        $this->assertSame("line one\nline two\n", $this->responseBody($response));
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_stream_is_not_found_when_the_blob_is_missing(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->create(['disk_path' => FileFactory::blobPath($user->id)]);

        $this->actingAs($user)->get(route('files.stream', $file))->assertNotFound();
        $this->actingAs($user)->get(route('files.download', $file))->assertNotFound();
    }

    /**
     * PNG on purpose: today the download path lets the disk detect the
     * content type, which is inconclusive for an extension-less text blob
     * and throws on a disk with throw=true (see docs/baseline.md).
     */
    public function test_download_returns_the_bytes_as_an_attachment(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->image()->withContent(FileFactory::png())->create(['name' => 'photo.png']);

        $response = $this->actingAs($user)->get(route('files.download', $file))->assertOk();

        $response->assertDownload('photo.png');
        $this->assertSame(FileFactory::png(), $this->responseBody($response));
    }

    public function test_downloading_a_folder_returns_a_zip_of_its_live_tree(): void
    {
        $user = User::factory()->create();

        $folder = File::factory()->folder()->for($user)->create(['name' => 'docs']);
        File::factory()->in($folder)->withContent('a')->create(['name' => 'a.txt']);
        $sub = File::factory()->folder()->in($folder)->create(['name' => 'sub']);
        File::factory()->in($sub)->withContent('b')->create(['name' => 'b.txt']);
        File::factory()->folder()->in($folder)->create(['name' => 'empty']);
        File::factory()->in($folder)->trashed()->withContent('x')->create(['name' => 'trashed.txt']);

        $response = $this->actingAs($user)->get(route('files.download', $folder))->assertOk();

        $response->assertDownload('docs.zip');

        $this->assertSame(
            ['docs/a.txt', 'docs/empty/', 'docs/sub/b.txt'],
            $this->zipEntryNames($response),
        );
    }

    public function test_thumb_returns_the_stored_thumbnail(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->image()
            ->withContent(FileFactory::png())
            ->withThumb(FileFactory::thumbPng())
            ->create();

        $response = $this->actingAs($user)->get(route('files.thumb', $file))->assertOk();

        $this->assertSame(FileFactory::thumbPng(), $this->responseBody($response));
        $this->assertNotSame(FileFactory::png(), FileFactory::thumbPng());
    }

    public function test_thumb_falls_back_to_the_original_image(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->image()->withContent(FileFactory::png())->create();

        $response = $this->actingAs($user)->get(route('files.thumb', $file))->assertOk();

        $this->assertSame(FileFactory::png(), $this->responseBody($response));
        $this->assertStringStartsWith('image/png', (string) $response->headers->get('Content-Type'));
    }

    public function test_thumb_is_not_found_for_a_file_that_is_not_an_image(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->withContent('plain text')->create();

        $this->actingAs($user)->get(route('files.thumb', $file))->assertNotFound();
    }

    public function test_bulk_download_zips_only_the_users_live_selection(): void
    {
        $user = User::factory()->create();

        $one = File::factory()->for($user)->withContent('1')->create(['name' => 'one.txt']);
        $folder = File::factory()->folder()->for($user)->create(['name' => 'pics']);
        File::factory()->in($folder)->image()->withContent(FileFactory::png())->create(['name' => 'dot.png']);
        $trashed = File::factory()->for($user)->trashed()->withContent('t')->create(['name' => 'trashed.txt']);
        $foreign = File::factory()->withContent('f')->create(['name' => 'foreign.txt']);

        $response = $this->actingAs($user)
            ->get(route('files.bulk-download', [
                'ids' => [$one->id, $folder->id, $trashed->id, $foreign->id, (string) Str::uuid()],
            ]))
            ->assertOk();

        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.zip', (string) $response->headers->get('Content-Disposition'));

        $this->assertSame(['one.txt', 'pics/dot.png'], $this->zipEntryNames($response));
    }

    public function test_bulk_download_of_a_single_file_needs_no_zip(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->image()->withContent(FileFactory::png())->create(['name' => 'single.png']);

        $response = $this->actingAs($user)
            ->get(route('files.bulk-download', ['ids' => [$file->id]]))
            ->assertOk();

        $response->assertDownload('single.png');
        $this->assertSame(FileFactory::png(), $this->responseBody($response));
    }

    public function test_bulk_download_requires_a_selection(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('files.bulk-download'))
            ->assertSessionHasErrors('ids');
    }
}
