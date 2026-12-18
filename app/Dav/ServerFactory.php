<?php

namespace App\Dav;

use Illuminate\Http\Request;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Sabre\DAV\Auth\Plugin as AuthPlugin;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Server;
use Stringable;
use Throwable;

/**
 * Builds the sabre/dav server for one request: the user's files as the
 * tree, app-password Basic auth, the Tidebox plugin, the filter that
 * keeps OS metadata files (._*, .DS_Store, Office and LibreOffice lock
 * files) out of the tree, WebDAV locks (DAV class 2, so macOS Finder
 * mounts read-write and Office can lock a document) and the plugin that
 * lets MOVE/COPY overwrite a file in place. There is no
 * Browser plugin (no HTML pages under /dav), no version is exposed in
 * headers or error bodies, and exception details never leave the server.
 *
 * LaravelSapi::begin() must have been called for the request first.
 */
class ServerFactory
{
    public function make(Request $request, DavContext $context): Server
    {
        Server::$exposeVersion = false;

        $server = new Server(new Directory($context), new LaravelSapi);

        $server->setBaseUri(rtrim($request->getBaseUrl(), '/').'/dav/');
        $server->debugExceptions = false;
        $server->setLogger(self::logger());

        $backend = new AppPasswordBackend($request->ip(), $request->userAgent());

        $server->addPlugin(new AuthPlugin($backend));
        $server->addPlugin(new TideboxPlugin($context, $backend));

        // Both are asked for the account only after authentication.
        $userId = static fn (): int => $context->userId();

        // Metadata litter goes to tidebox.dav.temp_path, not the tree.
        $server->addPlugin(new TempFilePlugin($userId));

        // LOCK/UNLOCK, "2" in the DAV header, 423 without the lock token.
        $server->addPlugin(new LocksPlugin(new LockBackend($userId)));

        // MOVE/COPY onto an existing file keep the file's identity.
        $server->addPlugin(new OverwritePlugin($context));

        return $server;
    }

    /**
     * sabre logs every exception it answers: client errors (wrong path,
     * failed precondition, sign-in challenge) at INFO, server errors at
     * ERROR or CRITICAL. Only unexpected errors (anything that is not one
     * of sabre's HTTP exceptions) are worth a log entry; they go through the
     * application's exception handler with their trace.
     */
    private static function logger(): AbstractLogger
    {
        return new class extends AbstractLogger
        {
            private const REPORTED = [LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR];

            /**
             * @param  mixed  $level
             * @param  array<string, mixed>  $context
             */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (! in_array($level, self::REPORTED, true)) {
                    return;
                }

                $exception = $context['exception'] ?? null;

                // sabre's own exceptions are deliberate answers (a method no
                // plugin handles, quota exceeded, storage unavailable); the
                // causes worth a report were reported where they occurred
                // (see DavHelper::translate()). What is left are real faults.
                if ($exception instanceof DavException) {
                    return;
                }

                if ($exception instanceof Throwable) {
                    report($exception);

                    return;
                }

                logger()->log((string) $level, 'WebDAV: '.$message, $context);
            }
        };
    }
}
