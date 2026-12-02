<?php

declare(strict_types=1);

/*
 * Plain-words names and one-line descriptions for the roles Capell and its
 * companion packages create. The role's stored name never changes; these
 * strings only describe it. A role missing here (a custom one, say) shows its
 * stored name with a tidied label and no description.
 */
return [
    'super_admin' => [
        'label' => 'Super admin',
        'description' => 'Full access to every site, setting and user.',
    ],
    'admin' => [
        'label' => 'Administrator',
        'description' => 'Manages content and most settings on the sites they can access.',
    ],
    'editor' => [
        'label' => 'Editor',
        'description' => 'Writes, edits and publishes pages and media.',
    ],
    'client_editor' => [
        'label' => 'Client editor',
        'description' => 'Keeps pages, images and menus up to date, but cannot change how the site is set up.',
    ],
    'panel_user' => [
        'label' => 'Admin sign-in',
        'description' => 'Lets the person sign in to the admin. It gives no access to content on its own.',
    ],
    'workspace_editor' => [
        'label' => 'Workspace editor',
        'description' => 'Submits workspaces for review. Add the Editor role too, so they can edit pages.',
    ],
    'workspace_reviewer' => [
        'label' => 'Workspace reviewer',
        'description' => 'Approves or rejects workspaces that are waiting for review.',
    ],
    'workspace_release_manager' => [
        'label' => 'Workspace release manager',
        'description' => 'Approves workspaces and publishes them to the live site.',
    ],
    'page_contributor' => [
        'label' => 'Page contributor',
        'description' => 'Edits pages and sends them for review. Cannot publish.',
    ],
    'page_reviewer' => [
        'label' => 'Page reviewer',
        'description' => 'Edits pages, publishes them and signs off page reviews.',
    ],
];
