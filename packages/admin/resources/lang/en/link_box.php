<?php

declare(strict_types=1);

return [
    'add_heading' => 'Add a link',
    'edit_heading' => 'Change the link',
    'add' => 'Add link',
    'save' => 'Save link',
    'page' => 'Find a page',
    'page_placeholder' => 'Search by title',
    'page_none' => 'No page has that title.',
    'page_option' => ':title (:address)',
    'page_option_not_live' => ':title (:address), not live yet',
    'address' => 'Address',
    'address_or' => 'Or type an address',
    'address_help' => 'A website, email address or phone number.',
    'address_help_edit' => 'A website, email address or phone number. Clear it to remove the link.',
    'address_required' => 'Choose a page or type an address.',
    'problems' => [
        'unusable' => 'This link would not work. Start a website address with https://',
        'needs_https' => 'Add https:// to the start, like this: https://:typed',
        'email' => 'This is not a full email address. Check it, for example name@example.com.',
        'phone' => 'This is not a full phone number. Use digits only, for example 020 7946 0958.',
        'no_page' => 'No live page here is called “:typed”. Search for the page, or start a website address with https://',
        'several_pages' => 'More than one page matches “:typed”. Search for the one you want.',
    ],
];
