<?php

declare(strict_types=1);

namespace Capell\Core\Data;

use Capell\Core\Enums\FirstRun\GuidedSetupTrack;
use Spatie\LaravelData\Data;

final class InstallInputData extends Data
{
    public function __construct(
        public readonly string $siteUrl,
        /** @var array<string> */
        public readonly array $packages,
        /** @var array<string> */
        public readonly array $languages,
        public readonly bool $demoContent,
        /** @var array<string> */
        public readonly array $cachesToClear,
        public readonly bool $generateSitemap,
        public readonly bool $generateStaticSite,
        /** @var array<string>|null */
        public readonly ?array $demoSites = null,
        /** @var array<string>|null */
        public readonly ?array $demoLanguages = null,
        /** @var array{css: string, js: string}|null */
        public readonly ?array $assets = null,
        public readonly ?int $userId = null,
        public readonly ?NewUserData $newUser = null,
        public readonly bool $seedDefaultData = true,
        public readonly bool $installFilamentPanel = false,
        /** @var array<string> */
        public readonly array $extraPackages = [],
        public readonly bool $integrateAdminPanel = true,
        public readonly ?string $adminPanel = null,
        /** @var array<int, array{in: string, for: string}> */
        public readonly array $adminDiscoverSchemas = [],
        public readonly bool $adminAddColors = true,
        public readonly bool $adminAddWidgets = true,
        public readonly bool $adminAddNavigation = true,
        public readonly bool $rebuildResources = false,
        public readonly bool $freshInstall = false,
        public readonly bool $installWelcomeRoute = false,
        public readonly bool $installDeveloperTooling = false,
        public readonly bool $configureBoostDeveloperTooling = false,
        /** @var array<NewUserData> */
        public readonly array $additionalUsers = [],
        public readonly ?string $selectedThemeKey = null,
        public readonly bool $seedDatabase = false,
        public readonly bool $initialInstallation = false,
        public readonly ?string $siteName = null,
        public readonly ?string $presetKey = null,
        public readonly bool $publish = false,
        public readonly ?string $suiteKey = null,
        /** The guided setup track the install chooses for the person, such as the developer track after a minimal install. */
        public readonly ?GuidedSetupTrack $guidedSetupTrack = null,
        /**
         * The package that declares the developer-tooling role. It is resolved when the input is
         * built, while the Marketplace catalogue is cached, because the install steps clear that cache.
         */
        public readonly ?string $developerToolingPackage = null,
        /**
         * Tables the planned packages declare in `install.legacyTables`, captured with the plan for
         * the same reason as the tooling package.
         *
         * @var list<array{name: string, configKey: string, migration: string}>
         */
        public readonly array $legacyTables = [],
    ) {}
}
