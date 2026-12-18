<?php

namespace App\Http\Controllers\Files;

use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\NameConflict;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\User;
use App\Rules\SafeFileName;
use App\Rules\WritableFolder;
use App\Services\FileActions;
use App\Services\Sharing\FileAccess;
use App\Support\FolderAppearance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create folders, rename, star, move to the trash. Inside a folder shared
 * for editing the new folder is the owner's, and renaming or trashing
 * follows FilePolicy (never the shared item itself; the trash is the
 * owner's).
 */
class ManageController extends Controller
{
    public function __construct(private FileActions $actions) {}

    /**
     * Resolved per call: the service keeps what it read for one request,
     * and a controller instance can outlive a request.
     */
    private function access(): FileAccess
    {
        return app(FileAccess::class);
    }

    public function mkdir(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', new SafeFileName],
            'parent_id' => ['nullable', 'uuid', new WritableFolder],
            // Open the new folder instead of staying where the owner was.
            'open' => ['sometimes', 'boolean'],
            ...FolderAppearance::rules(),
        ]);

        /** @var User $user */
        $user = Auth::user();

        try {
            $folder = $this->actions->mkdir(
                $this->access()->writableFolderOwner($user, $data['parent_id'] ?? null),
                $data['parent_id'] ?? null,
                $data['name'],
                FolderAppearance::from($data),
            );
        } catch (NameConflict) {
            throw $this->nameConflict();
        } catch (InvalidParent) {
            // The folder went to the trash, or the share went, since the
            // request was validated.
            throw ValidationException::withMessages(['parent_id' => __('files.parent_invalid')]);
        }

        return ($data['open'] ?? false)
            ? redirect()->route('files.show', $folder)
            : back();
    }

    /**
     * Rename, star, and a folder's colour and icon. Moving an item is a
     * separate operation with its own checks.
     */
    public function update(Request $request, File $file): RedirectResponse
    {
        $this->authorize('view', $file);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', new SafeFileName],
            'is_starred' => ['sometimes', 'boolean'],
            ...FolderAppearance::rules(),
        ]);

        $appearance = FolderAppearance::from($data);

        // The star is the owner's own mark; name and look may change
        // inside a folder shared for editing.
        if (array_key_exists('is_starred', $data)) {
            $this->authorize('own', $file);
        }

        if (isset($data['name']) || $appearance !== []) {
            $this->authorize('rename', $file);
        }

        if ($appearance !== [] && $file->type !== 'folder') {
            throw ValidationException::withMessages(['color' => __('files.appearance_folders_only')]);
        }

        try {
            $this->actions->update(
                $file,
                isset($data['name']) ? (string) $data['name'] : null,
                array_key_exists('is_starred', $data) ? (bool) $data['is_starred'] : null,
                $appearance,
            );
        } catch (NameConflict) {
            throw $this->nameConflict();
        }

        return back();
    }

    public function destroy(File $file): RedirectResponse
    {
        $this->authorize('delete', $file);
        $file->trashTree();

        return back();
    }

    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:trash,restore,forever'],
            // The browser sends larger selections in parts (files/actions/core.ts).
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['uuid'],
        ]);

        /** @var User $user */
        $user = Auth::user();
        $userId = (int) $user->id;

        match ($data['action']) {
            'trash' => $this->trash($user, $data['ids']),
            'restore' => $this->actions->restore($userId, $data['ids']),
            // Only what is in the trash can be deleted for good; live items
            // among the ids are left alone.
            'forever' => $this->actions->deleteForever($userId, $data['ids'], strict: false),
        };

        return back();
    }

    /**
     * The user's own items as always; items of a folder shared with them
     * for editing one by one, each checked (they go to the owner's trash).
     *
     * @param  list<string>  $ids
     */
    private function trash(User $user, array $ids): void
    {
        $result = $this->actions->trash((int) $user->id, $ids);

        foreach ($result['missing'] as $id) {
            $file = Str::isUuid($id) ? File::query()->find($id) : null;

            if ($file !== null && ! $file->is_trashed && $user->can('delete', $file)) {
                $file->trashTree();
            }
        }
    }

    private function nameConflict(): ValidationException
    {
        return ValidationException::withMessages([
            'name' => __('files.name_conflict'),
        ]);
    }
}
