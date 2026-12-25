<?php

declare(strict_types=1);

return [
    'action' => [
        'label' => 'Invite someone',
        'heading' => 'Invite someone to the admin',
        'description' => 'We email them a link to choose their own password. You never need to set or share one.',
        'submit' => 'Send invitation',
        'sent_title' => 'Invitation sent',
        'sent_body' => 'We emailed :email a link to set their password. The link works once and expires in :days days.',
    ],
    'resend' => [
        'label' => 'Send the invitation again',
        'heading' => 'Send the invitation again',
        'description' => 'We email :email a new invitation link. Their earlier link stops working.',
        'submit' => 'Send link',
        'sent_title' => 'Link sent',
    ],
    'form' => [
        'name' => 'Name',
        'email' => 'Email address',
        'email_help' => 'The invitation goes here, and they sign in with it.',
        'preset' => 'What they can do',
        'see_what_they_can_do' => 'See what they can do',
        'sites' => 'Sites they can work on',
        'sites_help' => 'Leave empty for all the sites you have now. Sites you make later are not included.',
        'sites_placeholder' => 'All current sites',
        'own_sites_help' => 'You can choose the sites you look after.',
        'own_sites_placeholder' => 'Choose sites',
    ],
    'validation' => [
        'email_taken' => 'Someone already uses this email address. If they have not accepted their invitation yet, use "Send the invitation again" on their row. If they can no longer open a site, use "Give site access" there.',
        'email_unavailable' => 'You cannot invite this address. Ask someone who looks after every site to add this person.',
    ],
    'mail' => [
        'subject' => 'You have been invited to edit :site',
        'greeting' => 'Hello,',
        'intro' => ':inviter has invited you to help look after :site. Your role is :role.',
        'intro_without_role' => ':inviter has sent you a link to choose your password for :site.',
        'action' => 'Choose your password',
        'expiry' => 'This link works once and expires in :days days. If it has expired, ask the person who invited you to send a new one.',
        'ignore' => 'If you were not expecting this, you can ignore this email.',
    ],
    'accept' => [
        'title' => 'Accept your invitation',
        'heading' => 'Choose your password',
        'subheading' => 'You will sign in as :email.',
        'password' => 'Password',
        'password_help' => 'Choose a password you do not use on any other website.',
        'password_confirmation' => 'Type the password again',
        'submit' => 'Save password and sign in',
        'invalid_heading' => 'This invitation link no longer works',
        'invalid_title' => 'We could not use this invitation link',
        'invalid_body' => 'It may have been used already or be more than :days days old. Ask the person who invited you to send a new invitation.',
        'expired_heading' => 'This invitation has run out',
        'expired_body' => 'An invitation lasts :days days. Ask the person named in the invitation email to send you a new one.',
        'saved_no_access_title' => 'Your password is saved',
        'saved_no_access_body' => 'Your account cannot open the admin yet. Ask the person who invited you to check what you can do.',
        'throttled' => 'Too many attempts. Try again in :seconds seconds.',
    ],
];
