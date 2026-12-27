<?php

// E-mails to people (invites, password reset, the test message) and the
// texts of Settings > E-mail and alerts that come from the server. The
// alerts to the admin are in alerts.php.
return [

    'link_until' => 'The link works once, until :date.',
    'button_hint' => 'If the button does not work, copy this address into the browser:',
    'from_server' => 'Sent by the Tidebox at :address.',

    'test' => [
        'subject' => 'Tidebox can send e-mail',
        'title' => 'It works',
        'sent_through' => 'This message went out through :host.',
        'text' => 'Tidebox can now write to you: alerts about backups and disk space, invites, links for a new password.',
    ],

    'invite' => [
        'subject' => ':name invites you to Tidebox',
        'title' => 'You are invited to Tidebox',
        'text' => ':name invites you to :address, a place for your files and photos. Choose a password and your account is ready.',
        'action' => 'Create your account',
        'ignore' => 'If you were not expecting this invite you can ignore this e-mail.',
    ],

    'reset' => [
        'subject' => 'Set a new Tidebox password',
        'title' => 'Set a new password',
        'requested' => 'Somebody asked for a new password for :account on :address.',
        'by_admin' => ':name made this link for you to set a new password for :account on :address.',
        'effect' => 'Setting it signs every browser out of the account. Your files stay as they are.',
        'action' => 'Set a new password',
        'ignore' => 'If you did not ask for it you can ignore this e-mail: nothing changes until the link is used.',
        'asked' => 'If there is an account with this address, the link is on its way. It can take a minute; look in the spam folder too.',
    ],

    // Names of the fields in Laravel's own messages ("The :attribute ...").
    'fields' => [
        'host' => 'server',
        'port' => 'port',
        'username' => 'user name',
        'password' => 'password',
        'from' => 'sender',
        'test_to' => 'test address',
    ],

    'validation' => [
        'host' => 'Enter only the name of the server, for example smtp.example.org.',
        'password' => 'Enter the password of this mailbox.',
        'password_again' => 'The server or the user name changed: enter the password again.',
        'password_clear' => 'Without encryption the password travels in the clear: enter it again to confirm.',
        'recipient' => ':address is not an e-mail address.',
        'recipients_max' => 'At most :max addresses.',
        'recipients_min' => 'Enter at least one address.',
    ],

];
