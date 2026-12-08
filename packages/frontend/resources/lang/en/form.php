<?php

declare(strict_types=1);

return [
    'cache_enabled' => 'Enable page cache',
    'cache_enabled_helper' => 'Serve saved copies of pages so they load faster.',
    'cache_ttl' => 'Cache time to live',
    'cache_ttl_helper' => 'How long (in seconds) to keep pages cached before regenerating. Default is 3600 seconds (1 hour).',
    'custom_error_page_enabled' => 'Use custom error page',
    'custom_error_page_enabled_helper' => "Render Capell-managed 404 pages instead of Laravel's default 404 page.",
    'custom_maintenance_page_enabled' => 'Use custom maintenance page',
    'custom_maintenance_page_enabled_helper' => "Render Capell-managed maintenance pages instead of Laravel's default maintenance page.",
    'enable_lazy_loading' => 'Enable lazy loading for images',
    'enable_static_generation' => 'Enable static site generation',
    'enable_static_generation_helper' => 'Build pages as static HTML files.',
    'generate_sitemap' => 'Auto-generate Sitemap',
    'generate_sitemap_helper' => 'Create sitemap.xml automatically.',
    'languages' => 'Languages',
    'languages_info' => 'How the public site behaves for a visitor whose browser asks for a language other than the one they landed on.',
    'minify_assets' => 'Minify CSS and JavaScript',
    'minify_html' => 'Minify HTML',
    'minify_html_helper' => 'Remove extra spaces from page HTML to make it smaller.',
    'performance' => 'Performance',
    'seconds' => 'seconds',
    'visitor_language_detection' => 'Visitor language detection',
    'visitor_language_detection_banner' => 'Suggest the visitor’s language with a dismissible banner',
    'visitor_language_detection_helper' => 'What to do when a first-time visitor’s browser asks for another language. They only go to the same page, translated.',
    'visitor_language_detection_off' => 'Do nothing',
    'visitor_language_detection_redirect' => 'Redirect to the same page in the visitor’s language',
];
