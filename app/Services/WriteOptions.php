<?php

namespace App\Services;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * How FileWriter stores content.
 *
 * onConflict says what happens when the folder already has a live item
 * with the name:
 *
 *   fail       NameConflict, nothing is written (the default)
 *   replace    the existing FILE gets the new content as its current one
 *              (its old content becomes a version); identical content is
 *              "unchanged"; an existing FOLDER is a NameConflict
 *              ("type_conflict")
 *   keep_both  the new file is stored as "name (2).ext"
 *   skip       the new content is thrown away and the existing item stays
 */
final readonly class WriteOptions
{
    public const FAIL = 'fail';

    public const REPLACE = 'replace';

    public const KEEP_BOTH = 'keep_both';

    public const SKIP = 'skip';

    public const POLICIES = [self::FAIL, self::REPLACE, self::KEEP_BOTH, self::SKIP];

    public function __construct(
        /** Media type to store; null detects it from the bytes and the name. */
        public ?string $mime = null,
        /** When the content was last modified at its source; null means now. */
        public ?CarbonInterface $modifiedAt = null,
        public string $onConflict = self::FAIL,
        /** A thumbnail already stored on the thumb disk, handed over with the content. */
        public ?string $thumbPath = null,
        /** Bytes the writer announced (Content-Length); a stream of another length is refused. */
        public ?int $expectedSize = null,
        /** The writer saves often (editor, WebDAV); see File::replaceContents(). */
        public bool $coalesce = false,
        /**
         * When a photo or video was taken, for a new file: worked out by a
         * writer of many files before it takes the locks. Null reads it
         * from the content (App\Listeners\SetTakenAt).
         */
        public ?CarbonInterface $takenAt = null,
    ) {
        if (! in_array($onConflict, self::POLICIES, true)) {
            throw new InvalidArgumentException("Unknown conflict policy \"{$onConflict}\".");
        }

        if ($expectedSize !== null && $expectedSize < 0) {
            throw new InvalidArgumentException('The expected size cannot be negative.');
        }
    }

    /** A copy with other values for the given options. */
    public function with(
        ?string $onConflict = null,
        ?string $thumbPath = null,
        ?string $mime = null,
    ): self {
        return new self(
            mime: $mime ?? $this->mime,
            modifiedAt: $this->modifiedAt,
            onConflict: $onConflict ?? $this->onConflict,
            thumbPath: $thumbPath ?? $this->thumbPath,
            expectedSize: $this->expectedSize,
            coalesce: $this->coalesce,
            takenAt: $this->takenAt,
        );
    }
}
