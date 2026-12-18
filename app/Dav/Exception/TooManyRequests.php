<?php

namespace App\Dav\Exception;

use Sabre\DAV\Exception;
use Sabre\DAV\Server;

/**
 * 429 Too Many Requests: too many failed WebDAV sign-ins came from one
 * address. The response tells the client when it may try again.
 */
class TooManyRequests extends Exception
{
    private int $retryAfter;

    public function __construct(int $retryAfter = 60, string $message = 'Too many failed sign-in attempts. Try again later.')
    {
        parent::__construct($message);

        $this->retryAfter = max(1, $retryAfter);
    }

    /** Seconds until the next attempt is accepted. */
    public function retryAfter(): int
    {
        return $this->retryAfter;
    }

    /**
     * @return int
     */
    public function getHTTPCode()
    {
        return 429;
    }

    /**
     * @return array<string, string>
     */
    public function getHTTPHeaders(Server $server)
    {
        return ['Retry-After' => (string) $this->retryAfter];
    }
}
