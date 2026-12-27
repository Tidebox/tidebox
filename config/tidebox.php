<?php

/*
|--------------------------------------------------------------------------
| Tidebox configuration contract
|--------------------------------------------------------------------------
|
| Every tidebox.* key the application reads is declared here, so feature
| code only reads config and never needs to edit this file. Sizes are bytes.
|
| Every setting is read from TIDEBOX_<NAME>; the name it had before the
| project was renamed, CLOUDSPACE_<NAME>, is still read when the new one is
| not set, so an existing .env keeps working unchanged.
|
*/

$mib = 1024 * 1024;
$gib = 1024 * $mib;

// TIDEBOX_<name>, else the pre-rename CLOUDSPACE_<name>, else $default.
$env = static fn (string $name, mixed $default = null): mixed => env('TIDEBOX_'.$name, env('CLOUDSPACE_'.$name, $default));

$list = static fn (?string $value): array => array_values(array_filter(
    array_map('trim', explode(',', (string) $value)),
    static fn (string $item): bool => $item !== '',
));

return [

    /*
    |--------------------------------------------------------------------------
    | Blob storage
    |--------------------------------------------------------------------------
    |
    | "disk" is the filesystem disk that holds user files (see the
    | "cloudspace" disk in config/filesystems.php, rooted at TIDEBOX_ROOT; the
    | disk keeps its pre-rename name).
    | "tmp_path" is the scratch directory for uploads being assembled; it must
    | sit on the same filesystem as the blob root so adopting a finished
    | upload is a rename. With "require_store_sentinel" the application
    | refuses to write unless a ".cloudspace-store" file exists in the blob
    | root, which protects against writing into an unmounted mount point.
    |
    */

    'disk' => $env('DISK', 'cloudspace'),

    // TIDEBOX_TMP is accepted as a shorter name for the same setting.
    'tmp_path' => $env('TMP_PATH', $env('TMP', storage_path('app/cloudspace-tmp'))),

    'require_store_sentinel' => (bool) $env('REQUIRE_STORE_SENTINEL', false),

    // Separate disk for generated thumbnails; null keeps them on "disk".
    'thumb_disk' => $env('THUMB_DISK'),

    /*
    |--------------------------------------------------------------------------
    | Quota and free space
    |--------------------------------------------------------------------------
    |
    | "storage_quota" is the server allocation: the bytes Tidebox may use on
    | the disk for every account together (0 disables the limit); the value
    | an admin chooses in Settings > Storage (server_settings) wins over it.
    | An account may also have a personal quota (users.storage_quota, set
    | with tidebox:user --quota); a write is refused when it would exceed
    | either (App\Support\QuotaGuard). With one account the allocation is
    | that account's limit, as before. Writes are also refused when the
    | blob filesystem would drop below "min_free_disk_bytes".
    |
    */

    'storage_quota' => (int) $env('STORAGE_QUOTA', 10 * $gib),

    'min_free_disk_bytes' => (int) $env('MIN_FREE_DISK_BYTES', 2 * $gib),

    /*
    |--------------------------------------------------------------------------
    | Trash and versions
    |--------------------------------------------------------------------------
    |
    | Trashed items are purged after "trash_retention_days". "versions_keep"
    | previous versions are kept per file (0 disables versioning). Writers
    | that save often (editor autosave, WebDAV) create at most one version
    | every "versions_min_interval" seconds.
    |
    */

    'trash_retention_days' => (int) $env('TRASH_RETENTION_DAYS', 30),

    'versions_keep' => (int) $env('VERSIONS_KEEP', 10),

    'versions_min_interval' => (int) $env('VERSIONS_MIN_INTERVAL', 600),

    // Days the change log of the mobile API (GET /api/v1/changes) is kept;
    // an app that has not synchronised for longer lists its folders again.
    'changes_retention_days' => (int) $env('CHANGES_RETENTION_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Account switches and HTTP hardening
    |--------------------------------------------------------------------------
    |
    | Registration and password reset by e-mail are closed by default: admins
    | invite people and make reset links (docs/users.md). "trusted_hosts"
    | holds anchored regular expressions built from the comma-separated host
    | names in TIDEBOX_TRUSTED_HOSTS, ready to be handed to the TrustHosts
    | middleware. "share_base_url" is the public origin used in share links
    | when shares are published on another host.
    |
    */

    'registration' => (bool) $env('REGISTRATION', false),

    /*
    | First run: while no account exists, /setup creates the owner account
    | in the browser, but only for whoever opens it with this secret (the
    | installer writes a random one and prints the link). Empty: no setup
    | page, create the account with php artisan tidebox:user.
    */
    'setup_token' => (string) $env('SETUP_TOKEN', ''),

    // Needs a mail server as well (Settings > E-mail and alerts, or MAIL_*):
    // without one the form stays closed. Also a switch on that page, which
    // wins over this value.
    'password_reset' => (bool) $env('PASSWORD_RESET', false),

    /*
    |--------------------------------------------------------------------------
    | E-mail and alerts (docs/email.md)
    |--------------------------------------------------------------------------
    |
    | Chosen in Settings > E-mail and alerts and laid over these values by
    | App\Services\ServerSettings. "mail_server" is the server saved there;
    | null: the MAIL_* values of the environment, or no e-mail at all.
    | "recipients" empty: the first admin's address. "locale" is the language
    | of the alerts, the one the page was in when it was saved.
    |
    */

    'mail_server' => null,

    'alerts' => [
        'recipients' => [],
        'locale' => null,
        'backup' => true,
        'space' => true,
        // Low is less room than this, or than a tenth of the disk (or of
        // the space given to Tidebox) where that is smaller.
        'low_space_bytes' => (int) round((float) $env('ALERT_LOW_SPACE_GB', 20) * $gib),
    ],

    'trusted_hosts' => array_map(
        static fn (string $host): string => '^'.preg_quote($host).'$',
        $list($env('TRUSTED_HOSTS')),
    ),

    'force_root_url' => (bool) $env('FORCE_ROOT_URL', false),

    // Nonce-based Content-Security-Policy on HTML responses (see
    // App\Http\Middleware\SecurityHeaders). It is never sent while the Vite
    // dev server runs; set TIDEBOX_CSP=false only to debug a violation.
    'csp' => (bool) $env('CSP', true),

    // TIDEBOX_SHARE_URL is accepted as a shorter name for the same setting.
    'share_base_url' => $env('SHARE_BASE_URL', $env('SHARE_URL')),

    /*
    |--------------------------------------------------------------------------
    | Listings, copy and upload limits
    |--------------------------------------------------------------------------
    */

    'listing_max' => (int) $env('LISTING_MAX', 10000),

    'sharing_list_max' => (int) $env('SHARING_LIST_MAX', 500),

    // Copies above either limit run as a queued job instead of in the request.
    'copy_sync_max_bytes' => (int) $env('COPY_SYNC_MAX_BYTES', 512 * $mib),

    'copy_sync_max_nodes' => (int) $env('COPY_SYNC_MAX_NODES', 2000),

    // Chunk size the browser is told to use, and the largest chunk accepted.
    'upload_chunk_size' => (int) $env('UPLOAD_CHUNK_SIZE', 16 * $mib),

    'upload_max_chunk' => (int) $env('UPLOAD_MAX_CHUNK', 32 * $mib),

    // Largest single file accepted (0 = only the quota limits it).
    'upload_max_file_size' => (int) $env('UPLOAD_MAX_FILE_SIZE', 0),

    'upload_session_ttl_hours' => (int) $env('UPLOAD_SESSION_TTL_HOURS', 72),

    'public_upload_max_bytes' => (int) $env('PUBLIC_UPLOAD_MAX_BYTES', 2 * $gib),

    // Bytes one upload link accepts in any 24 hours, every visitor together
    // (0 = no limit of its own; the quota and the free disk still apply).
    'public_upload_daily_bytes' => (int) $env('PUBLIC_UPLOAD_DAILY_BYTES', 10 * $gib),

    'public_zip_max_bytes' => (int) $env('PUBLIC_ZIP_MAX_BYTES', 2 * $gib),

    // Hand file bodies to the web server (X-Accel-Redirect / X-Sendfile).
    'x_sendfile' => (bool) $env('X_SENDFILE', false),

    'editor_max_bytes' => (int) $env('EDITOR_MAX_BYTES', 5 * $mib),

    /*
    |--------------------------------------------------------------------------
    | Thumbnails and media
    |--------------------------------------------------------------------------
    */

    'thumbnails' => [
        'enabled' => (bool) $env('THUMBNAILS', true),
        'size' => (int) $env('THUMBNAIL_SIZE', 480),
        'ffmpeg' => $env('FFMPEG', 'ffmpeg'),
        'pdftoppm' => $env('PDFTOPPM', 'pdftoppm'),
        // Text of PDFs for the duplicate finder (same document, different file).
        'pdftotext' => $env('PDFTOTEXT', 'pdftotext'),
        'timeout' => (int) $env('THUMBNAIL_TIMEOUT', 60),
        'nice' => (int) $env('THUMBNAIL_NICE', 19),
        'queue' => $env('THUMBNAIL_QUEUE', 'thumbs'),
    ],

    'ffprobe' => $env('FFPROBE', 'ffprobe'),

    // Time zone that capture dates without one (most cameras) are read in.
    'media_timezone' => $env('MEDIA_TIMEZONE', 'Europe/Rome'),

    /*
    |--------------------------------------------------------------------------
    | WebDAV
    |--------------------------------------------------------------------------
    */

    'dav' => [
        'enabled' => (bool) $env('DAV', true),
        'temp_path' => $env('DAV_TEMP_PATH'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    |
    | "backup" configures the database dump written by tidebox:backup:
    | where it goes, how many dumps are kept, the marker file the host backup
    | job touches after a successful off-machine run, and after how many
    | hours without that marker the backup counts as stale. "pg_dump" names
    | the pg_dump binary; when empty it is looked up on PATH and in the usual
    | PostgreSQL install folders. "schedule" makes the Laravel scheduler take
    | the nightly dump itself (routes/schedule/backup.php): on in the Docker
    | image, off on bare metal, where root's crontab runs
    | deploy/backup-cloudspace.sh (dump plus off-machine copy) instead.
    |
    */

    'backup' => [
        'path' => $env('BACKUP_PATH', storage_path('app/backups')),
        'keep' => (int) $env('BACKUP_KEEP', 30),
        'external_marker' => $env('BACKUP_EXTERNAL_MARKER'),
        'stale_after_hours' => (int) $env('BACKUP_STALE_AFTER_HOURS', 36),
        'pg_dump' => $env('BACKUP_PG_DUMP'),
        'schedule' => (bool) $env('BACKUP_SCHEDULE', false),

        // Backups made by Tidebox itself (docs/plan/backups.md): restic
        // snapshots of the blob store and the database dump, to the
        // destinations set with tidebox:backup-destination (later in
        // Settings > Backups). "restic" names the binary (PATH when empty
        // or a bare name). "disk_mount" is where the backup disk is
        // mounted (/backup-disk in the Docker image, set by the image),
        // "disk_host" the same disk as the host sees it (TIDEBOX_BACKUP_DISK,
        // shown to people). "time" and "keep_*" are the defaults of the
        // nightly run and its retention; Settings can override them.
        // "work_path" holds the SSH key, the restic cache and the files a
        // run stages; it is left out of the snapshots.
        'restic' => $env('BACKUP_RESTIC', 'restic'),
        'disk_mount' => $env('BACKUP_DISK_MOUNT'),
        'disk_host' => $env('BACKUP_DISK'),
        'work_path' => $env('BACKUP_WORK_PATH', storage_path('app/backup')),
        'time' => (string) $env('BACKUP_TIME', '01:30'),
        'keep_daily' => (int) $env('BACKUP_KEEP_DAILY', 7),
        'keep_weekly' => (int) $env('BACKUP_KEEP_WEEKLY', 4),
        'keep_monthly' => (int) $env('BACKUP_KEEP_MONTHLY', 12),
        // Share of the stored data read back by the weekly check.
        'check_subset' => (string) $env('BACKUP_CHECK_SUBSET', '5%'),
        // A restic command printing nothing for this long is stuck.
        'idle_timeout' => (int) $env('BACKUP_IDLE_TIMEOUT', 7200),
        // Records of past runs are kept this many days.
        'runs_keep_days' => (int) $env('BACKUP_RUNS_KEEP_DAYS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Machine learning (optional)
    |--------------------------------------------------------------------------
    |
    | The tidebox-ml service (ml/, docs/ml.md): search by content, text in
    | pictures, faces. Empty "url" turns every ML feature off and nothing
    | else changes. "token" is the shared secret the service was started
    | with (TIDEBOX_ML_TOKEN on both sides). "tasks" are the tasks this
    | instance may run at all; the owner switches them on and off in
    | Settings > Intelligence. "timeout" bounds one request, in seconds.
    |
    */

    'ml' => [
        // Set by the Docker image: the setup steps of Settings > Intelligence
        // are then the Docker ones (./tidebox ml on), not a virtualenv.
        'docker' => (bool) $env('DOCKER', false),
        'url' => rtrim((string) $env('ML_URL', ''), '/') ?: null,
        'token' => $env('ML_TOKEN'),
        'tasks' => $list($env('ML_TASKS', 'clip,ocr,faces')),
        'timeout' => (int) $env('ML_TIMEOUT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Import of archives
    |--------------------------------------------------------------------------
    |
    | Archives downloaded from other clouds (App\Services\Import). The worker
    | does an import in steps of about "step_seconds", or of "step_media"
    | photos and videos, and lets everything else that waits go first in
    | between, the thumbnails of what it just stored included. An archive
    | with more than "max_entries" files and folders is refused. The list of
    | what an archive held is kept "keep_days" after the end.
    |
    */

    'import' => [
        'step_seconds' => max(5, (int) $env('IMPORT_STEP_SECONDS', 60)),
        'step_media' => max(1, (int) $env('IMPORT_STEP_MEDIA', 200)),
        'max_entries' => max(1, (int) $env('IMPORT_MAX_ENTRIES', 500000)),
        'keep_days' => max(1, (int) $env('IMPORT_KEEP_DAYS', 30)),
    ],

    /*
    |--------------------------------------------------------------------------
    | App releases
    |--------------------------------------------------------------------------
    |
    | Builds of the Android app the server hands out for over-the-air
    | updates (tidebox:app-release, GET /api/v1/app/android/latest).
    | They live outside the user files: <path>/android/<versionCode>/ holds
    | the APK and its manifest.json; the newest "keep" releases of each
    | package are kept. "android_package" is the only package that can be
    | published now. Up to 1.6.0 the app was "app.cloudspace": releases of it
    | already here stay, and only that app gets them as updates; Settings >
    | Connections shows them until the server has the new app.
    | "build_tools" is the Android SDK build-tools folder whose aapt2 and
    | apksigner read the APK at publish time; apksigner runs on the Java of
    | "java_home" (or the java on PATH when empty).
    |
    | "feed" is the public release feed (docs/mobile-api.md, "Release
    | feed") that tidebox:app-fetch reads daily to take new releases by
    | itself: set in the Docker image, empty (off) on bare metal, where the
    | owner publishes with tidebox:app-release. "signing_cert" is the SHA-256
    | of the certificate that signs the official app; a feed release signed
    | with anything else is refused before it is downloaded.
    |
    */

    'app_releases' => [
        'path' => $env('APP_RELEASES_PATH', storage_path('app/app-releases')),
        'keep' => (int) $env('APP_RELEASES_KEEP', 5),
        'android_package' => $env('ANDROID_PACKAGE', 'dev.tidebox.app'),
        'build_tools' => env(
            'TIDEBOX_ANDROID_BUILD_TOOLS',
            rtrim((string) (getenv('ANDROID_HOME') ?: (getenv('HOME') ?: '').'/Android/Sdk'), '/').'/build-tools/37.0.0',
        ),
        'java_home' => $env('JAVA_HOME', getenv('JAVA_HOME') ?: null),
        'feed' => $env('APP_RELEASES_FEED', ''),
        'signing_cert' => $env('APP_RELEASES_SIGNING_CERT', 'da9e61bed50c1670b7293fe5227fe686dcd33407ccf21a3c5a0a561692e0d837'),
    ],

];
