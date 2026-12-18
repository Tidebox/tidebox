<?php

namespace Tests\Feature\Files;

use App\Models\File;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

class UpdateTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public const COVERS_ROUTES = ['files.update'];

    public function test_guests_cannot_update_a_file(): void
    {
        $file = File::factory()->create(['name' => 'old.txt']);

        $this->patch(route('files.update', $file), ['name' => 'new.txt'])
            ->assertRedirect(route('login'));

        $this->assertSame('old.txt', $file->fresh()->name);
    }

    public function test_another_users_file_cannot_be_updated(): void
    {
        $file = File::factory()->create(['name' => 'old.txt']);

        $this->actingAs(User::factory()->create())
            ->patch(route('files.update', $file), ['name' => 'new.txt', 'is_starred' => true])
            ->assertForbidden();

        $file->refresh();

        $this->assertSame('old.txt', $file->name);
        $this->assertFalse($file->is_starred);
    }

    public function test_a_file_can_be_renamed(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->withContent('hello')->create(['name' => 'old.txt']);
        $path = $file->disk_path;

        $this->actingAs($user)
            ->from(route('files.index'))
            ->patch(route('files.update', $file), ['name' => 'new.txt'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('files.index'));

        $file->refresh();

        $this->assertSame('new.txt', $file->name);
        $this->assertSame($path, $file->disk_path);
        $this->assertSame('hello', $this->blobs()->get($path));
    }

    public function test_a_folder_can_be_renamed(): void
    {
        $user = User::factory()->create();
        $folder = File::factory()->folder()->for($user)->create(['name' => 'old']);
        $child = File::factory()->in($folder)->create();

        $this->actingAs($user)
            ->patch(route('files.update', $folder), ['name' => 'new'])
            ->assertSessionHasNoErrors();

        $this->assertSame('new', $folder->fresh()->name);
        $this->assertSame($folder->id, $child->fresh()->parent_id);
    }

    public function test_a_file_can_be_starred_and_unstarred(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->create(['name' => 'keep.txt']);

        $this->actingAs($user)
            ->patch(route('files.update', $file), ['is_starred' => true])
            ->assertSessionHasNoErrors();

        $file->refresh();
        $this->assertTrue($file->is_starred);
        $this->assertSame('keep.txt', $file->name);

        $this->actingAs($user)
            ->patch(route('files.update', $file), ['is_starred' => false])
            ->assertSessionHasNoErrors();

        $this->assertFalse($file->fresh()->is_starred);
    }

    public function test_names_with_path_separators_or_dots_only_are_rejected(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->create(['name' => 'old.txt']);

        foreach (['a/b.txt', 'a\\b.txt', '.', '..'] as $name) {
            $this->actingAs($user)
                ->patch(route('files.update', $file), ['name' => $name])
                ->assertSessionHasErrors('name');
        }

        $this->assertSame('old.txt', $file->fresh()->name);
    }

    public function test_renaming_onto_an_existing_sibling_is_a_validation_error(): void
    {
        $user = User::factory()->create();
        File::factory()->for($user)->create(['name' => 'taken.txt']);
        $file = File::factory()->for($user)->create(['name' => 'old.txt']);

        // No query after this request, see FolderTest for the reason.
        $this->actingAs($user)
            ->patch(route('files.update', $file), ['name' => 'taken.txt'])
            ->assertSessionHasErrors('name');
    }
}
