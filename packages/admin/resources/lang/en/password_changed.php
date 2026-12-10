<?php

declare(strict_types=1);

return [
    'subject' => 'Your :site password was changed',
    'intro' => 'The password for your :site admin account was changed on :when.',
    'if_you' => 'If you made this change, or an administrator did it for you, there is nothing more to do.',
    'not_you' => 'If you did not expect this, reset your password now and tell an administrator.',
    'action' => 'Reset my password',
    'reset' => [
        'subject' => 'Choose a new :site password',
        'intro' => 'An administrator has reset the password for your :site admin account. Your old password no longer works. Use the button below to choose a new one.',
        'action' => 'Choose a new password',
        'expiry' => 'This link expires in :minutes minutes. Your old password no longer works, so you need it to get back in.',
    ],
];
