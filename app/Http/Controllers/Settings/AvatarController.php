<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Responses\ThumbnailResponder;
use App\Models\File;
use App\Services\Avatars;
use App\Support\AvatarAppearance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The owner's avatar (App\Services\Avatars): icon and colour, an uploaded
 * picture, or one of their photos. The picker is a dialog reachable from
 * the account menu and from Settings > Profile.
 */
class AvatarController extends Controller
{
    /** Photos shown per page in the picker. */
    private const PHOTOS_PER_PAGE = 60;

    public function __construct(private Avatars $avatars) {}

    /** The stored picture; the URL is versioned, so it is cached for good. */
    public function image(Request $request): Response
    {
        $user = $request->user();
        $image = $this->avatars->image($user);

        abort_if($image === null, 404);

        $current = $request->query('v') === (string) $user->avatar_image_at?->getTimestamp();

        return response($image['bytes'], 200, [
            'Content-Type' => $image['mime'],
            'Content-Disposition' => 'inline; filename="avatar"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $current ? ThumbnailResponder::IMMUTABLE : 'private, no-cache',
        ]);
    }

    /** Icon and colour: the picture, if any, is removed. */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(AvatarAppearance::rules());

        $this->avatars->setAppearance($request->user(), $data['icon'] ?? null, $data['color'] ?? null);

        return $this->saved();
    }

    /** An uploaded picture. */
    public function upload(Request $request): RedirectResponse
    {
        $request->validate([
            'image' => ['required', 'file', 'image', 'max:'.Avatars::MAX_UPLOAD_KB],
        ]);

        $this->avatars->setImage($request->user(), (string) $request->file('image')->get());

        return $this->saved();
    }

    /** One of the owner's photos. */
    public function fromFile(Request $request): RedirectResponse
    {
        $data = $request->validate(['file' => ['required', 'uuid']]);

        $file = File::query()
            ->where('user_id', $request->user()->id)
            ->where('type', 'file')
            ->notTrashed()
            ->findOrFail($data['file']);

        $this->avatars->setImage($request->user(), $this->avatars->bytesOf($file), 'file');

        return $this->saved();
    }

    /** The owner's images with a thumbnail, newest first (the picker's photo tab). */
    public function photos(Request $request): JsonResponse
    {
        $page = File::query()
            ->where('user_id', $request->user()->id)
            ->images()
            ->notTrashed()
            ->where(fn ($query) => $query->whereNotNull('thumb_path')
                ->orWhere('size', '<=', File::THUMB_FALLBACK_MAX_BYTES))
            ->orderByRaw('COALESCE(taken_at, modified_at, created_at) DESC')
            ->orderBy('id')
            ->simplePaginate(self::PHOTOS_PER_PAGE, ['id', 'name', 'mime_type', 'size', 'disk_path', 'thumb_path', 'type']);

        return response()->json([
            'items' => collect($page->items())->map(fn (File $file): array => [
                'id' => $file->id,
                'name' => $file->name,
                'thumb' => $file->thumbUrl(),
            ])->filter(fn (array $item): bool => $item['thumb'] !== null)->values(),
            'next' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ]);
    }

    private function saved(): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('settings.avatar.saved')]);

        return back();
    }
}
