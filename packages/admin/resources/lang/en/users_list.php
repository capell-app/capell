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
        'super_admins' => 'Super admins',
        'editors' => 'Editors',
        'pending_invites' => 'Pending invites',
        'no_admin_access' => 'No admin access',
        'two_factor_off' => 'Two-factor off',
        'inactive' => 'Inactive',
    ],
    'two_factor_on' => 'Two-factor sign-in is on',
    'two_factor_off' => 'Two-factor sign-in is off',
    'never_signed_in' => 'Never',
    'inactive_filter' => 'No sign-in for :days days',
    'two_factor_reminder' => [
        'label' => 'Remind to turn on two-factor',
        'heading' => 'Remind them to turn on two-factor sign-in?',
        'description' => 'We email each selected person who signs in without two-factor. People who already use it, people still to accept their invitation and anyone reminded in the last day are skipped.',
        'submit' => 'Send reminders',
        'sent' => '{0} No reminders sent|{1} Reminder sent to 1 person|[2,*] Reminders sent to :count people',
        'skipped' => '{1} 1 person skipped: they already use two-factor, have not accepted their invitation, or were reminded today.|[2,*] :count people skipped: they already use two-factor, have not accepted their invitation, or were reminded today.',
        'mail' => [
            'subject' => 'Turn on two-factor sign-in for :site',
            'greeting' => 'Hello,',
            'intro' => ':requester asked you to turn on two-factor sign-in for your :site account.',
            'why' => 'With it on, signing in also needs a code from your phone, so a stolen password alone cannot open your account.',
            'action_profile' => 'Open your profile',
            'action_sign_in' => 'Sign in',
            'how_profile' => 'On your profile, set up two-factor sign-in and follow the steps.',
            'how_sign_in' => 'After signing in, open your profile and set up two-factor sign-in.',
        ],
    ],
    'protection' => [
        'own_account' => 'You cannot delete your own account. Ask another super admin to do it.',
        'last_super_admin' => 'This would remove the last super admin, and nobody could manage the site. Give someone else the Super admin role first.',
        'last_super_admin_role' => 'This is the only super admin. Give someone else the Super admin role before taking it away here.',
        'super_admin_role_rename' => 'The Super admin role cannot be renamed: every super admin would lose their access at once.',
    ],
];
