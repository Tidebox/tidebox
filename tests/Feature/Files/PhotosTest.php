<?php

namespace Tests\Feature\Files;

use App\Models\File;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

class PhotosTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public const COVERS_ROUTES = ['photos.index'];

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('photos.index'))->assertRedirect(route('login'));
    }

    public function test_the_gallery_lists_only_the_users_live_images(): void
    {
        $user = User::factory()->create();

        $folder = File::factory()->folder()->for($user)->create();
        File::factory()->for($user)->image()->create(['name' => 'root.png']);
        File::factory()->in($folder)->image()->create(['name' => 'nested.png']);
        File::factory()->for($user)->create(['name' => 'notes.txt']);
        File::factory()->for($user)->image()->trashed()->create(['name' => 'trashed.png']);
        File::factory()->image()->create(['name' => 'foreign.png']);

        $this->actingAs($user)
            ->get(route('photos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('photos/Index')
                ->has('photos', 2)
                ->where('photos', fn ($photos) => collect($photos)->pluck('name')->sort()->values()->all() === ['nested.png', 'root.png'])
            );
    }

    public function test_photos_expose_the_fields_the_gallery_reads(): void
    {
        $user = User::factory()->create();
        File::factory()->for($user)->image()->create(['name' => 'one.png']);

        $this->actingAs($user)
            ->get(route('photos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('photos', 1)
                ->has('photos.0', fn (Assert $photo) => $photo
                    ->where('name', 'one.png')
                    ->where('mime_type', 'image/png')
                    ->has('id')
                    ->etc()
                )
            );
    }

    public function test_the_gallery_is_empty_without_images(): void
    {
        $user = User::factory()->create();
        File::factory()->for($user)->create();

        $this->actingAs($user)
            ->get(route('photos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('photos/Index')
                ->has('photos', 0)
            );
    }
}
