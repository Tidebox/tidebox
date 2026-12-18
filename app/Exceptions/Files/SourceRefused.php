<?php

namespace App\Exceptions\Files;

use RuntimeException;

/**
 * The tree importer refuses to read, link or remove a source entry: it is
 * no longer the entry its directory listing recorded (it became a symbolic
 * link, another file took its name, a directory on its path was swapped),
 * its real path left the source, or it lies inside the Tidebox store or
 * the application. Only that entry is left out; the run goes on.
 *
 * The message says why, for the import log (an operator tool, English).
 */
class SourceRefused extends RuntimeException {}
