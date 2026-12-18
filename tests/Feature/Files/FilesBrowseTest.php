<?php

namespace Tests\Feature\Files;

use App\Models\File;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

class FilesBrowseTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public const COVERS_ROUTES = ['files.index', 'files.show', 'files.starred'];

    public function test_guests_are_redirected_to_login(): void
    {
        $folder = File::factory()->folder()->create();

        $this->get(route('files.index'))->assertRedirect(route('login'));
        $this->get(route('files.show', $folder))->assertRedirect(route('login'));
        $this->get(route('files.starred'))->assertRedirect(route('login'));
    }

    public function test_index_lists_the_users_live_root_items(): void
    {
        $user = User::factory()->create();

        $folder = File::factory()->folder()->for($user)->create(['name' => 'alpha']);
        File::factory()->for($user)->create(['name' => 'beta.txt']);
        File::factory()->in($folder)->create(['name' => 'nested.txt']);
        File::factory()->for($user)->trashed()->create(['name' => 'gone.txt']);
        File::factory()->create(['name' => 'foreign.txt']);

        $this->actingAs($user)
            ->get(route('files.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('files/Index')
                ->where('view', 'files')
                ->where('folder', null)
                ->has('items', 2)
                ->where('items', fn ($items) => collect($items)->pluck('name')->sort()->values()->all() === ['alpha', 'beta.txt'])
            );
    }

    public function test_index_items_expose_the_fields_the_ui_reads(): void
    {
        $user = User::factory()->create();
        File::factory()->for($user)->create(['name' => 'notes.txt', 'size' => 2048]);

        $response = $this->actingAs($user)->get(route('files.index'))->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)
            ->has('items.0', fn (Assert $item) => $item
                ->where('name', 'notes.txt')
                ->where('type', 'file')
                ->where('mime_type', 'text/plain')
                ->where('is_starred', false)
                ->has('id')
                ->etc()
            )
        );
    }

    public function test_show_lists_the_children_of_an_owned_folder(): void
    {
        $user = User::factory()->create();

        $folder = File::factory()->folder()->for($user)->create(['name' => 'docs']);
        File::factory()->in($folder)->create(['name' => 'inside.txt']);
        File::factory()->folder()->in($folder)->create(['name' => 'sub']);
        File::factory()->in($folder)->trashed()->create(['name' => 'gone.txt']);
        File::factory()->for($user)->create(['name' => 'root.txt']);

        $this->actingAs($user)
            ->get(route('files.show', $folder))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('files/Index')
                ->where('view', 'files')
                ->where('folder.id', $folder->id)
                ->where('folder.name', 'docs')
                ->has('items', 2)
                ->where('items', fn ($items) => collect($items)->pluck('name')->sort()->values()->all() === ['inside.txt', 'sub'])
            );
    }

    public function test_show_refuses_another_users_folder(): void
    {
        $folder = File::factory()->folder()->create();

        $this->actingAs(User::factory()->create())
            ->get(route('files.show', $folder))
            ->assertForbidden();
    }

    public function test_starred_lists_only_the_users_live_starred_items(): void
    {
        $user = User::factory()->create();

        $folder = File::factory()->folder()->for($user)->create();
        File::factory()->for($user)->starred()->create(['name' => 'root-star.txt']);
        File::factory()->in($folder)->starred()->create(['name' => 'nested-star.txt']);
        File::factory()->for($user)->create(['name' => 'plain.txt']);
        File::factory()->for($user)->starred()->trashed()->create(['name' => 'trashed-star.txt']);
        File::factory()->starred()->create(['name' => 'foreign-star.txt']);

        $this->actingAs($user)
            ->get(route('files.starred'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('files/Index')
                ->where('view', 'starred')
                ->has('items', 2)
                ->where('items', fn ($items) => collect($items)->pluck('name')->sort()->values()->all() === ['nested-star.txt', 'root-star.txt'])
            );
    }
}
