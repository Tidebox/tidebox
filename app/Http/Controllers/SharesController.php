<?php

namespace App\Http\Controllers;

use App\Models\File;
use App\Models\Share;
use App\Services\ShareManager;
use App\Services\Sharing\FileGrants;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The owner's side of public links: the Sharing page (which also lists
 * the items shared with people, see Sharing\FileGrantsController), the links of one
 * file (JSON, for the share dialog), and creating, editing and revoking.
 *
 * Writes answer JSON to the share dialog (it sends Accept: application/json)
 * and redirect back for classic Inertia form posts.
 */
class SharesController extends Controller
{
    /**
     * Whether the dialog offers 'upload' links (folders only): visitors get
     * a drop page (pages/share/Upload.vue) and never see the folder.
     */
    public const UPLOAD_LINKS_AVAILABLE = true;

    public function __construct(private ShareManager $shares) {}

    public function index(FileGrants $grants): Response
    {
        $userId = Auth::id();
        $max = max(1, (int) config('tidebox.sharing_list_max', 500));

        $shares = Share::query()
            ->ownedBy($userId)
            ->with('file:id,user_id,parent_id,name,type,mime_type,is_trashed')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($max + 1)
            ->get();

        $truncated = $shares->count() > $max;

        return Inertia::render('sharing/Index', [
            'shares' => $shares->take($max)->map(fn (Share $share) => $this->row($share))->values(),
            'truncated' => $truncated,
            // Links that open today: not expired, file not in the trash.
            'counts' => $this->shares->counts((int) $userId),
            // Items shared with people of this server, with their people.
            'people' => $grants->ownedBy((int) $userId, $max),
        ]);
    }

    /** The links of one file or folder, newest first, for the share dialog. */
    public function forFile(File $file): JsonResponse
    {
        $this->authorize('share', $file);

        $shares = $file->shares()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->each(fn (Share $share) => $share->setRelation('file', $file))
            ->map(fn (Share $share) => $this->row($share))
            ->values();

        return response()->json([
            'file' => [
                'id' => $file->id,
                'name' => $file->name,
                'type' => $file->type,
                'is_trashed' => (bool) $file->is_trashed,
            ],
            'shares' => $shares,
            'upload_available' => self::UPLOAD_LINKS_AVAILABLE && $file->isFolder(),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate(
            ['file_id' => ['required', 'uuid'], ...$this->shares->rules(creating: true)],
            $this->shares->messages(),
        );

        $file = File::find($data['file_id']);

        if ($file === null) {
            throw ValidationException::withMessages(['file_id' => __('sharing.validation.file_missing')]);
        }

        // Only the owner makes public links: never a person it is shared with.
        $this->authorize('share', $file);

        $share = $this->shares->create($file, $data);

        if ($request->wantsJson()) {
            return response()->json(['share' => $this->row($share)], 201);
        }

        return back()->with('flash', ['share' => ['id' => $share->id, 'url' => $share->publicUrl()]]);
    }

    /**
     * Edit a link. Every field is optional: an absent key leaves the value
     * as it is. password sets a new one, remove_password drops it, and
     * expires_at null means "never expires".
     */
    public function update(Request $request, Share $share): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $share);

        $data = $request->validate($this->shares->rules(creating: false), $this->shares->messages());

        $this->shares->update($share, $data, $request->boolean('remove_password'));

        if ($request->wantsJson()) {
            return response()->json(['share' => $this->row($share)]);
        }

        return back();
    }

    public function destroy(Request $request, Share $share): JsonResponse|RedirectResponse
    {
        $this->authorize('delete', $share);

        $this->shares->revoke($share);

        if ($request->wantsJson()) {
            return response()->json(['deleted' => $share->id]);
        }

        return back();
    }

    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['uuid'],
        ]);

        // Links of other users are silently left alone.
        $ids = Share::query()
            ->whereIn('id', $data['ids'])
            ->ownedBy(Auth::id())
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $this->shares->revokeMany($ids);

        return back();
    }

    /**
     * One link as the Sharing page and the share dialog show it.
     *
     * @return array<string, mixed>
     */
    private function row(Share $share): array
    {
        return $this->shares->row($share);
    }
}
