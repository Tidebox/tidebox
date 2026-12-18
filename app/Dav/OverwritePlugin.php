<?php

namespace App\Dav;

use App\Exceptions\Files\InvalidSource;
use App\Models\File;
use App\Services\FileCopier;
use App\Services\FileTree;
use App\Services\FileWriter;
use App\Services\TreeMover;
use App\Services\WriteOptions;
use Illuminate\Support\Collection;
use LogicException;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\INode;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

use function Sabre\Uri\split;

/**
 * MOVE and COPY onto an existing file keep that file's identity.
 *
 * sabre answers "Overwrite: T" by deleting the destination and then moving
 * or copying the source into its place. For Tidebox that would put the
 * destination in the trash and leave a new row behind: its public links,
 * its star and its version history would stay with the trashed row. Many
 * editors save exactly this way (write "report.tmp", then MOVE it over
 * "report.docx"), so every save would break the file's links.
 *
 * When source and destination are both files and the destination exists,
 * this plugin handles the request itself, before the core plugin, and
 * emits the same events the core plugin emits:
 *
 *  - MOVE: the destination takes over the source's blob (no bytes are
 *    copied), its previous content becomes a version, the source's own
 *    versions and links follow, and the source row goes away
 *    (FileTree::overwrite());
 *  - COPY: the source's content is copied into a new blob that becomes the
 *    destination's content (FileCopier, "replace"), with the quota and
 *    free-disk checks of every copy.
 *
 * The destination keeps its id, name, folder, star, links and history.
 *
 * Everything else keeps sabre's behaviour: a destination that does not
 * exist, a folder on either side (MOVE folder onto folder trashes the old
 * destination), "Overwrite: F" onto an existing name (412). Two guards are
 * added in front of it, because sabre trashes the destination before it
 * finds out that the operation cannot succeed:
 *
 *  - the root cannot be moved or copied (403), and a destination inside
 *    the source folder is a 409 (sabre compares the paths as sent, which
 *    two Unicode spellings of one name can get past);
 *  - a COPY over an existing item is refused up front (507) when the copy
 *    cannot fit the quota or the disk.
 *
 * Must be re-checked against CorePlugin::httpMove()/httpCopy() when
 * sabre/dav is upgraded.
 */
class OverwritePlugin extends ServerPlugin
{
    /** Before the core plugin (100). */
    public const PRIORITY = 90;

    private ?Server $server = null;

    public function __construct(private readonly DavContext $context) {}

    public function initialize(Server $server): void
    {
        $this->server = $server;

        $server->on('method:MOVE', [$this, 'httpMove'], self::PRIORITY);
        $server->on('method:COPY', [$this, 'httpCopy'], self::PRIORITY);
    }

    public function getPluginName(): string
    {
        return 'tidebox-overwrite';
    }

    /**
     * @return array{name: string, description: string, link: string|null}
     */
    public function getPluginInfo(): array
    {
        return [
            'name' => $this->getPluginName(),
            'description' => 'MOVE and COPY onto an existing file keep that file\'s identity.',
            'link' => null,
        ];
    }

    public function httpMove(RequestInterface $request, ResponseInterface $response): ?bool
    {
        $parts = $this->inspect($request);

        if ($parts === null) {
            return null;
        }

        ['path' => $path, 'destination' => $destination, 'source' => $source, 'target' => $target] = $parts;

        if ($this->sameItem($source, $target)) {
            // Two spellings of one name (NFC and NFD): the item already is
            // where the client wants it. sabre would trash it first.
            return $this->done($response);
        }

        if (! $source instanceof FileNode || ! $target instanceof FileNode) {
            return null;
        }

        $server = $this->server();

        if (! $server->emit('beforeUnbind', [$destination])
            || ! $server->emit('beforeUnbind', [$path])
            || ! $server->emit('beforeBind', [$destination])
            || ! $server->emit('beforeMove', [$path, $destination])) {
            return false;
        }

        $this->moveOnto($source->model(), $target->model());

        $server->tree->markDirty(split($path)[0]);
        $server->tree->markDirty(split($destination)[0]);
        $this->context->forgetQuota();

        // The order of CorePlugin::httpMove(): the overwritten destination,
        // then the move itself.
        $server->emit('afterUnbind', [$destination]);
        $server->emit('afterMove', [$path, $destination]);
        $server->emit('afterUnbind', [$path]);
        $server->emit('afterBind', [$destination]);

        return $this->done($response);
    }

    public function httpCopy(RequestInterface $request, ResponseInterface $response): ?bool
    {
        $parts = $this->inspect($request);

        if ($parts === null) {
            return null;
        }

        ['path' => $path, 'destination' => $destination, 'source' => $source, 'target' => $target] = $parts;

        if ($this->sameItem($source, $target)) {
            // A copy of an item onto itself changes nothing.
            return $this->done($response);
        }

        if (! $source instanceof FileNode || ! $target instanceof FileNode) {
            // sabre trashes the destination and then copies: refuse first
            // what cannot fit, so the destination is not trashed for nothing.
            $this->assertCopyFits($source);

            return null;
        }

        $server = $this->server();

        if (! $server->emit('beforeBind', [$destination])
            || ! $server->emit('beforeCopy', [$path, $destination])
            || ! $server->emit('beforeUnbind', [$destination])) {
            return false;
        }

        $this->copyOnto($source->model(), $target->model());

        $server->tree->markDirty(split($destination)[0]);
        $this->context->forgetQuota();

        $server->emit('afterCopy', [$path, $destination]);
        $server->emit('afterBind', [$destination]);

        return $this->done($response);
    }

