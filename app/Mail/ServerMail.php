<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Every e-mail Tidebox sends: one layout (resources/views/mail), an HTML
 * and a plain text version of the same content, no image and nothing
 * loaded from anywhere.
 *
 * compose() runs in the locale the message is sent in. Its strings are
 * plain text: names, file names and what other servers answered are
 * escaped by the view, never read as HTML or Markdown.
 */
abstract class ServerMail extends Mailable
{
    /**
     * @return array{
     *     subject: string,
     *     title: string,
     *     blocks: list<array{tone?: 'problem'|'solved', heading?: string, lines?: list<string>, detail?: ?string}>,
     *     action?: array{label: string, url: string},
     *     notes?: list<string>,
     * }
     */
    abstract protected function compose(): array;

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->compose()['subject']);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.message',
            text: 'mail.message-text',
            with: ['mail' => $this->compose() + ['action' => null, 'notes' => []]],
        );
    }

    /** Written by a program: out-of-office replies stay quiet. */
    public function headers(): Headers
    {
        return new Headers(text: [
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'All',
        ]);
    }

    /** The origin of a link, as the address of the server people should see. */
    protected static function originOf(string $url): string
    {
        return preg_match('#\Ahttps?://[^/]+#', $url, $m) === 1 ? $m[0] : self::address();
    }

    /** An address of this server, from APP_URL (never from a request's Host header). */
    protected static function address(string $path = ''): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }
}
