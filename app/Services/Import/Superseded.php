<?php

namespace App\Services\Import;

use RuntimeException;

/** The step lost its ticket: somebody stopped or removed the import, or another worker took over. */
final class Superseded extends RuntimeException {}
