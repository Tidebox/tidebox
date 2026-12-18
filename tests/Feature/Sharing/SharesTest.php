<?php

namespace Tests\Feature\Sharing;

use App\Models\File;
use App\Models\Share;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

class SharesTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public const COVERS_ROUTES = [
        'shares.index',
        'shares.store',
        'shares.destroy',
        'shares.bulk',
    ];

    public function test_guests_are_redirected_to_login(): void
    {
        $share = Share::factory()->create();

        $this->get(route('shares.index'))->assertRedirect(route('login'));
        $this->post(route('shares.store'), ['file_id' => $share->file_id, 'permission' => 'view'])->assertRedirect(route('login'));
        $this->delete(route('shares.destroy', $share))->assertRedirect(route('login'));
        $this->post(route('shares.bulk'), ['ids' => [$share->id]])->assertRedirect(route('login'));

        $this->assertDatabaseCount('shares', 1);
    }

    public function test_the_sharing_page_lists_only_the_users_links(): void
    {
        $user = User::factory()->create();

        $file = File::factory()->for($user)->create(['name' => 'shared.txt']);
        $share = Share::factory()->for($file)->viewOnly()->create();
        Share::factory()->create();

        $this->actingAs($user)
            ->get(route('shares.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sharing/Index')
                ->has('shares', 1)
                ->has('shares.0', fn (Assert $row) => $row
                    ->where('id', $share->id)
                    ->where('token', $share->token)
                    ->where('permission', 'view')
                    ->where('has_password', false)
                    ->where('is_expired', false)
                    ->where('file.id', $file->id)
                    ->where('file.name', 'shared.txt')
                    ->where('url', route('share.show', $share->token))
                    ->etc()
                )
            );
    }

    public function test_the_sharing_page_flags_protected_and_expired_links(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->create();

        Share::factory()->for($file)->passwordProtected()->expired()->create();

        $this->actingAs($user)
            ->get(route('shares.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('shares', 1)
                ->where('shares.0.has_password', true)
                ->where('shares.0.is_expired', true)
            );
    }

    public function test_a_link_is_created_for_an_owned_file(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->create();

        $this->actingAs($user)
            ->from(route('files.index'))
            ->post(route('shares.store'), ['file_id' => $file->id, 'permission' => 'download'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('files.index'));

        $share = Share::where('file_id', $file->id)->sole();

        $this->assertSame('download', $share->permission);
        $this->assertNull($share->password);
        $this->assertNull($share->expires_at);
        $this->assertGreaterThanOrEqual(32, strlen($share->token));
    }

    public function test_a_link_can_have_a_password_and_an_expiry(): void
    {
        $user = User::factory()->create();
        $folder = File::factory()->folder()->for($user)->create();
        $expires = now()->addWeek()->startOfSecond();

        $this->actingAs($user)
            ->post(route('shares.store'), [
                'file_id' => $folder->id,
                'permission' => 'view',
                'password' => 'open-sesame',
                'expires_at' => $expires->toISOString(),
            ])
            ->assertSessionHasNoErrors();

        $share = Share::where('file_id', $folder->id)->sole();

        $this->assertSame('view', $share->permission);
        $this->assertNotSame('open-sesame', $share->password);
        $this->assertTrue(password_verify('open-sesame', $share->password));
        $this->assertTrue($expires->equalTo($share->expires_at));
    }

    public function test_a_link_cannot_be_created_for_another_users_file(): void
    {
        $file = File::factory()->create();

        $this->actingAs(User::factory()->create())
            ->post(route('shares.store'), ['file_id' => $file->id, 'permission' => 'download'])
            ->assertForbidden();

        $this->assertDatabaseCount('shares', 0);
    }

    public function test_store_validates_its_input(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->create();

        $this->actingAs($user)
            ->post(route('shares.store'), ['file_id' => $file->id, 'permission' => 'own'])
            ->assertSessionHasErrors('permission');

        $this->actingAs($user)
            ->post(route('shares.store'), ['file_id' => (string) Str::uuid(), 'permission' => 'view'])
            ->assertSessionHasErrors('file_id');

        $this->actingAs($user)
            ->post(route('shares.store'), [
                'file_id' => $file->id,
                'permission' => 'view',
                'expires_at' => now()->subDay()->toISOString(),
            ])
            ->assertSessionHasErrors('expires_at');

        $this->assertDatabaseCount('shares', 0);
    }

    public function test_a_link_can_be_revoked_by_its_owner(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->create();
        $share = Share::factory()->for($file)->create();

        $this->actingAs($user)
            ->from(route('shares.index'))
            ->delete(route('shares.destroy', $share))
            ->assertRedirect(route('shares.index'));

        $this->assertDatabaseMissing('shares', ['id' => $share->id]);
        $this->assertDatabaseHas('files', ['id' => $file->id]);
    }

    public function test_another_users_link_cannot_be_revoked(): void
    {
        $share = Share::factory()->create();

        $this->actingAs(User::factory()->create())
            ->delete(route('shares.destroy', $share))
            ->assertForbidden();

        $this->assertDatabaseHas('shares', ['id' => $share->id]);
    }

    public function test_bulk_revoke_ignores_foreign_and_unknown_ids(): void
    {
        $user = User::factory()->create();
        $file = File::factory()->for($user)->create();

        $first = Share::factory()->for($file)->create();
        $second = Share::factory()->for($file)->create();
        $kept = Share::factory()->for($file)->create();
        $foreign = Share::factory()->create();

        $this->actingAs($user)
            ->from(route('shares.index'))
            ->post(route('shares.bulk'), ['ids' => [$first->id, $second->id, $foreign->id, (string) Str::uuid()]])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('shares.index'));

        $this->assertDatabaseMissing('shares', ['id' => $first->id]);
        $this->assertDatabaseMissing('shares', ['id' => $second->id]);
        $this->assertDatabaseHas('shares', ['id' => $kept->id]);
        $this->assertDatabaseHas('shares', ['id' => $foreign->id]);
    }

    public function test_bulk_revoke_requires_a_selection(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('shares.bulk'), ['ids' => []])
            ->assertSessionHasErrors('ids');
    }
}
