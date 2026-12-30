<?php

declare(strict_types=1);

return [
    'login_page' => [
        'link' => 'Email me a sign-in link instead',
        'local_hint' => 'Lost your password on this local site? Print a new sign-in link:',
    ],
    'request' => [
        'title' => 'Get a sign-in link',
        'heading' => 'Sign in with a link',
        'subheading' => 'Enter the email address you use for the admin. We email you a link that signs you in without your password.',
        'email' => 'Email address',
        'submit' => 'Email me a link',
        'back_to_login' => 'Sign in with your password instead',
        'sent_title' => 'Check your email',
        'sent_body' => 'If that address belongs to someone who can use the admin, we have emailed them a sign-in link. It works once and expires in :minutes minutes. With two-factor authentication, sign in with your password and code instead.',
        'throttled' => 'Too many requests from this connection. Wait :seconds seconds, then try again.',
    ],
    'sign_in' => [
        'title' => 'Sign in with a link',
        'submit' => 'Sign in',
        'back_to_login' => 'Go to the sign-in page',
        'throttled' => 'Too many attempts. Wait :seconds seconds, then try again.',
        'ready' => [
            'heading' => 'Sign in to the admin',
            'body' => 'Press Sign in to continue. The link then stops working, so nobody else can use it.',
        ],
        'invalid' => [
            'heading' => 'This sign-in link no longer works',
            'body' => 'It may have been used, replaced by a newer link, be more than :minutes minutes old, or the password may have changed since. Ask for a new link or sign in with your password.',
        ],
        'no_panel_access' => [
            'heading' => 'This account cannot use the admin',
            'body' => 'Nothing has changed on your account. Ask an administrator to give you access, then ask for a new link.',
        ],
        'two_factor_enabled' => [
            'heading' => 'Sign in with your password and code',
            'body' => 'Your account uses two-factor authentication, so a link cannot sign you in alone. Sign in with your password and authenticator code.',
        ],
    ],
    'refusals' => [
        'no_panel_access' => 'This account cannot use the admin panel, so no sign-in link was created. Give them panel access first.',
        'two_factor_enabled' => 'This account uses two-factor authentication, so a sign-in link would bypass it. They must sign in with their password and code.',
    ],
    'mail' => [
        'subject' => 'Your sign-in link for :site',
        'intro' => 'Someone asked to sign in to the :site admin with this email address. Use the button below to sign in without your password.',
        'sent_by' => ':name sent you a link to sign in to the :site admin without your password.',
        'action' => 'Sign in',
        'expiry' => 'This link works once and expires in :minutes minutes. Asking for another link stops this one working.',
        'ignore' => 'If you did not ask for this, you can ignore this email: nobody can sign in without the link.',
    ],
    'command' => [
        'disabled' => 'Admin sign-in links are turned off. Set CAPELL_ADMIN_LOGIN_LINKS_ENABLED=true to use this command.',
        'own_sign_in' => "This panel uses your application's own sign-in, so there is no sign-in link. Add people or reset a password in your application.",
        'invalid_email' => ':email is not an email address.',
        'not_found' => 'No one uses :email. Check the address, or add --create to add them as an administrator with full access.',
        'confirm_create' => 'No one uses :email. Create it as an administrator with full access?',
        'not_created' => 'Nothing was created.',
        'create_failed' => ':email could not be given admin access, so the account was not kept.',
        'user_created' => 'Created :email as an administrator.',
        'cannot_create' => 'No one uses :email yet, and this sign-in provider cannot add people. Add them first, then run this again.',
        'created' => 'Sign-in link for :email. It works once and expires in :minutes minutes. Treat it like a password.',
    ],
];
