<?php

namespace Tests\Feature\Sharing;

use App\Models\File;
use App\Models\Share;
use App\Models\User;
use Database\Factories\FileFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithFiles;
use Tests\TestCase;

/**
 * The public share pages are used without an account: the "guest" is the
 * normal visitor here, and the "foreign user" case is a file outside the
 * shared tree.
 */
class PublicShareTest extends TestCase
{
    use InteractsWithFiles, RefreshDatabase;

    public const COVERS_ROUTES = [
        'share.show',
        'share.unlock',
        'share.raw',
        'share.download',
    ];

    public function test_an_unknown_token_is_not_found(): void
    {
        $this->get(route('share.show', 'no-such-token'))->assertNotFound();
        $this->get(route('share.raw', 'no-such-token'))->assertNotFound();
        $this->get(route('share.download', 'no-such-token'))->assertNotFound();
        $this->post(route('share.unlock', 'no-such-token'), ['password' => 'x'])->assertNotFound();
    }

    public function test_a_shared_file_is_shown_to_a_visitor(): void
    {
        $file = File::factory()->withContent('shared bytes')->create(['name' => 'shared.txt']);
        $share = Share::factory()->for($file)->create();

        $this->get(route('share.show', $share->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('share/Show')
                ->where('token', $share->token)
                ->where('permission', 'download')
                ->where('file.id', $file->id)
                ->where('file.name', 'shared.txt')
                ->where('file.type', 'file')
                ->where('children', null)
            );
    }

    public function test_a_shared_folder_lists_its_live_children(): void
    {
        $folder = File::factory()->folder()->create(['name' => 'album']);
        File::factory()->in($folder)->create(['name' => 'one.txt']);
        $sub = File::factory()->folder()->in($folder)->create(['name' => 'sub']);
        File::factory()->in($sub)->create(['name' => 'deep.txt']);
        File::factory()->in($folder)->trashed()->create(['name' => 'gone.txt']);
        $share = Share::factory()->for($folder)->create();

        $this->get(route('share.show', $share->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('share/Show')
                ->where('file.name', 'album')
                ->has('children', 2)
                ->where('children', fn ($children) => collect($children)->pluck('name')->sort()->values()->all() === ['one.txt', 'sub'])
            );

        $this->get(route('share.show', ['token' => $share->token, 'folder' => $sub->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('share/Show')
                ->where('current.id', $sub->id)
                ->has('children', 1)
                ->where('children.0.name', 'deep.txt')
            );
    }

    public function test_a_share_of_a_trashed_file_is_not_found(): void
    {
        $file = File::factory()->trashed()->withContent('x')->create();
        $share = Share::factory()->for($file)->create();

        $this->get(route('share.show', $share->token))->assertNotFound();
        $this->get(route('share.raw', $share->token))->assertNotFound();
        $this->get(route('share.download', $share->token))->assertNotFound();
    }

    public function test_an_expired_share_shows_the_expired_page_and_serves_nothing(): void
    {
        $file = File::factory()->withContent('secret')->create();
        $share = Share::factory()->for($file)->expired()->create();

        $this->get(route('share.show', $share->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('share/Expired'));

        $this->get(route('share.raw', $share->token))->assertForbidden();
        $this->get(route('share.download', $share->token))->assertForbidden();
    }

    public function test_a_protected_share_asks_for_the_password_and_serves_nothing_while_locked(): void
    {
        $file = File::factory()->withContent('secret')->create(['name' => 'secret.txt']);
        $share = Share::factory()->for($file)->passwordProtected('open-sesame')->create();

        $this->get(route('share.show', $share->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('share/Password')
                ->where('token', $share->token)
                ->missing('file')
            );

        $this->get(route('share.raw', $share->token))->assertForbidden();
        $this->get(route('share.download', $share->token))->assertForbidden();
    }

    public function test_a_wrong_password_does_not_unlock_the_share(): void
    {
        $file = File::factory()->withContent('secret')->create();
        $share = Share::factory()->for($file)->passwordProtected('open-sesame')->create();

        $this->from(route('share.show', $share->token))
            ->post(route('share.unlock', $share->token), ['password' => 'wrong'])
            ->assertRedirect(route('share.show', $share->token))
            ->assertSessionHasErrors('password');

        $this->get(route('share.show', $share->token))
            ->assertInertia(fn (Assert $page) => $page->component('share/Password'));

        $this->get(route('share.raw', $share->token))->assertForbidden();
    }

    public function test_the_unlock_form_requires_a_password(): void
    {
        $share = Share::factory()->passwordProtected('open-sesame')->create();

        $this->post(route('share.unlock', $share->token), [])
            ->assertSessionHasErrors('password');
    }

    public function test_the_right_password_unlocks_the_share_for_the_session(): void
    {
        $file = File::factory()->withContent('secret')->create(['name' => 'secret.txt']);
        $share = Share::factory()->for($file)->passwordProtected('open-sesame')->create();

        $this->post(route('share.unlock', $share->token), ['password' => 'open-sesame'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('share.show', $share->token));

        $this->get(route('share.show', $share->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('share/Show')
                ->where('file.name', 'secret.txt')
            );

        $response = $this->get(route('share.raw', $share->token))->assertOk();

        $this->assertSame('secret', $this->responseBody($response));
    }

    public function test_unlocking_one_share_does_not_unlock_another(): void
    {
        $first = Share::factory()->for(File::factory()->withContent('one'))->passwordProtected('open-sesame')->create();
        $second = Share::factory()->for(File::factory()->withContent('two'))->passwordProtected('open-sesame')->create();

        $this->post(route('share.unlock', $first->token), ['password' => 'open-sesame'])
            ->assertSessionHasNoErrors();

        $this->get(route('share.raw', $second->token))->assertForbidden();
    }

    public function test_a_view_only_share_can_be_read_but_not_downloaded(): void
    {
        $file = File::factory()->withContent('look only')->create(['name' => 'look.txt']);
        $share = Share::factory()->for($file)->viewOnly()->create();

        $this->get(route('share.show', $share->token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('share/Show')
                ->where('permission', 'view')
            );

        $response = $this->get(route('share.raw', $share->token))->assertOk();
        $this->assertSame('look only', $this->responseBody($response));

        $this->get(route('share.download', $share->token))->assertForbidden();
    }

    /** PNG on purpose, see DownloadTest::test_download_returns_the_bytes_as_an_attachment. */
    public function test_a_download_share_serves_the_file_as_an_attachment(): void
    {
        $file = File::factory()->image()->withContent(FileFactory::png())->create(['name' => 'take.png']);
        $share = Share::factory()->for($file)->create();

        $response = $this->get(route('share.download', $share->token))->assertOk();

        $response->assertDownload('take.png');
        $this->assertSame(FileFactory::png(), $this->responseBody($response));
    }

    public function test_a_shared_folder_can_be_downloaded_as_a_zip(): void
    {
        $folder = File::factory()->folder()->create(['name' => 'album']);
        File::factory()->in($folder)->withContent('1')->create(['name' => 'one.txt']);
        $sub = File::factory()->folder()->in($folder)->create(['name' => 'sub']);
        File::factory()->in($sub)->withContent('2')->create(['name' => 'two.txt']);
        $share = Share::factory()->for($folder)->create();

        $response = $this->get(route('share.download', $share->token))->assertOk();

        $response->assertDownload('album.zip');
        $this->assertSame(['album/one.txt', 'album/sub/two.txt'], $this->zipEntryNames($response));
    }

    public function test_raw_and_download_reach_descendants_of_a_shared_folder(): void
    {
        $folder = File::factory()->folder()->create();
        $child = File::factory()->in($folder)->withContent('child bytes')->create(['name' => 'child.txt']);
        $sub = File::factory()->folder()->in($folder)->create();
        $deep = File::factory()->in($sub)->image()->withContent(FileFactory::png())->create(['name' => 'deep.png']);
        $share = Share::factory()->for($folder)->create();

        $raw = $this->get(route('share.raw', ['token' => $share->token, 'file' => $child->id]))->assertOk();
        $this->assertSame('child bytes', $this->responseBody($raw));

        $raw = $this->get(route('share.raw', ['token' => $share->token, 'file' => $deep->id]))->assertOk();
        $this->assertSame(FileFactory::png(), $this->responseBody($raw));

        $download = $this->get(route('share.download', ['token' => $share->token, 'file' => $deep->id]))->assertOk();
        $download->assertDownload('deep.png');
        $this->assertSame(FileFactory::png(), $this->responseBody($download));
    }

    public function test_raw_and_download_never_leave_the_shared_tree(): void
    {
        $owner = User::factory()->create();

        $folder = File::factory()->folder()->for($owner)->create();
        $trashedChild = File::factory()->in($folder)->trashed()->withContent('trashed')->create();
        $sibling = File::factory()->for($owner)->withContent('same owner, not shared')->create();
        $siblingFolder = File::factory()->folder()->for($owner)->create();
        $inSiblingFolder = File::factory()->in($siblingFolder)->withContent('other folder')->create();
        $foreign = File::factory()->withContent('another user')->create();
        $share = Share::factory()->for($folder)->create();

        foreach ([$trashedChild, $sibling, $inSiblingFolder, $foreign] as $outside) {
            $this->get(route('share.raw', ['token' => $share->token, 'file' => $outside->id]))->assertNotFound();
            $this->get(route('share.download', ['token' => $share->token, 'file' => $outside->id]))->assertNotFound();
            $this->get(route('share.show', ['token' => $share->token, 'folder' => $outside->id]))->assertNotFound();
        }
    }

    public function test_a_single_file_share_does_not_expose_its_siblings(): void
    {
        $folder = File::factory()->folder()->create();
        $shared = File::factory()->in($folder)->withContent('shared')->create();
        $sibling = File::factory()->in($folder)->withContent('private')->create();
        $share = Share::factory()->for($shared)->create();

        $this->get(route('share.raw', ['token' => $share->token, 'file' => $sibling->id]))->assertNotFound();
        $this->get(route('share.raw', ['token' => $share->token, 'file' => $folder->id]))->assertNotFound();
    }

    public function test_raw_is_not_found_for_a_folder(): void
    {
        $folder = File::factory()->folder()->create();
        $share = Share::factory()->for($folder)->create();

        $this->get(route('share.raw', $share->token))->assertNotFound();
    }
}
