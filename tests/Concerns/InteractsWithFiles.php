<?php

namespace Tests\Concerns;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\Filesystem as LocalFiles;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * Test base for file features: every disk the application writes user data
 * to is faked, so a test run never creates a file under storage/app.
 *
 * Laravel calls setUpInteractsWithFiles() / tearDownInteractsWithFiles()
 * automatically for classes that use this trait.
 */
trait InteractsWithFiles
{
    protected string $cloudspaceTmpPath;

    protected function setUpInteractsWithFiles(): void
    {
        $disk = (string) config('tidebox.disk', 'local');

        // The blob disk throws on failed operations so a test can never
        // pass on a silently failed write.
        Storage::fake($disk, ['throw' => true]);

        // Chunk assembly and other scratch files use the "local" disk. When
        // the blob disk IS "local" it has just been faked: faking it again
        // would wipe it and drop the throw flag.
        if ($disk !== 'local') {
            Storage::fake('local');
        }

        // Scratch directory for tidebox.tmp_path. It sits next to the
        // faked disks, on the same filesystem, so moving a temp file into
        // the blob store stays a rename as it is in production.
        $this->cloudspaceTmpPath = storage_path('framework/testing/cloudspace-tmp/'.Str::random(16));

        (new LocalFiles)->ensureDirectoryExists($this->cloudspaceTmpPath);

        config(['tidebox.tmp_path' => $this->cloudspaceTmpPath]);
    }

    protected function tearDownInteractsWithFiles(): void
    {
        (new LocalFiles)->deleteDirectory($this->cloudspaceTmpPath);
    }

    /** The (faked) disk that holds user blobs. */
    protected function blobs(): Filesystem
    {
        return Storage::disk(config('tidebox.disk', 'local'));
    }

    protected function assertBlobExists(?string $path, string $message = ''): void
    {
        $this->assertNotNull($path, 'Expected a blob path, got null.');
        $this->assertTrue($this->blobs()->exists($path), $message ?: "Blob [{$path}] should exist.");
    }

    protected function assertBlobMissing(?string $path, string $message = ''): void
    {
        $this->assertNotNull($path, 'Expected a blob path, got null.');
        $this->assertFalse($this->blobs()->exists($path), $message ?: "Blob [{$path}] should be gone.");
    }

    /** Body of a response whatever way the application chose to send it. */
    protected function responseBody(TestResponse $response): string
    {
        $base = $response->baseResponse;

        if ($base instanceof BinaryFileResponse) {
            return (string) file_get_contents($base->getFile()->getPathname());
        }

        if ($base instanceof StreamedResponse) {
            return $response->streamedContent();
        }

        return (string) $response->getContent();
    }

    /**
     * Entry names of a zip response, sorted. Directories end with "/".
     *
     * @return list<string>
     */
    protected function zipEntryNames(TestResponse $response): array
    {
        $base = $response->baseResponse;
        $body = $this->responseBody($response);

        // A zip built into a temp file is normally deleted after it is
        // sent; the test client never sends it, so remove it here.
        if ($base instanceof BinaryFileResponse) {
            $source = $base->getFile()->getPathname();

            if (str_starts_with($source, sys_get_temp_dir())) {
                @unlink($source);
            }
        }

        $path = $this->cloudspaceTmpPath.'/'.Str::random(16).'.zip';
        file_put_contents($path, $body);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY), 'The response body is not a readable zip archive.');

        $names = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }

        $zip->close();
        unlink($path);

        sort($names);

        return $names;
    }
}
