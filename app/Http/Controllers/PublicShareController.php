<?php

namespace App\Http\Controllers;

use App\Models\File;
use App\Models\Share;
use App\Services\PublicShareAccess;
use App\Services\PublicUploadScope;
use App\Services\ThumbnailGenerator;
use App\Support\PublicZipLimit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** The public page of a share link and its password form. */
class PublicShareController extends Controller
{
    public function __construct(private PublicShareAccess $access, private PublicZipLimit $zipLimit) {}

    public function show(string $token, Request $request): Response
    {
        $share = $this->access->find($token);

        if ($share->isExpired()) {
            return Inertia::render('share/Expired');
        }

        // The shared item was deleted or moved to the trash: there is
        // nothing behind the link, so there is no password to ask for either.
        abort_if($share->file === null || $share->file->is_trashed, 404);

        if ($share->isPasswordProtected() && ! $this->access->isUnlocked($request, $share)) {
            return Inertia::render('share/Password', ['token' => $token]);
        }

        if ($share->isUploadOnly()) {
            return $this->uploadPage($share, $request);
        }

        // Resolved first: a request for an item that is not (or no longer)
        // inside the share is a 404 and never counts as an access. ?file=
        // previews a file, ?folder= lists a folder; an id of the other kind
        // is shown as what it is.
        $current = $this->access->requested($share, $request);

        // Count an access only when landing on the share, not while browsing
        // the folders inside it, previewing its files or when Inertia
        // reloads part of the page.
        if (! $this->isBrowsing($request) && ! $request->headers->has('X-Inertia-Partial-Data')) {
            $this->countAccess($share);
        }

        $listing = $current->isFolder() ? $this->access->children($share, $current) : null;
        $zip = $this->zipState($share, $current, $listing['items'] ?? null);

        return Inertia::render('share/Show', [
            'token' => $token,
            'permission' => $share->permission,
            'file' => $this->access->item($share, $share->file),
            // The folder being listed or the file being previewed (the
            // shared item itself on the landing page).
            'current' => $this->access->item($share, $current),
            'children' => $zip['children'],
            'truncated' => $listing['truncated'] ?? false,
            'listingCap' => PublicShareAccess::LISTING_CAP,
            'breadcrumbs' => $this->access->breadcrumbs($share, $current),
            // A file previewed from a shared folder: its place among the
            // files of its folder, for previous / next.
            'neighbours' => $current->isFolder() ? null : $this->access->neighbours($share, $current),
            // A large image is shown from its mid-size rendition when the
            // server has made one; the original stays one click away.
            'hasRendition' => ! $current->isFolder() && $current->isImage() && $this->hasRendition($current),
            'zipTooLarge' => $zip['current'],
            'zipLimitMessage' => $zip['message'],
        ]);
    }

    /**
     * The drop page of an upload-only link. It never loads the folder's
     * content and never names an item id: only the folder's name (so the
     * visitor knows where their files go), the size limit of one file and
     * until when the link works.
     */
    private function uploadPage(Share $share, Request $request): Response
    {
        $folder = $this->access->uploadFolder($share);

        // A visit of the page (also the Inertia visit after unlocking),
        // not the plain XHR a running upload makes to get a fresh CSRF
        // cookie, nor a partial reload.
        $uploadClientRefresh = $request->ajax() && ! $request->headers->has('X-Inertia');

        if (! $request->headers->has('X-Inertia-Partial-Data') && ! $uploadClientRefresh) {
            $this->countAccess($share);
        }

        return Inertia::render('share/Upload', [
            'token' => $share->token,
            'folder_name' => $folder->name,
            'max_bytes' => PublicUploadScope::maxBytes(),
            'expires_at' => $share->expires_at?->toISOString(),
        ]);
    }

    /** A request for an item below the landing page (folder or file). */
    private function isBrowsing(Request $request): bool
    {
        foreach (['folder', 'file'] as $key) {
            $value = $request->query($key);

            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    private function hasRendition(File $file): bool
    {
        $path = ThumbnailGenerator::renditionPath($file);

        if ($path === null) {
            return false;
        }

        try {
            return File::thumbStorage()->exists($path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * One more visit, as a single atomic UPDATE that leaves the share's
     * updated_at alone (a visit is not a change made by the owner).
     */
    private function countAccess(Share $share): void
    {
        Share::query()->whereKey($share->getKey())->toBase()->increment('access_count');
    }

    /**
     * Which folders on this page are too large to download as a ZIP
     * (tidebox.public_zip_max_bytes): the folder being shown and each
     * sub-folder of its listing, marked with zip_too_large.
     *
     * @param  list<array<string, mixed>>|null  $children
     * @return array{current: bool, message: string|null, children: list<array<string, mixed>>|null}
     */
    private function zipState(Share $share, File $current, ?array $children): array
    {
        if ($share->permission !== 'download' || ! $current->isFolder() || $this->zipLimit->maxBytes() === null) {
            return ['current' => false, 'message' => null, 'children' => $children];
        }

        $oversized = array_flip($this->zipLimit->oversizedChildFolders($current));

        if ($children !== null) {
            $children = array_map(static function (array $child) use ($oversized): array {
                $child['zip_too_large'] = isset($oversized[(string) $child['id']]);

                return $child;
            }, $children);
        }

        $tooLarge = $this->zipLimit->exceeds($current);

        return [
            'current' => $tooLarge,
            'message' => $tooLarge || $oversized !== [] ? $this->zipLimit->message() : null,
            'children' => $children,
        ];
    }

    public function unlock(string $token, Request $request): RedirectResponse
    {
        $share = $this->access->find($token);

        // The owner removed the password (or the link expired) while the
        // form was open: the link page itself says what happens next.
        if (! $share->isPasswordProtected() || $share->isExpired()) {
            return redirect()->route('share.show', $token);
        }

        // Nothing behind the link any more: no password to check.
        abort_if($share->file === null || $share->file->is_trashed, 404);

        $request->validate(['password' => ['required', 'string']]);

        if (! password_verify((string) $request->input('password'), (string) $share->password)) {
            return back()->withErrors(['password' => __('share.wrong_password')]);
        }

        $this->access->unlock($request, $share);

        return redirect()->route('share.show', $token);
    }
}
