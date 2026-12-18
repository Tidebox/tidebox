<?php

namespace App\Http\Controllers\Sharing;

use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\FileGrant;
use App\Models\User;
use App\Services\Sharing\FileGrants;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The owner's side of people sharing, for the "People" tab of the share
 * dialog (JSON): who an item is shared with, the accounts that can be
 * added, and adding, changing and removing a person.
 */
class FileGrantsController extends Controller
{
    public function __construct(private FileGrants $grants) {}

    /** GET /files/{file}/people */
    public function index(File $file): JsonResponse
    {
        $this->authorize('share', $file);

        return response()->json([
            'file' => [
                'id' => $file->id,
                'name' => $file->name,
                'type' => $file->type,
                'is_trashed' => (bool) $file->is_trashed,
            ],
            'grants' => $this->grants->list($file),
        ]);
    }

    /** GET /sharing/people?q=: active accounts to share with. */
    public function candidates(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        /** @var User $user */
        $user = $request->user();

        return response()->json(['users' => $this->grants->candidates($user, (string) ($data['q'] ?? ''))]);
    }

    /** POST /files/{file}/people {user_id, permission} */
    public function store(Request $request, File $file): JsonResponse
    {
        $this->authorize('share', $file);

        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'permission' => ['required', 'string', Rule::in(FileGrant::PERMISSIONS)],
        ]);

        /** @var User $user */
        $user = $request->user();

        $grant = $this->grants->grant($user, $file, (int) $data['user_id'], $data['permission']);

        return response()->json(['grant' => $this->grants->row($grant)], 201);
    }

    /** PATCH /files/{file}/people/{grant} {permission} */
    public function update(Request $request, File $file, string $grant): JsonResponse
    {
        $this->authorize('share', $file);

        $data = $request->validate([
            'permission' => ['required', 'string', Rule::in(FileGrant::PERMISSIONS)],
        ]);

        $row = $this->grantOf($file, $grant);

        return response()->json(['grant' => $this->grants->row($this->grants->update($row, $data['permission']))]);
    }

    /** DELETE /files/{file}/people/{grant} */
    public function destroy(File $file, string $grant): JsonResponse
    {
        $this->authorize('share', $file);

        $this->grants->revoke($this->grantOf($file, $grant));

        return response()->json(['deleted' => strtolower($grant)]);
    }

    private function grantOf(File $file, string $grant): FileGrant
    {
        return FileGrant::query()
            ->whereKey(strtolower($grant))
            ->where('file_id', $file->getKey())
            ->where('owner_id', $file->user_id)
            ->firstOrFail();
    }
}
