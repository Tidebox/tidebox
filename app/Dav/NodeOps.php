<?php

namespace App\Dav;

use App\Models\File;
use App\Services\FileTree;
use Sabre\DAV\Exception;
use Sabre\DAV\Exception\NotFound;

/**
 * Tree changes shared by Directory and FileNode: rename, move and trash,
 * always through the file tree service (live rows of the signed-in user
 * only, cycle check, name normalisation, unique-name guard), never with a
 * bare update of the row.
 */
final class NodeOps
{
    /**
     * Rename a node in its folder.
     *
     * @throws Exception
     */
    public static function rename(DavContext $context, File $model, mixed $name): File
    {
        self::assertOwned($context, $model);

        $name = DavHelper::cleanName($name);

        return DavHelper::translate(function () use ($context, $model, $name): File {
            $parent = null;

            if ($model->parent_id !== null) {
                $parent = File::query()
                    ->whereKey($model->parent_id)
                    ->where('user_id', $context->userId())
                    ->first() ?? throw new NotFound('The folder of this item no longer exists.');
            }

            return app(FileTree::class)->relocate($model, $parent, $name);
        });
    }

    /**
     * Move a node into $target (null = the root) under $name.
     *
     * @throws Exception
     */
    public static function relocate(DavContext $context, File $model, ?File $target, mixed $name): File
    {
        self::assertOwned($context, $model);

        if ($target !== null) {
            self::assertOwned($context, $target);
        }

        $name = DavHelper::cleanName($name);

        return DavHelper::translate(
            fn (): File => app(FileTree::class)->relocate($model, $target, $name),
        );
    }

    /**
     * Move a node and everything below it to the Tidebox trash, where
     * it can be restored from.
     *
     * @throws NotFound when it is no longer a live item of the user
     */
    public static function trash(DavContext $context, File $model): void
    {
        self::assertOwned($context, $model);

        $row = File::query()
            ->whereKey($model->getKey())
            ->where('user_id', $context->userId())
            ->notTrashed()
            ->first();

        if ($row === null) {
            throw new NotFound('This item no longer exists.');
        }

        $row->trashTree();
    }

    /** A node of another account is never touched (it cannot be reached; this is the last guard). */
    private static function assertOwned(DavContext $context, File $model): void
    {
        if ((int) $model->user_id !== $context->userId()) {
            throw new NotFound('This item does not exist.');
        }
    }
}
