<?php

return [

    'disabled_sign_in' => 'This account is disabled. Ask the administrator of this server.',

    'device_disabled' => 'This account is disabled for now. Ask the administrator of the server; this device works again once the account is enabled.',

    'password_link' => [
        'done' => 'Your new password is set. Sign in with it.',
    ],

    'errors' => [
        'last_admin' => 'The server needs at least one active administrator: make another account an administrator first.',
        'self' => 'You cannot do this to your own account.',
        'not_disabled' => 'Only a disabled account can be deleted: disable it first.',
        'being_deleted' => 'This account is being deleted.',
        'disabled' => 'This account is disabled: enable it first.',
        'invite_used' => 'This invite has already been used.',
    ],

    'validation' => [
        'quota' => 'Enter a size in GB greater than 0 and up to :max, or choose no limit.',
        'email_taken' => 'An account with this e-mail address already exists.',
        'confirm_email' => 'Type the e-mail address of the account exactly to confirm.',
    ],

    'toast' => [
        'made_admin' => ':name is now an administrator.',
        'made_member' => ':name is now a user.',
        'quota_saved' => 'Storage limit of :name saved.',
        'disabled' => ':name is disabled and signed out everywhere.',
        'enabled' => ':name can sign in again.',
        'deleting' => 'Deleting :name. This can take a while.',
        'invite_revoked' => 'Invite revoked: the link no longer works.',
    ],

];
