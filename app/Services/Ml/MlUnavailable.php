<?php

namespace App\Services\Ml;

use RuntimeException;

/**
 * The ML service cannot be used right now: not configured, not reachable,
 * wrong token, or resting after repeated failures. Nothing about the file.
 */
class MlUnavailable extends RuntimeException {}
