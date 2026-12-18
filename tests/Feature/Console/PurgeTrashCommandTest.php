<?php

namespace Tests\Feature\Console;

use App\Models\File;
use App\Models\FileVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

class PurgeTrashCommandTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public function test_items_trashed_longer_ago_than_the_retention_are_purged_with_their_blobs(): void
    {
        config(['tidebox.trash_retention_days' => 30]);

        $user = User::factory()->create();

        $expired = File::factory()->for($user)->trashed(now()->subDays(31))->withContent('expired')->create();
        $version = FileVersion::factory()->for($expired)->withContent('older')->create();
        $recent = File::factory()->for($user)->trashed(now()->subDays(29))->withContent('recent')->create();
        $live = File::factory()->for($user)->withContent('live')->create();

        $this->artisan('tidebox:purge-trash')->assertSuccessful();

        $this->assertDatabaseMissing('files', ['id' => $expired->id]);
        $this->assertDatabaseMissing('file_versions', ['id' => $version->id]);
        $this->assertBlobMissing($expired->disk_path);
        $this->assertBlobMissing($version->disk_path);

        $this->assertDatabaseHas('files', ['id' => $recent->id, 'is_trashed' => true]);
        $this->assertBlobExists($recent->disk_path);

        $this->assertDatabaseHas('files', ['id' => $live->id, 'is_trashed' => false]);
        $this->assertBlobExists($live->disk_path);
    }

    public function test_an_expired_folder_is_purged_with_everything_below_it(): void
    {
        config(['tidebox.trash_retention_days' => 30]);

        $user = User::factory()->create();
        $at = now()->subDays(45);

        $folder = File::factory()->folder()->for($user)->trashed($at)->create();
        $child = File::factory()->in($folder)->trashed($at)->withContent('child')->create();

        $this->artisan('tidebox:purge-trash')->assertSuccessful();

        $this->assertDatabaseMissing('files', ['id' => $folder->id]);
        $this->assertDatabaseMissing('files', ['id' => $child->id]);
        $this->assertBlobMissing($child->disk_path);
    }

    public function test_the_retention_applies_to_every_user(): void
    {
        config(['tidebox.trash_retention_days' => 30]);

        $first = File::factory()->trashed(now()->subDays(40))->withContent('one')->create();
        $second = File::factory()->trashed(now()->subDays(40))->withContent('two')->create();

        $this->artisan('tidebox:purge-trash')->assertSuccessful();

        $this->assertDatabaseMissing('files', ['id' => $first->id]);
        $this->assertDatabaseMissing('files', ['id' => $second->id]);
        $this->assertBlobMissing($first->disk_path);
        $this->assertBlobMissing($second->disk_path);
    }

    public function test_the_days_option_overrides_the_configured_retention(): void
    {
        config(['tidebox.trash_retention_days' => 30]);

        $week = File::factory()->trashed(now()->subDays(8))->withContent('week old')->create();
        $fresh = File::factory()->trashed(now()->subDays(2))->withContent('fresh')->create();

        $this->artisan('tidebox:purge-trash', ['--days' => 7])->assertSuccessful();

        $this->assertDatabaseMissing('files', ['id' => $week->id]);
        $this->assertBlobMissing($week->disk_path);

        $this->assertDatabaseHas('files', ['id' => $fresh->id]);
        $this->assertBlobExists($fresh->disk_path);
    }

    public function test_nothing_is_purged_when_the_trash_is_empty(): void
    {
        $live = File::factory()->withContent('live')->create();

        $this->artisan('tidebox:purge-trash')->assertSuccessful();

        $this->assertDatabaseHas('files', ['id' => $live->id]);
        $this->assertBlobExists($live->disk_path);
    }
}
