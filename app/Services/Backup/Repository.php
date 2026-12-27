<?php

namespace App\Services\Backup;

/**
 * Everything restic needs to reach one repository, built by Destinations
 * for a destination: the repository location, the environment the backend
 * reads (S3 keys), the extended options ("-o sftp.args=..."). Holds secrets:
 * never logged, never shown.
 */
final class Repository
{
    /**
     * @param  array<string, string>  $env
     * @param  array<string, string>  $options
     */
    public function __construct(
        public readonly string $url,
        public readonly array $env = [],
        public readonly array $options = [],
    ) {}
}
