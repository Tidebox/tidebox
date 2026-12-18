<?php

namespace App\Dav;

use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\NameConflict;
use App\Models\File;
use App\Services\FileCopier;
use App\Services\FileTree;
use App\Services\FileWriter;
use App\Services\TreeMover;
use App\Services\WriteOptions;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\MethodNotAllowed;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICopyTarget;
use Sabre\DAV\IMoveTarget;
use Sabre\DAV\INode;
use Sabre\DAV\IProperties;
use Sabre\DAV\IQuota;
use Sabre\DAV\PropPatch;
use Sabre\DAV\Server;

/**
 * A folder of the signed-in user over WebDAV, or the root of their files
 * when $folder is null.
 *
 * Every query is scoped to the user of the DavContext and to live (not
 * trashed) items. Deleting moves to the Tidebox trash. Writes go
 * through the same services as the web application: FileWriter for
 * content, FileTree for folders, renames and moves, FileCopier for copies.
 */
class Directory implements ICopyTarget, IMoveTarget, IProperties, IQuota
{
    /** Rows fetched per query while listing a folder. */
    private const LIST_PAGE = 1000;

    public function __construct(private DavContext $context, private ?File $folder = null) {}

    public function model(): ?File
    {
        return $this->folder;
    }

    // ── ICollection ──────────────────────────────────────────────────────────

    /**
     * The live children, read page by page with only the columns a node
     * needs, so a folder with tens of thousands of items does not have to
     * be loaded into memory at once.
     *
     * @return Generator<int, INode>
     */
    public function getChildren(): Generator
    {
        $rows = $this->childrenQuery()
            ->select(DavHelper::NODE_COLUMNS)
            ->lazyById(self::LIST_PAGE, 'id');

        foreach ($rows as $file) {
            yield $this->nodeFor($file);
        }
    }

    public function getChild($name): INode
    {
        $file = $this->findChild($name);

        if ($file === null) {
            throw new NotFound('File not found: '.(is_string($name) ? $name : ''));
        }

        return $this->nodeFor($file);
    }

    public function childExists($name): bool
    {
        return $this->findChild($name) !== null;
    }

    /**
     * MKCOL: a new folder. An invalid name is 400; a name that is taken
     * (found up front, or taken by a concurrent request at the INSERT) is
     * 405, the answer WebDAV gives for an existing resource.
     */
    public function createDirectory($name): void
    {
        $name = DavHelper::cleanName($name);
        $userId = $this->context->userId();
        $tree = app(FileTree::class);

        DavHelper::translate(function () use ($tree, $userId, $name): void {
            $parent = $this->liveParent($tree, $userId);

            if ($tree->nameTaken($userId, $parent?->id, $name)) {
                throw new MethodNotAllowed('An item with this name already exists.');
            }

            try {
                $tree->guarded(fn () => File::create([
                    'user_id' => $userId,
                    'parent_id' => $parent?->id,
                    'name' => $name,
                    'type' => 'folder',
                ]));
            } catch (NameConflict) {
                throw new MethodNotAllowed('An item with this name already exists.');
            }
        });
    }

