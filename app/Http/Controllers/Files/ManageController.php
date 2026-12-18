<?php

namespace App\Http\Controllers\Files;

use App\Exceptions\Files\NameConflict;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Rules\OwnedFolder;
use App\Rules\SafeFileName;
use App\Services\FileActions;
use App\Support\FolderAppearance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Create folders, rename, star, move to the trash. */
class ManageController extends Controller
{
    public function __construct(private FileActions $actions) {}

    public function mkdir(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', new SafeFileName],
            'parent_id' => ['nullable', 'uuid', new OwnedFolder],
            // Open the new folder instead of staying where the owner was.
            'open' => ['sometimes', 'boolean'],
            ...FolderAppearance::rules(),
        ]);

        try {
            $folder = $this->actions->mkdir(
                (int) Auth::id(),
                $data['parent_id'] ?? null,
                $data['name'],
                FolderAppearance::from($data),
            );
        } catch (NameConflict) {
            throw $this->nameConflict();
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
        $this->authorize('update', $file);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', new SafeFileName],
            'is_starred' => ['sometimes', 'boolean'],
            ...FolderAppearance::rules(),
        ]);

        $appearance = FolderAppearance::from($data);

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
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['uuid'],
        ]);

        $userId = (int) Auth::id();

        match ($data['action']) {
            'trash' => $this->actions->trash($userId, $data['ids']),
            'restore' => $this->actions->restore($userId, $data['ids']),
            // Only what is in the trash can be deleted for good; live items
            // among the ids are left alone.
            'forever' => $this->actions->deleteForever($userId, $data['ids'], strict: false),
        };

        return back();
    }

    private function nameConflict(): ValidationException
    {
        return ValidationException::withMessages([
            'name' => __('files.name_conflict'),
        ]);
    }
}
