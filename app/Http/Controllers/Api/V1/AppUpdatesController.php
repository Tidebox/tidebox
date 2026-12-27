<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ApiProblem;
use App\Http\Controllers\Controller;
use App\Http\Responses\BlobResponder;
use App\Services\AppReleases;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Over-the-air updates of the Android app: the manifest of the newest
 * release and its APK (published with tidebox:app-release). The app
 * verifies size, SHA-256, package name and signing certificate itself
 * before it installs anything.
 */
class AppUpdatesController extends Controller
{
    public const APK_MIME = 'application/vnd.android.package-archive';

    /**
     * GET /api/v1/app/android/latest?package=: 200 with the manifest of the
     * newest release of that package, 204 when there is none (also for a
     * package this server does not know). Up to 1.6.0 the app sends no
     * package and is the one with the old id.
     */
    public function latest(Request $request, AppReleases $releases): JsonResponse|HttpResponse
    {
        $query = $request->query->all();
        $package = array_key_exists('package', $query) ? $query['package'] : AppReleases::LEGACY_PACKAGE;
        $manifest = is_string($package) ? $releases->latest($package) : null;

        if ($manifest === null) {
            return response()->noContent();
        }

        return response()->json(self::present($manifest));
    }

    /**
     * GET|HEAD /api/v1/app/android/releases/{versionCode}/apk: the bytes, with
     * ranges. A version code belongs to one release, whatever its package.
     */
    public function apk(Request $request, AppReleases $releases, string $versionCode): Response
    {
        $manifest = $releases->find((int) $versionCode);

        if ($manifest === null) {
            throw ApiProblem::notFound('There is no such release.');
        }

        return self::send($request, $releases, $manifest);
    }

    /**
     * The APK of a release as a download, also for the web page.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function send(Request $request, AppReleases $releases, array $manifest): Response
    {
        $disk = Storage::build(['driver' => 'local', 'root' => $releases->androidDirectory(), 'throw' => false]);

        return BlobResponder::make($request, $releases->relativeApkPath($manifest), (string) $manifest['file_name'], [
            'mime' => self::APK_MIME,
            'disposition' => 'attachment',
            'etag' => (string) $manifest['sha256'],
            'lastModified' => self::publishedAt($manifest),
            'disk' => $disk,
        ]);
    }

    /**
     * The manifest as the API shows it.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    public static function present(array $manifest): array
    {
        $notes = is_array($manifest['notes'] ?? null) ? $manifest['notes'] : [];

        return [
            'platform' => AppReleases::PLATFORM_ANDROID,
            'package_name' => (string) $manifest['package_name'],
            'version_code' => (int) $manifest['version_code'],
            'version_name' => (string) $manifest['version_name'],
            'file_name' => (string) $manifest['file_name'],
            'size' => (int) $manifest['size'],
            'sha256' => (string) $manifest['sha256'],
            'min_sdk' => (int) ($manifest['min_sdk'] ?? 1),
            'target_sdk' => (int) ($manifest['target_sdk'] ?? 1),
            'signing_cert_sha256' => (string) $manifest['signing_cert_sha256'],
            'notes' => [
                'it' => (string) ($notes['it'] ?? ''),
                'en' => (string) ($notes['en'] ?? ''),
            ],
            'published_at' => self::publishedAt($manifest)?->format('Y-m-d\TH:i:sP'),
            'apk_url' => '/api/v1/app/android/releases/'.((int) $manifest['version_code']).'/apk',
        ];
    }

    /** @param  array<string, mixed>  $manifest */
    private static function publishedAt(array $manifest): ?CarbonImmutable
    {
        try {
            return is_string($manifest['published_at'] ?? null)
                ? CarbonImmutable::parse($manifest['published_at'])->utc()
                : null;
        } catch (Throwable) {
            return null;
        }
    }
}
