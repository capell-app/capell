<?php

declare(strict_types=1);

return [
    'columns' => [
        'avatar' => 'Avatar',
        'status' => 'Status',
        'two_factor' => 'Two-factor',
        'last_signed_in' => 'Last signed in',
    ],
    'status' => [
        'invited' => 'Invited',
        'active' => 'Active',
        'no_admin_access' => 'No admin access',
    ],
    'tiles' => [
        'super_admins' => 'Super Admin',
        'editors' => 'Editor',
        'pending_invites' => 'Pending invites',
        'two_factor_off' => 'Two-factor off',
    ],
    'two_factor_on' => 'Two-factor sign-in is on',
    'two_factor_off' => 'Two-factor sign-in is off',
    'never_signed_in' => 'Never',
    'two_factor_reminder' => [
        'label' => 'Ask to enable 2FA',
        'heading' => 'Ask these people to turn on two-factor sign-in?',
        'description' => 'Each person gets an email asking them to turn it on from their profile. People who already use it, and people who have not accepted their invitation yet, are skipped.',
        'submit' => 'Send emails',
        'sent_title' => '{0} No emails sent|{1} 1 email sent|[2,*] :count emails sent',
        'already_on' => '{1} 1 person already uses two-factor sign-in.|[2,*] :count people already use two-factor sign-in.',
        'skipped' => '{1} 1 person was skipped: they have not accepted their invitation or have no email address.|[2,*] :count people were skipped: they have not accepted their invitation or have no email address.',
        'mail' => [
            'subject' => 'Turn on two-factor sign-in for :site',
            'greeting' => 'Hello,',
            'intro' => ':requester has asked you to turn on two-factor sign-in for your :site account.',
            'why' => 'With it on, signing in needs a code from your phone as well as your password, so a leaked password alone cannot open your account.',
            'action' => 'Open your profile',
        ],
    ],
];
