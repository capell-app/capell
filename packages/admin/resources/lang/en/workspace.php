<?php

declare(strict_types=1);

return [
    'switcher_tools' => [
        'all' => 'All tools',
        'all_description' => 'Every tool your account can use, across all groups.',
        'editor' => 'Editor',
        'editor_description' => 'Create, edit and organise pages and content.',
        'marketer' => 'Marketer',
        'marketer_description' => 'Promote the site and measure results. Marketing packages you install add their tools here.',
        'operator' => 'Operator',
        'operator_description' => 'Keep the site running well, with health checks and maintenance.',
        'open' => 'Open workspaces',
        'modal_heading' => 'Workspaces',
        'modal_description' => 'A workspace is a group of Capell tools for one kind of work. Choose one to see only the tools for that job, or choose All tools to see everything your account can use.',
        'groups_label' => 'Choose a workspace',
        'selected_label' => ':workspace workspace',
        'search' => 'Search tools',
        'loading' => 'Loading tools',
        'pinned' => 'Pinned',
        'recent' => 'Recent',
        'tools' => 'Tools',
        'results' => 'Results',
        'pin' => 'Pin :tool',
        'unpin' => 'Unpin :tool',
        'footer_hint' => 'Select the star beside a tool to pin it to the top. Tools you open often appear under Recent. You only see tools your account has permission to use.',
        'empty' => 'No tools are available to your account yet. Ask an administrator to give you access.',
        'empty_group' => 'Your account has no tools in the :workspace workspace yet. Choose All tools to see everything you can use.',
        'empty_search' => 'No tools match “:search”. Try a shorter word, or choose All tools.',
    ],
    'tool_descriptions' => [
        'pages' => 'Create, edit, move and publish the pages on each site.',
    ],
    'workflow' => [
        'roles_overview' => '<ul class="list-disc pl-4 space-y-1 text-sm">
            <li><strong>workspace_editor</strong>: can create and edit workspaces, then submit them for review.</li>
            <li><strong>workspace_reviewer</strong>: can approve or reject submitted workspaces.</li>
            <li><strong>workspace_release_manager</strong>: can approve, reject, and publish approved workspaces to live.</li>
        </ul><p class="mt-2 text-sm text-gray-500">Roles are assigned per site on the site\'s Permissions tab. Use Shield (Admin → Roles) to add custom permissions to any role.</p>',
    ],
];
