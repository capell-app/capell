<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

/**
 * The fixed list of site types `capell:install` offers as its bundle step, and the bundles the
 * Extensions screen shows before single packages.
 *
 * Each site type key is also the `--site-type` value. `packages` always install; `recommended`
 * entries are pre-ticked and `optional` entries are offered unticked, each with a one-line reason
 * (package => reason). Downloads the catalogue does not mark free are never pre-ticked. Each site
 * type names the free theme it starts from (Foundation, or Blog for a blog); --theme overrides it.
 *
 * The lists are data in resources/install/site-types.php, not configuration: a host cannot add or
 * replace site types, and Core source names no optional package. Tests pass their own list to the
 * constructor and bind the instance in the container.
 */
final readonly class InstallSiteTypes
{
    public const string DEFAULT_KEY = 'marketing';

    /** Extensions-screen bundles that are never offered at install. */
    public const array EXTENSION_ONLY_KEYS = ['developer-tools', 'shop'];

    /**
     * @param  array<string, array<string, mixed>>|null  $siteTypes
     * @param  array<string, array<string, mixed>>|null  $extensionBundles
     */
    public function __construct(
        private ?array $siteTypes = null,
        private ?array $extensionBundles = null,
    ) {}

    /**
     * Site types offered at install, keyed by their `--site-type` value, in display order.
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

    /** @return array<string, array<string, mixed>> */
    private function defaultSiteTypes(): array
    {
        return $this->data()['site_types'];
    }

    /** @return array<string, array<string, mixed>> */
    private function defaultExtensionBundles(): array
    {
        return $this->data()['extension_bundles'];
    }

    /**
     * The lists live in resources/install/site-types.php, so Core source names no optional package.
     *
     * @return array{site_types: array<string, array<string, mixed>>, extension_bundles: array<string, array<string, mixed>>}
     */
    private function data(): array
    {
        /** @var array{site_types: array<string, array<string, mixed>>, extension_bundles: array<string, array<string, mixed>>} $data */
        $data = require dirname(__DIR__, 3) . '/resources/install/site-types.php';

        return $data;
    }
}
