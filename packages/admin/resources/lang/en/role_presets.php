<?php

declare(strict_types=1);

/*
 * The three default roles in plain words: what each lets a person do on the
 * site it is given on, and what it leaves out. Each role adds to the one before it.
 */
return [
    'page_title' => 'What each role can do',
    'page_intro' => 'Every site has these three roles, each including everything in the one before. Give someone a role from their user page. For anything else, make a custom role.',
    'one_site' => 'Given on one site at a time.',

    'author' => [
        'label' => 'Author',
        'people' => 'Authors',
        'description' => 'Writes and edits pages and adds images and files. Someone else puts them live.',
        'can' => [
            'write' => 'Write, edit and preview pages',
            'addresses' => 'Change page addresses',
            'media' => 'Add and edit images and files',
        ],
        'cannot' => [
            'publish' => 'Publish pages or bring back deleted ones',
            'site' => 'Change menus, redirects or site settings',
        ],
    ],
    'editor' => [
        'label' => 'Editor',
        'people' => 'Editors',
        'description' => 'Everything an Author does, and puts pages live.',
        'can' => [
            'author' => 'Everything an author can do',
            'publish' => 'Publish pages and roll them back to an earlier version',
            'restore' => 'Bring back deleted pages',
        ],
        'cannot' => [
            'delete' => 'Delete pages for good',
            'site' => 'Change menus, redirects or site settings',
        ],
    ],
    'administrator' => [
        'label' => 'Administrator',
        'people' => 'Administrators',
        'description' => 'Everything an Editor does, and runs the site and the people on it.',
        'can' => [
            'editor' => 'Everything an editor can do',
            'delete' => 'Delete pages, images and files',
            'site' => "Change menus, redirects and the site's settings",
            'people' => 'Add people to the site and give them a role',
            'restrictions' => 'Choose who can see restricted pages',
            'figures' => "See the sitemap and the site's figures",
        ],
        'cannot' => [
            'other_sites' => 'Change anything on another site',
            'shared' => 'Change blueprints, layouts, themes or extensions',
        ],
    ],

    'can_heading' => 'They can',
    'cannot_heading' => 'They cannot',
    'custom_hint' => 'Every site has this role and what it can do is fixed. For a different set of permissions, make a custom role.',

    'action' => [
        'label' => 'Give a role',
        'heading' => 'Give :name a role',
        'description' => 'Pick a role and the site it applies to. The person keeps any roles they already have.',
        'role' => 'Role',
        'site' => 'Site',
        'see_all' => 'What each role can do',
        'given' => 'Role given',
        'refused' => 'The role was not given',
    ],
];
