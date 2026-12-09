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
];
