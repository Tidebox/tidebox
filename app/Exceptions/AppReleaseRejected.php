<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An APK that tidebox:app-release refuses to publish (wrong package, a
 * version that is not newer, another signing key, a file the build tools
 * cannot read), or a publish that could not be written. The message is
 * English and is shown to whoever ran the command.
 */
class AppReleaseRejected extends RuntimeException {}
