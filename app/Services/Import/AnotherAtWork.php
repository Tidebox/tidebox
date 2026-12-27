<?php

namespace App\Services\Import;

use RuntimeException;

/** Another import of the same account is being worked on: this one has to wait for its turn. */
final class AnotherAtWork extends RuntimeException {}
