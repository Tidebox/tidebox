<?php

namespace Tests\Feature\Files;

use App\Models\File;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

class FolderTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public const COVERS_ROUTES = ['files.mkdir'];

    public function test_guests_cannot_create_folders(): void
    {
        $this->post(route('files.mkdir'), ['name' => 'docs'])
            ->assertRedirect(route('login'));

        $this->assertDatabaseCount('files', 0);
    }

    public function test_a_folder_is_created_in_the_root(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from(route('files.index'))
            ->post(route('files.mkdir'), ['name' => 'docs'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('files.index'));

        $this->assertDatabaseHas('files', [
            'user_id' => $user->id,
            'parent_id' => null,
            'name' => 'docs',
            'type' => 'folder',
            'is_trashed' => false,
        ]);
    }

    public function test_a_folder_is_created_inside_an_owned_folder(): void
    {
        $user = User::factory()->create();
        $parent = File::factory()->folder()->for($user)->create();

        $this->actingAs($user)
            ->post(route('files.mkdir'), ['name' => 'inner', 'parent_id' => $parent->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('files', [
            'user_id' => $user->id,
            'parent_id' => $parent->id,
            'name' => 'inner',
            'type' => 'folder',
        ]);
    }

    public function test_the_same_name_may_exist_for_two_users(): void
    {
        $user = User::factory()->create();
        File::factory()->folder()->create(['name' => 'docs']);

        $this->actingAs($user)
            ->post(route('files.mkdir'), ['name' => 'docs'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, File::where('user_id', $user->id)->where('name', 'docs')->count());
    }

    public function test_a_name_is_required(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('files.mkdir'), ['name' => ''])
            ->assertSessionHasErrors('name');

        $this->assertDatabaseCount('files', 0);
    }

    public function test_names_with_path_separators_or_dots_only_are_rejected(): void
    {
        $user = User::factory()->create();

        foreach (['a/b', 'a\\b', '.', '..'] as $name) {
            $this->actingAs($user)
                ->post(route('files.mkdir'), ['name' => $name])
                ->assertSessionHasErrors('name');
        }

        $this->assertDatabaseCount('files', 0);
    }

    public function test_a_duplicate_name_in_the_same_folder_is_a_validation_error(): void
    {
        $user = User::factory()->create();
        File::factory()->folder()->for($user)->create(['name' => 'docs']);

        // No query after this request: today the conflict is detected by the
        // unique index, and on PostgreSQL a failed statement aborts the test
        // transaction. The follow-up-query rule starts with FileTree::guarded.
        $this->actingAs($user)
            ->post(route('files.mkdir'), ['name' => 'docs'])
            ->assertSessionHasErrors('name');
    }
}