    /**
     * The parts of a MOVE or COPY whose destination exists, or null when
     * it does not (sabre handles that alone). Runs sabre's own checks
     * first (Destination header, Overwrite T/F with 412, same path,
     * destination inside the source path), then the guards described above.
     *
     * @return array{path: string, destination: string, source: INode, target: INode}|null
     */
    private function inspect(RequestInterface $request): ?array
    {
        $server = $this->server();
        $path = $request->getPath();

        if (trim($path, '/') === '') {
            throw new Forbidden('The root folder cannot be moved or copied.');
        }

        $info = $server->getCopyAndMoveInfo($request);

        if (! $info['destinationExists']) {
            return null;
        }

        $source = $server->tree->getNodeForPath($path);
        $target = $info['destinationNode'];

        if (! $target instanceof INode) {
            return null;
        }

        $sourceModel = self::modelOf($source);
        $targetModel = self::modelOf($target);

        if ($targetModel === null && $target instanceof Directory) {
            throw new Forbidden('The root folder cannot be overwritten.');
        }

        if ($sourceModel !== null && $targetModel !== null && $sourceModel->isFolder()
            && ! $sourceModel->is($targetModel)
            && app(FileTree::class)->isSelfOrDescendant((string) $targetModel->id, (string) $sourceModel->id)) {
            throw new Conflict('The destination may not be part of the same subtree as the source.');
        }

        return [
            'path' => $path,
            'destination' => (string) $info['destination'],
            'source' => $source,
            'target' => $target,
        ];
    }

    /**
     * MOVE file onto file: the destination takes over the source's content.
     */
    private function moveOnto(File $source, File $target): void
    {
        $this->assertOwned($source);
        $this->assertOwned($target);

        DavHelper::translate(function () use ($source, $target): void {
            $source = $this->withBlob($source);

            app(FileTree::class)->overwrite($source, $target);
        });
    }

    /**
     * COPY file onto file: a copy of the source's content becomes the
     * destination's content.
     */
    private function copyOnto(File $source, File $target): void
    {
        $this->assertOwned($source);
        $this->assertOwned($target);

        // A large file takes a while to copy.
        @set_time_limit(0);

        DavHelper::translate(function () use ($source, $target): void {
            $userId = $this->context->userId();
            $source = $this->fresh($source);
            $target = $this->fresh($target);

            if ($source->disk_path === null || $source->disk_path === '') {
                // An empty file without a blob: the destination becomes empty.
                $this->writeEmpty($target, $source);

                return;
            }

            if ($source->disk_path === $target->disk_path) {
                // (Damaged data) both rows hold one blob: the content is the same.
                return;
            }

            $folder = app(FileTree::class)->resolveFolder($target->parent_id, $userId);

            app(FileCopier::class)->copyNode($source, $folder, (string) $target->name, TreeMover::REPLACE);
        });
    }

    /**
     * Refuse a COPY over an existing item that cannot fit the quota or the
     * disk, before sabre trashes that item.
     */
    private function assertCopyFits(INode $source): void
    {
        $model = self::modelOf($source);

        if ($model === null) {
            return;
        }

        $copier = app(FileCopier::class);
        $estimate = $copier->estimate(new Collection([$model]));

        DavHelper::translate(fn () => $copier->assertFits($this->context->userId(), $estimate['bytes']));
    }

    /**
     * The file as it is now, with a blob: an empty file that never got one
     * gets an empty blob first, so its (empty) content can be handed over.
     */
    private function withBlob(File $file): File
    {
        $file = $this->fresh($file);

        if ($file->disk_path !== null && $file->disk_path !== '') {
            return $file;
        }

        return $this->writeEmpty($file, $file);
    }

    /**
     * Make $file empty, through FileWriter (its previous content, if any,
     * becomes a version), carrying over the type and date of $like.
     */
    private function writeEmpty(File $file, File $like): File
    {
        $stream = fopen('php://memory', 'r+b');

        if ($stream === false) {
            throw new DavException('Cannot open an in-memory stream.');
        }

        try {
            $result = app(FileWriter::class)->overwrite($file, $stream, new WriteOptions(
                mime: $like->mime_type,
                modifiedAt: $like->modified_at,
                expectedSize: 0,
                coalesce: (bool) $like->coalescable,
            ));
        } finally {
            fclose($stream);
        }

        return $result->file;
    }

    /**
     * The live row of the signed-in user.
     *
     * @throws InvalidSource
     */
    private function fresh(File $file): File
    {
        return File::query()
            ->whereKey($file->getKey())
            ->where('user_id', $this->context->userId())
            ->where('type', 'file')
            ->notTrashed()
            ->first() ?? throw new InvalidSource;
    }

    private function assertOwned(File $file): void
    {
        if ((int) $file->user_id !== $this->context->userId()) {
            throw new NotFound('This item does not exist.');
        }
    }

    /** Whether both nodes are the same row (one name in two Unicode spellings). */
    private function sameItem(INode $source, INode $target): bool
    {
        $a = self::modelOf($source);
        $b = self::modelOf($target);

        return $a !== null && $b !== null && $a->is($b);
    }

    /** The row behind one of our nodes, null for the root or a foreign node. */
    private static function modelOf(INode $node): ?File
    {
        return match (true) {
            $node instanceof FileNode => $node->model(),
            $node instanceof Directory => $node->model(),
            default => null,
        };
    }

    /** 204 No Content: an existing resource was overwritten. */
    private function done(ResponseInterface $response): bool
    {
        $response->setHeader('Content-Length', '0');
        $response->setStatus(204);

        // Handled: the core plugin does not run.
        return false;
    }

    private function server(): Server
    {
        return $this->server ?? throw new LogicException('The plugin was not initialized.');
    }
}
