<?php

declare(strict_types=1);

return [
    'send' => [
        'label' => 'Send confirmation link',
        'heading' => 'Send a confirmation link?',
        'description' => 'We will email :email a link that confirms this address. It works once and expires in :minutes minutes. Any earlier link stops working.',
        'submit' => 'Send the link',
        'sent' => 'Confirmation link sent',
        'failed' => 'The email could not be sent. Check the mail settings, then try again.',
        'wait' => '{1} Too many confirmation links in a short time. Try again in :count minute.|[2,*] Too many confirmation links in a short time. Try again in :count minutes.',
        'logged' => 'Emailed a confirmation link',
    ],
    'mail' => [
        'subject' => 'Confirm your email address for :site',
        'intro' => 'This address was given for an account on :site. Use the button below to confirm that it is yours.',
        'action' => 'Confirm this address',
        'expiry' => 'This link works once and expires in :minutes minutes. Asking for another link stops this one working.',
        'ignore' => 'If you do not have an account there, you can ignore this email.',
    ],
    'page' => [
        'title' => 'Confirm your email address',
        'submit' => 'Confirm this address',
        'back' => 'Go to the admin',
        'ready' => [
            'heading' => 'Confirm your email address',
            'body' => 'Press the button to confirm that this address is yours. This does not sign you in.',
        ],
        'done' => [
            'heading' => 'Your email address is confirmed',
            'body' => 'There is nothing more to do here.',
        ],
        'invalid' => [
            'heading' => 'This confirmation link no longer works',
            'body' => 'It may have been used, replaced by a newer link or be more than :minutes minutes old, or the address may have changed since. Ask for a new link on the Users screen.',
        ],
    ],
];
