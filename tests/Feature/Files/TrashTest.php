<?php

namespace Tests\Feature\Files;

use App\Models\File;
use App\Models\FileVersion;
use App\Models\User;
use Database\Factories\FileFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

class TrashTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public const COVERS_ROUTES = [
        'files.destroy',
        'files.restore',
        'files.bulk',
        'trash.index',
        'trash.destroy',
        'trash.empty',
    ];

    public function test_guests_are_redirected_to_login(): void
    {
        $file = File::factory()->withContent('keep')->create();
        $trashed = File::factory()->trashed()->create();

        $this->delete(route('files.destroy', $file))->assertRedirect(route('login'));
        $this->post(route('files.restore', $trashed))->assertRedirect(route('login'));
        $this->post(route('files.bulk'), ['action' => 'forever', 'ids' => [$file->id]])->assertRedirect(route('login'));
        $this->get(route('trash.index'))->assertRedirect(route('login'));
        $this->delete(route('trash.destroy', $file))->assertRedirect(route('login'));
        $this->delete(route('trash.empty'))->assertRedirect(route('login'));

        $this->assertFalse($file->fresh()->is_trashed);
        $this->assertTrue($trashed->fresh()->is_trashed);
        $this->assertBlobExists($file->disk_path);
    }

    public function test_another_users_items_cannot_be_trashed_restored_or_deleted(): void
    {
        $file = File::factory()->withContent('keep')->create();
        $trashed = File::factory()->trashed()->withContent('keep too')->create();

        $this->actingAs(User::factory()->create());

        $this->delete(route('files.destroy', $file))->assertForbidden();
        $this->post(route('files.restore', $trashed))->assertForbidden();
        $this->delete(route('trash.destroy', $trashed))->assertForbidden();

        $this->assertFalse($file->fresh()->is_trashed);
        $this->assertTrue($trashed->fresh()->is_trashed);
        $this->assertBlobExists($file->disk_path);
        $this->assertBlobExists($trashed->disk_path);
    }

    public function test_trashing_a_file_keeps_its_row_and_blob(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->withContent('hello')->create();

        $this->actingAs($user)
            ->from(route('files.index'))
            ->delete(route('files.destroy', $file))
            ->assertRedirect(route('files.index'));

        $file->refresh();

        $this->assertTrue($file->is_trashed);
        $this->assertNotNull($file->trashed_at);
        $this->assertBlobExists($file->disk_path);
    }

    public function test_trashing_a_folder_trashes_everything_below_it(): void
    {
        $user = User::factory()->create();
        $folder = File::factory()->folder()->for($user)->create();
        $sub = File::factory()->folder()->in($folder)->create();
        $deep = File::factory()->in($sub)->create();
        $sibling = File::factory()->for($user)->create();

        $this->actingAs($user)->delete(route('files.destroy', $folder))->assertRedirect();

        $this->assertTrue($folder->fresh()->is_trashed);
        $this->assertTrue($sub->fresh()->is_trashed);
        $this->assertTrue($deep->fresh()->is_trashed);
        $this->assertFalse($sibling->fresh()->is_trashed);
    }

    public function test_restoring_a_file_brings_it_back(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->trashed()->create();

        $this->actingAs($user)->post(route('files.restore', $file))->assertRedirect();

        $file->refresh();

        $this->assertFalse($file->is_trashed);
        $this->assertNull($file->trashed_at);
    }

    public function test_restoring_a_folder_restores_everything_below_it(): void
    {
        $user = User::factory()->create();
        $folder = File::factory()->folder()->for($user)->trashed()->create();
        $child = File::factory()->in($folder)->trashed()->create();

        $this->actingAs($user)->post(route('files.restore', $folder))->assertRedirect();

        $this->assertFalse($folder->fresh()->is_trashed);
        $this->assertFalse($child->fresh()->is_trashed);
        $this->assertSame($folder->id, $child->fresh()->parent_id);
    }

    public function test_the_trash_page_lists_only_the_users_trashed_roots(): void
    {
        $user = User::factory()->create();

        $folder = File::factory()->folder()->for($user)->trashed()->create(['name' => 'old-folder']);
        File::factory()->in($folder)->trashed()->create(['name' => 'inside.txt']);
        File::factory()->for($user)->trashed()->create(['name' => 'old.txt']);
        File::factory()->for($user)->create(['name' => 'live.txt']);
        File::factory()->trashed()->create(['name' => 'foreign.txt']);

        $this->actingAs($user)
            ->get(route('trash.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('trash/Index')
                ->where('retention_days', (int) config('tidebox.trash_retention_days'))
                ->has('items', 2)
                ->where('items', fn ($items) => collect($items)->pluck('name')->sort()->values()->all() === ['old-folder', 'old.txt'])
            );
    }

    public function test_deleting_forever_removes_rows_and_blobs_of_the_whole_tree(): void
    {
        $user = User::factory()->create();

        $folder = File::factory()->folder()->for($user)->trashed()->create();
        $file = File::factory()->in($folder)->trashed()->withContent('current')->create();
        $image = File::factory()->in($folder)->trashed()->image()
            ->withContent(FileFactory::png())
            ->withThumb(FileFactory::thumbPng())
            ->create();
        $version = FileVersion::factory()->for($file)->withContent('previous')->create();

        $other = File::factory()->for($user)->withContent('unrelated')->create();

        $this->actingAs($user)
            ->from(route('trash.index'))
            ->delete(route('trash.destroy', $folder))
            ->assertRedirect(route('trash.index'));

        $this->assertDatabaseMissing('files', ['id' => $folder->id]);
        $this->assertDatabaseMissing('files', ['id' => $file->id]);
        $this->assertDatabaseMissing('files', ['id' => $image->id]);
        $this->assertDatabaseMissing('file_versions', ['id' => $version->id]);

        $this->assertBlobMissing($file->disk_path);
        $this->assertBlobMissing($image->disk_path);
        $this->assertBlobMissing($image->thumb_path);
        $this->assertBlobMissing($version->disk_path);

        $this->assertDatabaseHas('files', ['id' => $other->id]);
        $this->assertBlobExists($other->disk_path);
    }

    public function test_emptying_the_trash_removes_only_the_users_trashed_items(): void
    {
        $user = User::factory()->create();

        $trashedFile = File::factory()->for($user)->trashed()->withContent('one')->create();
        $trashedFolder = File::factory()->folder()->for($user)->trashed()->create();
        $trashedChild = File::factory()->in($trashedFolder)->trashed()->withContent('two')->create();
        $live = File::factory()->for($user)->withContent('live')->create();
        $foreign = File::factory()->trashed()->withContent('foreign')->create();

        $this->actingAs($user)
            ->from(route('trash.index'))
            ->delete(route('trash.empty'))
            ->assertRedirect(route('trash.index'));

        $this->assertDatabaseMissing('files', ['id' => $trashedFile->id]);
        $this->assertDatabaseMissing('files', ['id' => $trashedFolder->id]);
        $this->assertDatabaseMissing('files', ['id' => $trashedChild->id]);
        $this->assertBlobMissing($trashedFile->disk_path);
        $this->assertBlobMissing($trashedChild->disk_path);

        $this->assertDatabaseHas('files', ['id' => $live->id, 'is_trashed' => false]);
        $this->assertBlobExists($live->disk_path);

        $this->assertDatabaseHas('files', ['id' => $foreign->id, 'is_trashed' => true]);
        $this->assertBlobExists($foreign->disk_path);
    }

    public function test_bulk_trash_ignores_foreign_and_unknown_ids(): void
    {
        $user = User::factory()->create();

        $mine = File::factory()->for($user)->create();
        $folder = File::factory()->folder()->for($user)->create();
        $child = File::factory()->in($folder)->create();
        $foreign = File::factory()->create();

        $this->actingAs($user)
            ->post(route('files.bulk'), [
                'action' => 'trash',
                'ids' => [$mine->id, $folder->id, $foreign->id, (string) Str::uuid()],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertTrue($mine->fresh()->is_trashed);
        $this->assertTrue($folder->fresh()->is_trashed);
        $this->assertTrue($child->fresh()->is_trashed);
        $this->assertFalse($foreign->fresh()->is_trashed);
    }

    public function test_bulk_restore_ignores_foreign_ids(): void
    {
        $user = User::factory()->create();

        $mine = File::factory()->for($user)->trashed()->create();
        $foreign = File::factory()->trashed()->create();

        $this->actingAs($user)
            ->post(route('files.bulk'), ['action' => 'restore', 'ids' => [$mine->id, $foreign->id]])
            ->assertSessionHasNoErrors();

        $this->assertFalse($mine->fresh()->is_trashed);
        $this->assertTrue($foreign->fresh()->is_trashed);
    }

    public function test_bulk_delete_forever_removes_blobs_and_ignores_foreign_ids(): void
    {
        $user = User::factory()->create();

        $folder = File::factory()->folder()->for($user)->trashed()->create();
        $child = File::factory()->in($folder)->trashed()->withContent('child')->create();
        $single = File::factory()->for($user)->trashed()->withContent('single')->create();
        $foreign = File::factory()->trashed()->withContent('foreign')->create();

        // The child is listed after its folder: by then it is already gone.
        $this->actingAs($user)
            ->post(route('files.bulk'), [
                'action' => 'forever',
                'ids' => [$folder->id, $child->id, $single->id, $foreign->id],
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('files', ['id' => $folder->id]);
        $this->assertDatabaseMissing('files', ['id' => $child->id]);
        $this->assertDatabaseMissing('files', ['id' => $single->id]);
        $this->assertBlobMissing($child->disk_path);
        $this->assertBlobMissing($single->disk_path);

        $this->assertDatabaseHas('files', ['id' => $foreign->id]);
        $this->assertBlobExists($foreign->disk_path);
    }

    public function test_bulk_rejects_an_unknown_action_and_an_empty_selection(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->create();

        $this->actingAs($user)
            ->post(route('files.bulk'), ['action' => 'shred', 'ids' => [$file->id]])
            ->assertSessionHasErrors('action');

        $this->actingAs($user)
            ->post(route('files.bulk'), ['action' => 'trash', 'ids' => []])
            ->assertSessionHasErrors('ids');

        $this->assertFalse($file->fresh()->is_trashed);
    }
}
