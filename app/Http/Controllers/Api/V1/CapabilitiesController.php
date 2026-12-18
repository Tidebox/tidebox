<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\FileItem;
use App\Models\Device;
use App\Models\Share;
use App\Services\FileChangeLog;
use App\Services\FileSearch;
use App\Services\FileTree;
use App\Services\Ml\MlClient;
use App\Services\Ml\MlTasks;
use App\Services\QuickLogin;
use App\Services\TreeMover;
use App\Services\UploadSessionService;
use App\Services\WriteOptions;
use App\Support\FileKind;
use App\Support\FileName;
use App\Support\QuotaGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * GET /api/v1/capabilities: what this server offers, with or without a
 * token (the app reads it right after scanning the pairing QR code).
 * Nothing in it is specific to an account except limits.storage_quota,
 * which with a valid device token is that account's effective limit
 * (without one, 0).
 */
class CapabilitiesController extends Controller
{
    public function __invoke(Request $request, UploadSessionService $uploads, MlClient $ml): JsonResponse
    {
        return response()->json([
            'api_version' => MeController::API_VERSION,
            'api_revision' => MeController::API_REVISION,
            'server' => [
                'name' => (string) config('app.name'),
                'version' => (string) config('app.version'),
                'base_url' => rtrim(url('/'), '/'),
                'time' => FileItem::date(now()),
            ],
            'features' => [
                'files' => true,
                'uploads' => Route::has('api.v1.uploads.store'),
                'changes' => true,
                'lookup' => true,
                'versions' => true,
                'shares' => true,
                'upload_links' => true,
                'albums' => true,
                'photos' => true,
                // Photo metadata fields, places, map, automatic albums (docs/photo-metadata.md).
                'photo_metadata' => true,
                // The same fields on every FileItem of a photo or video (folders, search, files/{id}, ...).
                'file_media_metadata' => true,
                // color and icon of folders on every FileItem, POST folders and PATCH files.
                'folder_appearance' => true,
                // folders/{id}/children?media=hide: the Files view without photos
                // and videos, with hidden_media (how many were left out).
                'files_without_media' => true,
                // GET|PUT appearance: the theme of the account, shared with the web app.
                'appearance_sync' => true,
                // GET app/android/latest and the APK (over-the-air updates of the app).
                'app_updates' => true,
                'signed_links' => true,
                'device_settings' => true,
                // GET photos/search?q= (search by content, optional ML service); its
                // state says whether this account can use it right now.
                'photo_content_search' => true,
                // GET files/{id}/text (text read in a picture, ML task "ocr"); the
                // file search (GET search) also matches that text.
                'picture_text' => true,
                // People (rev 3): faces grouped by person, ML task "faces". True when
                // this server can run the task; GET people says whether the owner
                // switched it on (state ok or off).
                'people' => $ml->configured() && in_array(MlTasks::FACES, MlTasks::allowed(), true),
                // Photo cleanup (rev 3): bursts and similar shots with the shot to
                // keep (GET photos/bursts); needs no ML service.
                'photo_cleanup' => true,
                // People sharing: GET shared, and the file endpoints reach what
                // other accounts shared with this one (owner, can, permission
                // on those items; 403 permission_denied).
                'people_sharing' => true,
                'quick_login' => QuickLogin::enabled(),
                // A disabled account answers 403 account_disabled (temporary:
                // keep the token), never 401.
                'account_disabled_error' => true,
                'webdav' => (bool) config('tidebox.dav.enabled', true) && Route::has('dav'),
            ],
            'limits' => [
                'page_size_default' => FoldersController::PAGE_DEFAULT,
                'page_size_max' => FoldersController::PAGE_MAX,
                'search_page_size_max' => SearchController::SEARCH_PAGE_MAX,
                'bulk_ids_max' => 1000,
                'lookup_max' => LookupController::MAX_ITEMS,
                'changes_page_max' => ChangesController::PAGE_MAX,
                'changes_retention_days' => FileChangeLog::retentionDays(),
                'name_max_length' => FileName::MAX_LENGTH,
                'path_segments_max' => FileTree::MAX_PATH_SEGMENTS,
                'upload' => [
                    'chunk_size' => $uploads->chunkSize(),
                    'max_chunk' => $uploads->maxChunk(),
                    'max_file_size' => max(0, (int) config('tidebox.upload_max_file_size')),
                    'max_open_sessions' => UploadSessionService::MAX_OPEN_SESSIONS,
                    'session_ttl_hours' => max(1, (int) config('tidebox.upload_session_ttl_hours')),
                ],
                'storage_quota' => self::storageQuota($request),
                'versions_keep' => max(0, (int) config('tidebox.versions_keep')),
                'trash_retention_days' => max(0, (int) config('tidebox.trash_retention_days')),
                'signed_link_ttl_max' => LinksController::TTL_MAX,
            ],
            'conflict_policies' => [
                'upload' => WriteOptions::POLICIES,
                'move' => self::withoutAlias(TreeMover::POLICIES),
                'copy' => self::withoutAlias(TreeMover::POLICIES),
                'file_in_merge' => self::withoutAlias(TreeMover::FILE_POLICIES),
            ],
            'search' => [
                'types' => FileKind::all(),
                'dates' => FileSearch::DATES,
                'sizes' => array_keys(FileSearch::SIZES),
                'sorts' => FileSearch::SORTS,
            ],
            'share_permissions' => Share::PERMISSIONS,
        ]);
    }

    /**
     * The policies without "rename", the older name of keep_both.
     *
     * @param  list<string>  $policies
     * @return list<string>
     */
    private static function withoutAlias(array $policies): array
    {
        return array_values(array_filter($policies, fn (string $policy) => $policy !== 'rename'));
    }

    /**
     * limits.storage_quota: with a valid device token the account's
     * effective limit (QuotaGuard::limit: its personal quota or what the
     * server allocation leaves it, whichever is smaller; 0 = no limit).
     * Without one (anyone may call this endpoint) 0: nothing about the
     * server's space is told to a stranger; the app reads its figure with
     * its token, or from GET /api/v1/storage.
     */
    private static function storageQuota(Request $request): int
    {
        $device = Device::findByToken($request->bearerToken());

        if ($device === null || $device->isRevoked()) {
            return 0;
        }

        return QuotaGuard::limit((int) $device->user_id);
    }
}
