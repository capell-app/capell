<?php

declare(strict_types=1);

use Capell\Core\Actions\GetPluginsAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\PackageRole;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Support\Install\Cli\InstallPackageSetComposer;
use Capell\Core\Support\Install\ThemePackageCandidates;

it('offers the preferred theme as the default of the theme question without forcing it', function (): void {
    $composer = resolve(InstallPackageSetComposer::class);
    $candidates = $composer->themeCandidates();

    expect($candidates)->toHaveKey(ThemePackageCandidates::NONE_KEY)
        ->and($composer->themePromptDefault($candidates, ThemePackageCandidates::NONE_KEY))->toBe(ThemePackageCandidates::NONE_KEY);
});

it('ignores a preferred theme that is not a known candidate or not given', function (): void {
    $composer = resolve(InstallPackageSetComposer::class);
    $catalogueDefault = resolve(ThemePackageCandidates::class)->defaultThemeKeyForCatalogue();

    expect($composer->themePromptDefault($composer->themeCandidates(), 'no-such-theme'))->toBe($catalogueDefault)
        ->and($composer->themePromptDefault($composer->themeCandidates(), null))->toBe($catalogueDefault);
});

it('never offers or defaults to a theme the catalogue sells, so an install without a licence still finds its theme', function (): void {
    GetPluginsAction::mock()->shouldReceive('handle')->andReturn(collect([
        'capell-app/theme-foundation' => new PackageData(name: 'capell-app/theme-foundation', type: PackageTypeEnum::Theme, themeKey: 'default', isPaid: false, declaredRoles: [PackageRole::DefaultTheme]),
        'capell-app/theme-blog' => new PackageData(name: 'capell-app/theme-blog', type: PackageTypeEnum::Theme, themeKey: 'blog', isPaid: false),
        'capell-app/theme-business' => new PackageData(name: 'capell-app/theme-business', type: PackageTypeEnum::Theme, themeKey: 'business', isPaid: true, installState: 'purchase_required'),
    ]));
    $composer = resolve(InstallPackageSetComposer::class);

    expect($composer->starterThemeOptions())->toHaveKeys(['default', 'blog'])
        ->not->toHaveKey('business')
        ->not->toHaveKey(ThemePackageCandidates::NONE_KEY)
        // A person can still name the paid theme with --theme when they hold its licence.
        ->and($composer->themeCandidates())->toHaveKey('business')
        ->and($composer->themePromptDefault($composer->installableThemeCandidates(), 'business'))->toBe('default');

    GetPluginsAction::clearFake();
});
