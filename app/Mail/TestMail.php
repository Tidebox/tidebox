<?php

namespace App\Mail;

/** "Send a test": proves that the mail server of the settings page works. */
final class TestMail extends ServerMail
{
    public function __construct(private readonly ?string $host = null) {}

    protected function compose(): array
    {
        return [
            'subject' => __('mail.test.subject'),
            'title' => __('mail.test.title'),
            'blocks' => [[
                'lines' => array_values(array_filter([
                    $this->host === null ? null : __('mail.test.sent_through', ['host' => $this->host]),
                    __('mail.test.text'),
                ])),
            ]],
            'notes' => [__('mail.from_server', ['address' => self::address()])],
        ];
    }
}