    /**
     * A new file in this folder, from the body of a PUT (or the content of
     * a COPY source, or the empty body of a lock-null resource), through
     * FileWriter: the bytes become a complete blob first and are checked
     * (announced length, quota, free disk) before a row points at them,
     * so a truncated or refused upload leaves nothing behind.
     *
     * The name was free when the server looked; if a concurrent request
     * created it meanwhile, its content is replaced (its old content
     * becomes a version), as a PUT on an existing file would do.
     *
     * @param  string  $name
     * @param  resource|string|null  $data
     */
    public function createFile($name, $data = null): ?string
    {
        $name = DavHelper::cleanName($name);
        $userId = $this->context->userId();
        $modifiedAt = $this->context->clientMtime();
        $stream = DavHelper::bodyStream($data);

        // Receiving and hashing a large file takes longer than the default limit.
        @set_time_limit(0);

        try {
            $result = DavHelper::translate(fn () => app(FileWriter::class)->writeStream(
                $userId,
                $this->folder?->id,
                $name,
                $stream,
                new WriteOptions(
                    modifiedAt: $modifiedAt,
                    onConflict: WriteOptions::REPLACE,
                    // Only a PUT announces the size of a file; the empty
                    // body of a LOCK on a new name has none to check.
                    expectedSize: $this->context->expectedBodyLength(),
                    // WebDAV clients save often (see File::replaceContents()).
                    coalesce: true,
                ),
            ));
        } catch (NotFound $e) {
            // The folder was trashed or deleted while the bytes arrived
            // (a folder that took the name meanwhile is a 409 already).
            throw new Conflict('The folder of this file no longer exists.', 0, $e);
        } finally {
            if (! is_resource($data) && is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->context->forgetQuota();

        if ($modifiedAt !== null) {
            $this->context->markMtimeApplied();
        }

        return $result->file->etag();
    }

    // ── INode ────────────────────────────────────────────────────────────────

    public function getName(): string
    {
        return $this->folder?->name ?? '';
    }

    public function setName($name): void
    {
        if ($this->folder === null) {
            throw new Forbidden('The root folder cannot be renamed.');
        }

        $this->folder = NodeOps::rename($this->context, $this->folder, $name);
    }

    public function delete(): void
    {
        if ($this->folder === null) {
            throw new Forbidden('The root folder cannot be deleted.');
        }

        // Soft delete: WebDAV deletions land in the Tidebox trash.
        NodeOps::trash($this->context, $this->folder);
    }

    public function getLastModified(): ?int
    {
        if ($this->folder === null) {
            return null;
        }

        return ($this->folder->modified_at ?? $this->folder->updated_at ?? $this->folder->created_at)?->getTimestamp();
    }

    // ── IMoveTarget ──────────────────────────────────────────────────────────

    /**
     * Move a node of this user into this folder under $targetName, through
     * the file tree (live source and target, no folder into its own
     * subtree, no name clash). An item the client overwrites has already
     * been moved to the trash by the server at this point, unless both are
     * files: then OverwritePlugin handled the request and this is not called.
     */
    public function moveInto($targetName, $sourcePath, INode $sourceNode): bool
    {
        $model = self::modelOf($sourceNode);

        if ($model === null) {
            // Not one of our nodes (or the root): let the server refuse it.
            return false;
        }

        NodeOps::relocate($this->context, $model, $this->folder, $targetName);

        return true;
    }

    // ── ICopyTarget ──────────────────────────────────────────────────────────

    /**
     * Copy a node of this user into this folder under $targetName with
     * FileCopier: the whole copy is checked against the quota and the free
     * disk first, every file gets its own blob, items in the trash are left
     * out, and either everything is copied or nothing is.
     *
     * The root cannot be copied: a copy of everything into a folder inside
     * it would contain itself.
     *
     * A folder copied with a finite Depth (0: the folder alone) is left to
     * sabre's node-by-node copy, which honours the depth and still writes
     * through createDirectory/createFile here.
     */
    public function copyInto($targetName, $sourcePath, INode $sourceNode, int $depth = Server::DEPTH_INFINITY): bool
    {
        if ($sourceNode instanceof Directory && $sourceNode->model() === null) {
            throw new Forbidden('The root folder cannot be copied.');
        }

        if ($sourceNode instanceof Directory && $depth !== Server::DEPTH_INFINITY) {
            return false;
        }

        $model = self::modelOf($sourceNode);

        if ($model === null) {
            return false;
        }

        if ((int) $model->user_id !== $this->context->userId()) {
            throw new NotFound('This item does not exist.');
        }

        $name = DavHelper::cleanName($targetName);
        $userId = $this->context->userId();

        // A large folder takes a while.
        @set_time_limit(0);

        DavHelper::translate(function () use ($model, $name, $userId): void {
            $target = $this->liveParent(app(FileTree::class), $userId);

            // The server trashed an existing item of that name already; a
            // name taken again meanwhile is a conflict, never a silent
            // "name (2)".
            app(FileCopier::class)->copyNode($model, $target, $name, TreeMover::FAIL);
        });

        $this->context->forgetQuota();

        return true;
    }

    // ── IQuota ───────────────────────────────────────────────────────────────

    /**
     * @return array{0: int, 1: int}
     */
    public function getQuotaInfo(): array
    {
        return $this->context->quota();
    }

    // ── IProperties ──────────────────────────────────────────────────────────

    public function propPatch(PropPatch $propPatch): void
    {
        DavHelper::patchProperties($propPatch, $this->folder, $this->context);
    }

    /**
     * @param  array<int, string>  $properties
     * @return array<string, string>
     */
    public function getProperties($properties): array
    {
        return DavHelper::deadProperties(is_array($properties) ? $properties : [], $this->folder);
    }

    // ── Private ──────────────────────────────────────────────────────────────

    /** The row behind one of our nodes, null for the root or a foreign node. */
    private static function modelOf(INode $node): ?File
    {
        return match (true) {
            $node instanceof FileNode => $node->model(),
            $node instanceof Directory => $node->model(),
            default => null,
        };
    }

    /**
     * This folder as it is now (null for the root).
     *
     * @throws Conflict when it was trashed or deleted since the request began
     */
    private function liveParent(FileTree $tree, int $userId): ?File
    {
        try {
            return $tree->resolveFolder($this->folder?->id, $userId);
        } catch (InvalidParent $e) {
            throw new Conflict('This folder no longer exists.', 0, $e);
        }
    }

    private function nodeFor(File $file): INode
    {
        return $file->isFolder()
            ? new Directory($this->context, $file)
            : new FileNode($this->context, $file);
    }

    /**
     * The live child with this name, looked up as sent and in NFC through
     * the (user_id, parent_id, name) index.
     */
    private function findChild(mixed $name): ?File
    {
        $names = DavHelper::lookupNames($name);

        if ($names === []) {
            return null;
        }

        $rows = $this->childrenQuery()
            ->select(DavHelper::NODE_COLUMNS)
            ->whereIn('name', $names)
            ->limit(count($names))
            ->get();

        return DavHelper::pickByName($rows, (string) $name);
    }

    private function childrenQuery(): Builder
    {
        return File::query()
            ->where('user_id', $this->context->userId())
            ->where('parent_id', $this->folder?->id)
            ->notTrashed();
    }
}
