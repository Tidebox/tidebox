<?php

namespace App\Services\Mail;

use App\Mail\ServerMail;
use App\Mail\TestMail;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Hands the e-mails of Tidebox to the mail server, at once: nothing waits
 * in a queue with a one-time link in it. A failure is a MailFailed with a
 * reason the pages can explain, and is remembered until an e-mail goes out
 * again, so Settings > E-mail and alerts can say that alerts are not
 * arriving.
 */
final class Outbox
{
    private const FAILURE_KEY = 'cloudspace:mail-failure';

    /** The server itself, not one address: the next one would only wait for the same answer. */
    private const FOR_EVERYBODY = [MailFailed::UNREACHABLE, MailFailed::TLS, MailFailed::AUTH];

    /**
     * One message per address, so that a wrong one does not hold back the
     * others and nobody sees who else gets it.
     *
     * @param  string|list<string>  $to
     * @return list<string> the addresses the mail server accepted
     *
     * @throws MailFailed when it accepted none
     */
    public function send(string|array $to, ServerMail $mail, ?string $locale = null): array
    {
        if (! MailServer::configured()) {
            throw new MailFailed(MailFailed::NOT_CONFIGURED, 'No mail server is set up.');
        }

        $sent = [];
        $failure = null;

        foreach ((array) $to as $address) {
            try {
                Mail::to($address)->locale($locale ?? app()->getLocale())->send(clone $mail);
                $sent[] = $address;
            } catch (Throwable $e) {
                $failure = MailFailed::from($e, self::secretsOf(config('mail.mailers.smtp.password')));

                if (in_array($failure->reason, self::FOR_EVERYBODY, true)) {
                    break;
                }
            }
        }

        if ($failure === null) {
            $this->forgetFailure();

            return $sent;
        }

        $this->rememberFailure($failure);

        if ($sent === []) {
            throw $failure;
        }

        Log::warning('An e-mail did not go out to every address.', ['sent' => count($sent), 'of' => count((array) $to), 'reason' => $failure->reason, 'error' => $failure->getMessage()]);

        return $sent;
    }

    /**
     * Send the test message through a server that is not saved yet.
     *
     * @param  array{host: string, port: int, security: string, username: ?string, password: ?string, from: string}  $server
     *
     * @throws MailFailed
     */
    public function test(#[\SensitiveParameter] array $server, string $to): void
    {
        try {
            $sender = MailServer::sender($server);
            /** @var Mailer $mailer */
            $mailer = Mail::build(['name' => 'candidate'] + MailServer::transport($server, $server['password']));
            $mailer->alwaysFrom($sender['address'], $sender['name']);
            $mailer->to($to)->locale(app()->getLocale())->send(new TestMail($server['host']));
        } catch (Throwable $e) {
            throw MailFailed::from($e, self::secretsOf($server['password']));
        }

        $this->forgetFailure();
    }

    /** @return array{reason: string, message: string, at: string}|null the last e-mail failed */
    public function lastFailure(): ?array
    {
        try {
            $failure = Cache::get(self::FAILURE_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_array($failure) ? $failure : null;
    }

    public function forgetFailure(): void
    {
        rescue(static fn () => Cache::forget(self::FAILURE_KEY));
    }

    private function rememberFailure(MailFailed $failure): void
    {
        rescue(static fn () => Cache::forever(self::FAILURE_KEY, [
            'reason' => $failure->reason,
            'message' => $failure->getMessage(),
            'at' => CarbonImmutable::now()->toIso8601String(),
        ]));
    }

    /** @return list<string> */
    private static function secretsOf(#[\SensitiveParameter] mixed $password): array
    {
        return is_string($password) && $password !== '' ? [$password] : [];
    }
}
