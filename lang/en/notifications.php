<?php

// Account e-mails (password reset, address verification) and the frame of
// every e-mail the application sends (resources/views/vendor/...).
return [

    'greeting' => 'Hello!',
    'greeting_error' => 'Whoops!',
    'salutation' => 'Regards,',
    'subcopy' => 'If the ":action" button does not work, copy and paste this address into your web browser:',
    'rights' => 'All rights reserved.',

    'reset_password' => [
        'subject' => 'Reset your password',
        'intro' => 'You are receiving this e-mail because a password reset was requested for your account.',
        'action' => 'Reset password',
        'expires' => 'This link expires in :count minutes.',
        'ignore' => 'If you did not ask for a new password, you can ignore this e-mail: nothing changes.',
    ],

    'verify_email' => [
        'subject' => 'Verify your e-mail address',
        'intro' => 'Click the button below to verify your e-mail address.',
        'action' => 'Verify e-mail address',
        'ignore' => 'If you did not create an account, you can ignore this e-mail.',
    ],

];
