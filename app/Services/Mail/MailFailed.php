<?php

namespace App\Services\Mail;

use RuntimeException;
use Throwable;

/**
 * An e-mail that could not be handed to the mail server.
 *
 * "reason" is short and stable (the page translates it); the message is
 * one line with what the server or the connection said, never with the
 * password in it.
 */
final class MailFailed extends RuntimeException
{
    /** No mail server is set up. */
    public const NOT_CONFIGURED = 'not_configured';

    /** No answer: wrong name or port, a firewall, no connection. */
    public const UNREACHABLE = 'unreachable';

    /** The encrypted connection could not be made (certificate, wrong port for it). */
    public const TLS = 'tls';

    /** The server refused the user name or the password. */
    public const AUTH = 'auth';

    /** The server refused the sender, the recipient or the message. */
    public const REJECTED = 'rejected';

    /** The server says to try later (4xx: too many messages, greylisting, maintenance). */
    public const BUSY = 'busy';

    /** Anything else. */
    public const FAILED = 'failed';

    private const MESSAGE_CHARS = 400;

    public function __construct(public readonly string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** @param  list<string>  $secrets  never repeated in the message */
    public static function from(Throwable $e, #[\SensitiveParameter] array $secrets = []): self
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));

        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $message = str_replace([$secret, base64_encode($secret)], '***', $message);
            }
        }

        // Without $e as the previous exception: its trace holds the
        // transport, and this one is logged.
        return new self(self::reasonOf($message, (int) $e->getCode()), mb_strimwidth($message, 0, self::MESSAGE_CHARS, '…'));
    }

    private static function reasonOf(string $message, int $code): string
    {
        // The server answered: its code says more than its words, which can
        // mention anything ("550 sender is unauthenticated").
        if ($code >= 400 && $code < 600) {
            return match (true) {
                $code < 500 => self::BUSY,
                $code === 538, $code === 530 && preg_match('/TLS|SSL|encrypt/i', $message) === 1 => self::TLS,
                in_array($code, [530, 534, 535], true), str_starts_with($message, 'Failed to authenticate'), str_starts_with($message, 'Failed to find an authenticator') => self::AUTH,
                default => self::REJECTED,
            };
        }

        return match (true) {
            preg_match('/certificate|STARTTLS|TLS required|SSL|crypto/i', $message) === 1
                && preg_match('/refused|timed out|getaddrinfo|No route|unreachable/i', $message) !== 1 => self::TLS,
            preg_match('/could not be established|timed out|closed unexpectedly|empty code|Unable to (read|write)/i', $message) === 1 => self::UNREACHABLE,
            default => self::FAILED,
        };
    }
}
