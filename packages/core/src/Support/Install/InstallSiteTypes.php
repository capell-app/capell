<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

/**
 * The fixed list of site types `capell:install` offers as its bundle step, and the bundles the
 * Extensions screen shows before single packages.
 *
 * Each site type key is also the `--preset` value. `packages` always install; `recommended`
 * entries are pre-ticked and `optional` entries are offered unticked, each with a one-line reason
 * (package => reason). Downloads the catalogue does not mark free are never pre-ticked. Each site
 * type names the kept theme it starts from, so picking a theme first makes the matching site type
 * the default answer.
 *
 * The list is code, not configuration: a host cannot add or replace site types. Tests pass their
 * own list to the constructor and bind the instance in the container.
 */
final readonly class InstallSiteTypes
{
    public const string DEFAULT_KEY = 'marketing';

    /** Extensions-screen bundles that are never offered at install. */
    public const array EXTENSION_ONLY_KEYS = ['developer-tools', 'shop'];

    private const array SITEMAP = ['capell-app/site-discovery' => 'Serve an XML sitemap so search engines find every published page.'];

    /**
     * @param  array<string, array<string, mixed>>|null  $siteTypes
     * @param  array<string, array<string, mixed>>|null  $extensionBundles
     */
    public function __construct(
        private ?array $siteTypes = null,
        private ?array $extensionBundles = null,
    ) {}

    /**
     * Site types offered at install, keyed by their `--preset` value, in display order.
     *
     * @return array<string, array<string, mixed>>
     */
    public function siteTypes(): array
    {
        return $this->siteTypes ?? $this->defaultSiteTypes();
    }

    /**
     * Bundles the Extensions screen offers before single packages: every site type, then the
     * extension-only bundles (developer tools and the shop group).
     *
     * @return array<string, array<string, mixed>>
     */
    public function extensionBundles(): array
    {
        return [...$this->siteTypes(), ...($this->extensionBundles ?? $this->defaultExtensionBundles())];
    }

    /** The site type whose theme is this theme key, so the bundle step can default to it. */
    public function keyForTheme(?string $themeKey): ?string
    {
        if ($themeKey === null || $themeKey === '') {
            return null;
        }

        foreach ($this->siteTypes() as $key => $siteType) {
            if (($siteType['theme'] ?? null) === $themeKey) {
                return $key;
            }
        }

        return null;
    }

    /** @return array<string, array<string, mixed>> */
    private function defaultSiteTypes(): array
    {
        return [
            'marketing' => [
                'label' => 'Brochure',
                'description' => 'A business or organisation site with the admin and public pages.',
                'suite_description' => 'Pages, forms, menus and SEO for a business or organisation.',
                'packages' => ['capell-app/admin', 'capell-app/frontend'],
                'recommended' => [
                    ...self::SITEMAP,
                    'capell-app/form-builder' => 'Spam-filtered forms with a submissions inbox.',
                    'capell-app/navigation' => 'A visual menu builder for every site and language.',
                    'capell-app/seo-suite' => 'SEO scoring, structured data and redirect management.',
                ],
                'optional' => [
                    'capell-app/hero' => 'A responsive home hero with video or overlay backgrounds.',
                    'capell-app/newsletter' => 'Collect and segment subscribers with double opt-in.',
                    'capell-app/html-cache' => 'Full-page static HTML cache for faster delivery.',
                ],
                'theme' => 'business',
                'demo' => true,
                'order' => 10,
            ],
            'blog' => [
                'label' => 'Blog',
                'description' => 'A site for articles, with the admin and public pages.',
                'suite_description' => 'Articles with archives, tags and search.',
                'packages' => ['capell-app/admin', 'capell-app/frontend'],
                'recommended' => [
                    ...self::SITEMAP,
                    'capell-app/blog' => 'Article publishing, archive pages and article widgets.',
                    'capell-app/seo-suite' => 'SEO scoring, structured data and redirect management.',
                    'capell-app/search' => 'A themeable results page and header search field.',
                ],
                'optional' => [
                    'capell-app/tags' => 'Shared tags across pages and articles.',
                    'capell-app/newsletter' => 'Collect and segment subscribers with double opt-in.',
                    'capell-app/comments' => 'Moderated, threaded discussion on articles.',
                ],
                'theme' => 'blog',
                'demo' => true,
                'order' => 20,
            ],
            'product' => [
                'label' => 'Product or app site',
                'description' => 'A site for a product or app, with the admin and public pages.',
                'suite_description' => 'Features, pricing and changelog pages for a product or app.',
                'packages' => ['capell-app/admin', 'capell-app/frontend'],
                'recommended' => [
                    ...self::SITEMAP,
                    'capell-app/form-builder' => 'Spam-filtered forms with a submissions inbox.',
                    'capell-app/navigation' => 'A visual menu builder for every site and language.',
                    'capell-app/seo-suite' => 'SEO scoring, structured data and redirect management.',
                ],
                'optional' => [
                    'capell-app/blog' => 'Article publishing for release notes and news.',
                    'capell-app/newsletter' => 'Collect and segment subscribers with double opt-in.',
                ],
                'theme' => 'platform',
                'demo' => true,
                'order' => 30,
            ],
            'docs' => [
                'label' => 'Help centre',
                'description' => 'A help centre, with the admin and public pages.',
                'suite_description' => 'A knowledge base readers can search and browse.',
                'packages' => ['capell-app/admin', 'capell-app/frontend'],
                'recommended' => [
                    ...self::SITEMAP,
                    'capell-app/knowledge-base' => 'Collections of articles grouped into a public help centre.',
                    'capell-app/search' => 'A themeable results page and header search field.',
                    'capell-app/navigation' => 'A visual menu builder for every site and language.',
                ],
                'optional' => [
                    'capell-app/seo-suite' => 'SEO scoring, structured data and redirect management.',
                ],
                'theme' => 'knowledge',
                'demo' => true,
                'order' => 40,
            ],
            'agency' => [
                'label' => 'Agency, multi-site',
                'description' => 'Client sites run from one admin, with the public pages.',
                'suite_description' => 'Several client sites from one admin, built from reusable widgets.',
                'packages' => ['capell-app/admin', 'capell-app/frontend'],
                'recommended' => [
                    ...self::SITEMAP,
                    'capell-app/layout-builder' => 'Compose pages visually from reusable widgets and areas.',
                    'capell-app/media-library' => 'One consistent media field and a media-health dashboard.',
                    'capell-app/form-builder' => 'Spam-filtered forms with a submissions inbox.',
                ],
                'optional' => [
                    'capell-app/site-monitor' => 'Uptime, SSL and domain-expiry monitoring.',
                    'capell-app/privacy-center' => 'A system of record for consent and privacy obligations.',
                ],
                'theme' => ThemePackageCandidates::DEFAULT_KEY,
                'demo' => true,
                'order' => 50,
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function defaultExtensionBundles(): array
    {
        return [
            'developer-tools' => [
                'label' => 'Developer tools',
                'description' => 'A content API, health checks and error alerts for the people building and running the site.',
                'packages' => [],
                'recommended' => [
                    'capell-app/api' => 'Read-only JSON access to published pages for a separate front end.',
                    'capell-app/diagnostics' => 'Health dashboards, failed job handling and a permission audit.',
                    'capell-app/exception-reports' => 'Email and webhook alerts for unhandled errors.',
                ],
                'order' => 60,
            ],
            'shop' => [
                'label' => 'Shop',
                'description' => 'Packages for selling online, offered one at a time.',
                'packages' => [],
                'optional' => [
                    'capell-app/shop' => 'The base the other shop packages build on.',
                    'capell-app/shop-storefront' => 'Shop pages for the public site.',
                    'capell-app/shop-stripe' => 'Checkout through Stripe.',
                ],
                'order' => 70,
            ],
        ];
    }
}
