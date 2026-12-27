<?php

namespace App\Mail;

use Carbon\CarbonInterface;

/** The one-time link of an invite (Settings > Users > Invite someone). */
final class InviteMail extends ServerMail
{
    public function __construct(
        private readonly string $url,
        private readonly string $invitedBy,
        private readonly CarbonInterface $expiresAt,
    ) {}

    protected function compose(): array
    {
        return [
            'subject' => __('mail.invite.subject', ['name' => $this->invitedBy]),
            'title' => __('mail.invite.title'),
            'blocks' => [[
                'lines' => [
                    __('mail.invite.text', ['name' => $this->invitedBy, 'address' => self::originOf($this->url)]),
                    __('mail.link_until', ['date' => MailDate::format($this->expiresAt)]),
                ],
            ]],
            'action' => ['label' => __('mail.invite.action'), 'url' => $this->url],
            'notes' => [__('mail.invite.ignore')],
        ];
    }
}
