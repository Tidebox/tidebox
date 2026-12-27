<?php

namespace App\Services\Import;

use RuntimeException;

/** The scratch directory took no more bytes: a full disk, never the archive's fault. */
final class ScratchFull extends RuntimeException {}
