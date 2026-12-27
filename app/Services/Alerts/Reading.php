<?php

namespace App\Services\Alerts;

/**
 * What a check says about one thing that can go wrong, right now.
 *
 * UNKNOWN leaves an open problem as it is: the check could not tell (a
 * backup is running, the value sits between "low" and "fine again").
 */
final readonly class Reading
{
    public const OK = 'ok';

    public const PROBLEM = 'problem';

    public const UNKNOWN = 'unknown';

    /** @param  array<string, mixed>  $data  for AlertText, never a secret */
    private function __construct(
        public string $key,
        public string $kind,
        public string $state,
        public array $data,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function problem(string $key, string $kind, array $data = []): self
    {
        return new self($key, $kind, self::PROBLEM, $data);
    }

    /** @param  array<string, mixed>  $data */
    public static function ok(string $key, string $kind, array $data = []): self
    {
        return new self($key, $kind, self::OK, $data);
    }

    public static function unknown(string $key, string $kind): self
    {
        return new self($key, $kind, self::UNKNOWN, []);
    }
}
