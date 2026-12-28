<?php

declare(strict_types=1);

use Capell\Core\Support\Install\Cli\FreshInstallDefaults;
use Capell\Core\Support\Install\Cli\InstallCacheOptionCatalog;
use Capell\Core\Support\Install\Cli\InstallDeveloperToolingChoices;

it('preserves the cache catalogue keys labels commands and defaults', function (): void {
    expect(InstallCacheOptionCatalog::baseOptions())->toBe([
        'all' => __('capell-core::install.cache.all'),
        'page' => __('capell-core::install.cache.page'),
        'config' => __('capell-core::install.cache.config'),
        'views' => __('capell-core::install.cache.views'),
    ])
        ->and(InstallCacheOptionCatalog::optionalOptions())->toBe([
            'admin' => [
                'label' => __('capell-core::install.cache.admin'),
                'command' => 'capell:admin-clear-cache',
            ],
            'components' => [
                'label' => __('capell-core::install.cache.components'),
                'command' => 'capell:clear-components-cache',
            ],
            'widgets' => [
                'label' => __('capell-core::install.cache.widgets'),
                'command' => 'capell:admin-clear-widgets-cache',
            ],
            'configurators' => [
                'label' => __('capell-core::install.cache.configurators'),
                'command' => 'capell:admin-clear-configurators-cache',
            ],
            'filament-components' => [
                'label' => __('capell-core::install.cache.filament_components'),
                'command' => 'filament:clear-cached-components',
            ],
        ])
        ->and(InstallCacheOptionCatalog::defaultKeys())->toBe([
            'page',
            'config',
            'views',
            'admin',
            'components',
            'widgets',
            'configurators',
            'filament-components',
        ]);
});

it('preserves developer tooling choices and prompt metadata', function (): void {
    expect(InstallDeveloperToolingChoices::installationPrompt())->toBe([
        'label' => __('capell-core::install.developer_tooling.installation_label'),
        'default' => false,
        'hint' => __('capell-core::install.developer_tooling.installation_hint'),
    ])
        ->and(InstallDeveloperToolingChoices::boostInstallationPrompt())->toBe([
            'label' => __('capell-core::install.developer_tooling.boost_installation_label'),
            'default' => true,
            'hint' => __('capell-core::install.developer_tooling.boost_installation_hint'),
        ])
        ->and(InstallDeveloperToolingChoices::explicitlyRequested(false)->installDeveloperTooling)->toBeTrue()
        ->and(InstallDeveloperToolingChoices::explicitlyRequested(false)->configureBoostDeveloperTooling)->toBeTrue()
        ->and(InstallDeveloperToolingChoices::explicitlyRequested(true)->configureBoostDeveloperTooling)->toBeFalse()
        ->and(InstallDeveloperToolingChoices::alreadyInstalled()->installDeveloperTooling)->toBeTrue()
        ->and(InstallDeveloperToolingChoices::alreadyInstalled()->configureBoostDeveloperTooling)->toBeFalse()
        ->and(InstallDeveloperToolingChoices::notInstalled()->installDeveloperTooling)->toBeFalse()
        ->and(InstallDeveloperToolingChoices::notInstalled()->configureBoostDeveloperTooling)->toBeFalse();
});

it('treats any supplied credential, address or theme as explicit fresh demo input', function (): void {
    expect(FreshInstallDefaults::hasExplicitDemoInput([
        'url' => null,
        'user' => false,
        'name' => '',
        'email' => null,
        'password' => null,
        'theme' => null,
    ]))->toBeFalse()
        ->and(FreshInstallDefaults::hasExplicitDemoInput(['theme' => 'foundation']))->toBeTrue();
});

it('has written text for every cache option and developer tooling prompt', function (): void {
    $installation = InstallDeveloperToolingChoices::installationPrompt();
    $boost = InstallDeveloperToolingChoices::boostInstallationPrompt();
    $texts = [
        ...array_values(InstallCacheOptionCatalog::baseOptions()),
        ...array_column(InstallCacheOptionCatalog::optionalOptions(), 'label'),
        $installation['label'],
        $installation['hint'],
        $boost['label'],
        $boost['hint'],
    ];

    expect(array_filter($texts, fn (string $text): bool => trim($text) === '' || str_starts_with($text, 'capell-core::')))->toBe([]);
});
