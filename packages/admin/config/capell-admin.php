<?php

declare(strict_types=1);

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Filament\Support\Icons\Heroicon;

$dangerThreshold = (int) env('CAPELL_UPDATE_DANGER_THRESHOLD', 3);

$apiTimeoutSeconds = (int) env('CAPELL_UPDATE_API_TIMEOUT_SECONDS', 10);

$notificationEmailsValue = env('CAPELL_UPDATE_NOTIFICATION_EMAILS', '');

$notificationEmails = array_values(array_filter(
    array_map(
        trim(...),
        explode(',', (string) $notificationEmailsValue),
    ),
    static fn (string $email): bool => $email !== '',
));

return [
    'dashboard' => [
        // A site nobody has set up opens guided setup instead of the dashboard. Turn this off for provisioned sites.
        'guided_setup' => [
            'redirect' => env('CAPELL_GUIDED_SETUP_REDIRECT', true),
        ],
        // After the first publish the dashboard asks once how it went. It sends nothing itself. Turn it off here.
        'ask_how_it_went' => env('CAPELL_ASK_HOW_IT_WENT', true),
        'work_first' => [
            // Keys may be a built-in widget key or a registered widget class.
            'widgets' => [],
            // Optional class-keyed label, description, group and requirements.
            'widget_metadata' => [],
            'site_timezones' => [],
            'analytics' => [
                'visitors' => [
                    'enabled' => false,
                    'measure' => null,
                    'source' => null,
                ],
                'rankings' => [
                    'enabled' => false,
                    'measure' => null,
                    'source' => null,
                ],
            ],
        ],
    ],

    'path' => env('CAPELL_ADMIN_PATH', 'admin'),

    'domain' => env('CAPELL_ADMIN_DOMAIN'),

    'panel' => [
        // A command makes the admin panels when it first needs one, which saves memory in every other command. So does a
        // visitor's request when routes are cached. Turn this on when an application's own panel provider sets up
        // something its jobs, commands or public pages rely on.
        'build_in_every_command' => env('CAPELL_ADMIN_PANEL_IN_EVERY_COMMAND', false),
    ],

    'auto_clear_cache' => env('CAPELL_AUTO_CLEAR_CACHE', true),

    'auto_refresh_cache' => env('CAPELL_AUTO_REFRESH_CACHE', false),

    'security_headers' => [
        'enabled' => env('CAPELL_ADMIN_SECURITY_HEADERS_ENABLED', true),
        'headers' => [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'X-Frame-Options' => 'SAMEORIGIN',
        ],
    ],

    /*
     * One-time sign-in links for the admin panel. Each link works once, expires
     * quickly and stops working when the person's password changes. Anyone who
     * uses two-factor authentication must still sign in with their password and
     * code. `enabled` turns links off entirely, including the
     * capell:user command. `email_requests` adds "Email me a sign-in
     * link" to the login page. It is off by default: a site turns it on when it
     * wants people to sign in from their inbox. The command works either way.
     */
    'login_links' => [
        'enabled' => env('CAPELL_ADMIN_LOGIN_LINKS_ENABLED', true),
        'email_requests' => env('CAPELL_ADMIN_LOGIN_LINK_EMAIL_REQUESTS', false),
        'expires_in_minutes' => (int) env('CAPELL_ADMIN_LOGIN_LINK_EXPIRES_IN_MINUTES', 15),
        // Emailed links per address in the window below; extra requests are silently dropped.
        'max_emails_per_address' => 3,
        // Requests from one IP address in the window below before the form asks them to wait.
        'max_requests_per_ip' => 10,
        'request_window_minutes' => 15,
    ],

    'edit_record_heading' => [
        // Show heading extensions, such as the record switcher, under the title of every edit page in the panel,
        // including an application's own resources. Set to false to keep them on Capell's own edit pages only.
        'every_edit_page' => true,
    ],

    'resources' => [
        'page' => [
            'navigation_badge' => false,
        ],
        'user' => [
            'navigation_badge' => false,
        ],
        'layout' => [
            'icon' => 'heroicon-o-squares-2x2',
            'active_icon' => 'heroicon-s-squares-2x2',
        ],
        'type' => [
            'icon' => 'heroicon-o-cog-6-tooth',
            'active_icon' => 'heroicon-s-cog-6-tooth',
        ],
        'blueprint' => [
            'icon' => Heroicon::OutlinedDocumentDuplicate,
            'active_icon' => Heroicon::DocumentDuplicate,
        ],
    ],

    'user_resource' => [
        'default_schema_type' => 'default',
        'role_schema_types' => [
            'super_admin' => 'administrator',
        ],
    ],

    'assets' => [
        'media' => [
            'icon' => 'heroicon-o-photo',
            'model' => Media::class,
            'color' => 'info',
        ],
        'page' => [
            'icon' => 'heroicon-o-rectangle-stack',
            'model' => Page::class,
            'color' => 'secondary',
        ],
        'user' => [
            'icon' => 'heroicon-o-user-circle',
        ],
    ],

    'social_types' => [
        'facebook' => [
            'name' => 'Facebook',
            'url' => 'https://facebook.com/',
            'icon' => 'fab-facebook-f',
            'title' => 'Like us on facebook',
        ],
        'instagram' => [
            'name' => 'Instagram',
            'url' => 'https://www.instagram.com/',
            'icon' => 'fab-instagram',
            'title' => 'Follow us on Instagram',
        ],
        'whatsapp' => [
            'name' => 'WhatsApp',
            'url' => 'https://wa.me/',
            'icon' => 'fab-whatsapp',
            'title' => 'Chat with us on WhatsApp',
        ],
        'tiktok' => [
            'name' => 'Tiktok',
            'url' => 'https://www.tiktok.com/',
            'icon' => 'fab-tiktok',
            'title' => 'Follow us on TikTok',
        ],
        'pinterest' => [
            'name' => 'Pintrest',
            'url' => 'https://www.pinterest.com/',
            'icon' => 'fab-pinterest',
            'title' => 'Follow us on Pinterest',
        ],
        'linkedin' => [
            'name' => 'LinkedIn',
            'url' => 'https://linkedin.com/',
            'icon' => 'fab-linkedin-in',
            'title' => 'Connect with us on LinkedIn',
        ],
        'twitter' => [
            'name' => 'X (Twitter)',
            'url' => 'https://twitter.com/',
            'icon' => 'fab-x-twitter',
            'title' => 'Follow us on X (Twitter)',
        ],
        'youtube' => [
            'name' => 'YouTube',
            'url' => 'https://youtube.com/',
            'icon' => 'fab-youtube',
            'title' => 'Subscribe to our YouTube channel',
        ],
    ],
    'icon' => [
        'admin' => 'heroicon-o-cog-6-tooth',
        'theme' => 'heroicon-o-paint-brush',
        'colors' => 'heroicon-o-swatch',
    ],
    // How many days deleted pages, articles, saved sections and menus stay in the bin. 0 keeps them until somebody
    // deletes them for good. Not turned into a number here: "1 month" would become 1 day.
    'bin' => [
        'days' => env('CAPELL_BIN_DAYS', 30),
    ],
    'navigation_badge_counts' => false,
    // The media library opens as cards ('grid') or rows ('list') until a person picks a layout.
    'media_library' => [
        'default_layout' => 'grid',
    ],
    'auto_translate_language_text' => env('CAPELL_AUTO_TRANSLATE_LANGUAGE_TEXT', true),
    'translation_tabs_orientation' => env('CAPELL_TRANSLATION_TABS_ORIENTATION', 'horizontal'),
    'show_configurator_type_hint' => env('CAPELL_SHOW_CONFIGURATOR_TYPE_HINT', false),

    'layout_builder' => [
        'preview' => [
            /*
             * The public foundation theme stacks partial layout containers below
             * the large breakpoint. Keep the admin breakpoint preview aligned
             * with that frontend behavior by default.
             */
            'match_frontend_container_layout' => env('CAPELL_LAYOUT_BUILDER_PREVIEW_MATCH_FRONTEND_CONTAINER_LAYOUT', true),
        ],
    ],

    'upgrades' => [
        'danger_threshold' => $dangerThreshold,
        // Empty: "Look for new versions of Capell" in Settings decides, and it starts switched off.
        'api_enabled' => env('CAPELL_UPDATE_API_ENABLED'),
        'api_timeout_seconds' => $apiTimeoutSeconds,
        'notifications' => [
            'enabled' => env('CAPELL_UPDATE_NOTIFICATIONS_ENABLED', true),
            'frequency' => env('CAPELL_UPDATE_NOTIFICATION_FREQUENCY', 'weekly'),
            'emails' => $notificationEmails,
        ],
    ],

    'extensions' => [
        'composer_drift' => [
            'auto_fix' => (bool) env('CAPELL_EXTENSIONS_COMPOSER_DRIFT_AUTO_FIX', false),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Keyboard shortcuts
    |--------------------------------------------------------------------------
    |
    | Global keyboard shortcuts for the admin panel. Sequences (like "g p") are
    | detected via an Alpine.js key listener registered in the admin layout.
    |
    | Keys:
    |   - "sequence" — space-separated key sequence (e.g. "g p")
    |   - "key"      — single key press (e.g. "/")
    |   - "action"   — "navigate" (go to URL) or "focus" (focus selector)
    |   - "target"   — URL (for navigate) or CSS selector (for focus)
    |
    */
    'shortcuts' => [
        [
            'sequence' => 'g p',
            'action' => 'navigate',
            'target' => 'pages',
            'label' => 'Go to Pages',
        ],
        [
            'sequence' => 'g s',
            'action' => 'navigate',
            'target' => 'sites',
            'label' => 'Go to Sites',
        ],
        [
            'sequence' => 'g t',
            'action' => 'navigate',
            'target' => 'themes',
            'label' => 'Go to Themes',
        ],
        [
            'sequence' => 'g ,',
            'action' => 'navigate',
            'target' => 'settings',
            'label' => 'Go to Settings',
        ],
        [
            'sequence' => 'g w',
            'action' => 'navigate',
            'target' => 'publishing-studio',
            'label' => 'Go to Publishing Studio',
        ],
        [
            'key' => '/',
            'action' => 'focus',
            'target' => '[data-filament-global-search-field]',
            'label' => 'Focus global search',
        ],
    ],

    'agent' => [
        // Admin agent tool invocations allowed per signed-in user per minute.
        'tool_invocations_per_minute' => (int) env('CAPELL_ADMIN_AGENT_TOOL_INVOCATIONS_PER_MINUTE', 30),
    ],
    'navigation' => [
        // Sidebar limits, enforced by the navigation tests with every
        // first-party package installed. Raising one is a reviewed decision.
        'max_groups' => 9,
        // Links in the Website group; the rest are listed on the Settings screen.
        'max_website_items' => 6,
        'max_items_per_group' => 12,
        'min_items_per_group' => 2,
    ],

    'embedded' => [
        // The sidebar group Capell's screens sit under in a host's panel, when the plugin is
        // added with CapellAdminPlugin::make()->embedded(). Null uses the translated "Content".
        'navigation_group' => null,

        // Filament opens a screen for a model without a policy to everybody who may enter the panel.
        // Capell keeps the host's own Users and Roles screens closed until each has a policy, unless
        // this is false. The installer sets it to false for a new install, so the host's rules apply alone.
        'refuse_accounts_without_policy' => env('CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY', true),

        // Extra Capell permissions for its three roles, on top of what Capell and its extensions
        // give them. For example 'editor' => ['ViewAny:Submission', 'View:Submission'].
        // An Administrator also gets what the other two are given here.
        'role_permissions' => [
            'author' => [],
            'editor' => [],
            'administrator' => [],
        ],
    ],
];
