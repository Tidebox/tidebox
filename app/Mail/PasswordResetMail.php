<?php

namespace App\Mail;

use Carbon\CarbonInterface;

/**
 * The one-time link that sets a new password: asked for with "Forgot
 * password?" or made by an admin under Settings > Users ($byAdmin, the
 * admin's name).
 */
final class PasswordResetMail extends ServerMail
{
    public function __construct(
        private readonly string $url,
        private readonly string $account,
        private readonly CarbonInterface $expiresAt,
        private readonly ?string $byAdmin = null,
    ) {}

    protected function compose(): array
    {
        return [
            'subject' => __('mail.reset.subject'),
            'title' => __('mail.reset.title'),
            'blocks' => [[
                'lines' => [
                    $this->byAdmin === null
                        ? __('mail.reset.requested', ['account' => $this->account, 'address' => self::originOf($this->url)])
                        : __('mail.reset.by_admin', ['name' => $this->byAdmin, 'account' => $this->account, 'address' => self::originOf($this->url)]),
                    __('mail.reset.effect'),
                    __('mail.link_until', ['date' => MailDate::format($this->expiresAt)]),
                ],
            ]],
            'action' => ['label' => __('mail.reset.action'), 'url' => $this->url],
            'notes' => [__('mail.reset.ignore')],
        ];
    }
}
