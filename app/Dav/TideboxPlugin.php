<?php

namespace App\Dav;

use App\Support\InlineSafety;
use Sabre\DAV\Exception\NotAuthenticated;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICollection;
use Sabre\DAV\IFile;
use Sabre\DAV\INode;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Tidebox's additions to the sabre/dav server:
 *
 *  - after authentication, the signed-in account goes into the DavContext
 *    the nodes read it from;
 *  - GET and HEAD of a file carry "nosniff", and every type that is not on
 *    the safe inline list is sent as an attachment with a sandbox CSP
 *    (sabre adds none of this; without it a browser pointed at
 *    /dav/page.html would render uploaded HTML in the application's
 *    origin, with the owner's session);
 *  - GET of a folder answers a short plain-text note instead of 501;
 *  - a PUT that carried X-OC-Mtime and had it applied answers
 *    "X-OC-MTime: accepted" (what ownCloud-style clients such as rclone
 *    look for before they trust the server with modification times);
 *  - a PUT body is always streamed straight into the blob store (see
 *    streamFinderBody()).
 */
class TideboxPlugin extends ServerPlugin
{
    private ?Server $server = null;

    public function __construct(
        private readonly DavContext $context,
        private readonly AppPasswordBackend $auth,
    ) {}

    public function initialize(Server $server): void
    {
        $this->server = $server;

        // The Auth plugin runs at priority 10 and throws when nobody signed in.
        $server->on('beforeMethod:*', [$this, 'rememberUser'], 20);

        // Before the core plugin's PUT handler (priority 100).
        $server->on('method:PUT', [$this, 'streamFinderBody'], 50);

        // After the core plugin (priority 100), which handles files only.
        $server->on('method:GET', [$this, 'collectionGet'], 200);

        $server->on('afterMethod:GET', [$this, 'safeDownloadHeaders']);
        $server->on('afterMethod:HEAD', [$this, 'safeDownloadHeaders']);

        $server->on('afterCreateFile', [$this, 'mtimeAccepted']);
        $server->on('afterWriteContent', [$this, 'mtimeAccepted']);
    }

    public function getPluginName(): string
    {
        return 'tidebox';
    }

    /**
     * @return array{name: string, description: string, link: string|null}
     */
    public function getPluginInfo(): array
    {
        return [
            'name' => $this->getPluginName(),
            'description' => 'Tidebox accounts, safe downloads and modification times.',
            'link' => null,
        ];
    }

    /**
     * @throws NotAuthenticated
     */
    public function rememberUser(RequestInterface $request, ResponseInterface $response): void
    {
        if ($this->context->hasUser()) {
            return;
        }

        $user = $this->auth->user();

        if ($user === null) {
            throw new NotAuthenticated('No account is signed in.');
        }

        $this->context->setUser($user);
    }

    /**
     * GET of a folder: a plain-text note (200). Browsers and some clients
     * probe folders with GET; sabre would answer 501.
     */
    public function collectionGet(RequestInterface $request, ResponseInterface $response): ?bool
    {
        $node = $this->nodeFor($request->getPath());

        if (! $node instanceof ICollection) {
            return null;
        }

        $body = __('dav.collection')."\n";
        $isHead = $request->getHeader('X-Sabre-Original-Method') === 'HEAD';

        $response->setStatus(200);
        $response->setHeader('Content-Type', 'text/plain; charset=utf-8');
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        $response->setHeader('Content-Length', (string) strlen($body));
        $response->setBody($isHead ? '' : $body);

        return false;
    }

    /**
     * nosniff on every file download, and attachment + sandbox for every
     * type a browser could run or render as a document.
     */
    public function safeDownloadHeaders(RequestInterface $request, ResponseInterface $response): void
    {
        $status = (int) $response->getStatus();

        if ($status !== 200 && $status !== 206) {
            return;
        }

        $node = $this->nodeFor($request->getPath());

        if (! $node instanceof IFile) {
            return;
        }

        $headers = InlineSafety::forDownloadClient($node->getContentType(), $node->getName());

        foreach ($headers as $name => $value) {
            $response->setHeader($name, $value);
        }

        $response->setHeader('Accept-Ranges', 'bytes');

        // sabre leaves Content-Length out for an empty file.
        if ($status === 200 && ! $response->hasHeader('Content-Length') && $node->getSize() === 0) {
            $response->setHeader('Content-Length', '0');
        }
    }

    /**
     * macOS Finder sends a chunked body with the size announced in
     * X-Expected-Entity-Length. sabre answers that header by copying the
     * whole body into a php://temp stream first (to check that it is not
     * empty), unbounded and outside the blob store's byte limits: a large
     * or endless body would fill the system's temporary directory.
     *
     * The header is taken off the request sabre sees, so the body is
     * streamed into the store like any other. The protection sabre wanted
     * stays: the nodes read the announced size from the original request
     * (DavContext::expectedBodyLength()), and a body that is empty or
     * shorter is refused with 400 and stores nothing.
     */
    public function streamFinderBody(RequestInterface $request, ResponseInterface $response): void
    {
        $request->removeHeader('X-Expected-Entity-Length');
    }

    public function mtimeAccepted(): void
    {
        if ($this->context->mtimeApplied()) {
            $this->server?->httpResponse->setHeader('X-OC-MTime', 'accepted');
        }
    }

    private function nodeFor(string $path): ?INode
    {
        if ($this->server === null) {
            return null;
        }

        try {
            return $this->server->tree->getNodeForPath($path);
        } catch (NotFound) {
            return null;
        }
    }
}
