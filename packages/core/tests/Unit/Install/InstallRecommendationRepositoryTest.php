<?php

declare(strict_types=1);

use Capell\Core\Actions\GetPluginsAction;
use Capell\Core\Actions\Install\ResolveInstallRecommendationAction;
use Capell\Core\Data\Install\InstallRecommendationData;
use Capell\Core\Data\Install\InstallSkippedPackageData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\InstallPackageLicenceState;
use Capell\Core\Enums\InstallRecommendationAction;
use Capell\Core\Enums\InstallSkipReason;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\InstallRecommendationRepository;
use Capell\Core\Support\Install\InstallSiteTypes;
use Illuminate\Support\Facades\File;

it('normalises configured recommendations and ignores unknown package identities', function (): void {
    useInstallSiteTypes([
        'blog' => [
            'label' => 'Blog',
            'description' => 'A blog bundle.',
            'packages' => ['capell-app/core', 'missing/package'],
            'order' => 2,
        ],
        'invalid' => ['packages' => ['capell-app/core']],
    ]);

    $recommendation = resolve(InstallRecommendationRepository::class)->find('blog');

    expect($recommendation)->toBeInstanceOf(InstallRecommendationData::class)
        ->and($recommendation?->label)->toBe('Blog')
        ->and($recommendation?->packages)->not->toContain('missing/package');
});

it('sorts configured recommendation variants and normalises package strings', function (): void {
    useInstallSiteTypes([
        'ignored-scalar' => 'not a recommendation',
        'missing-description' => ['label' => 'Missing description'],
        10 => [
            'label' => 'Numeric key',
            'description' => 'Numeric keys are ignored.',
        ],
        'first' => [
            'label' => ' First ',
            'description' => ' First description ',
            'packages' => ' capell-app/core, capell-app/core, , missing/package ',
            'theme' => ' foundation ',
            'demo' => true,
            'order' => 1,
        ],
        'second' => [
            'label' => 'Second',
            'description' => 'Second description',
            'packages' => ['capell-app/core'],
            'order' => 0,
        ],
    ]);

    $repository = resolve(InstallRecommendationRepository::class);
    $recommendations = $repository->all();

    expect($recommendations)->toHaveCount(2)
        ->and(array_column($recommendations, 'key'))->toBe(['second', 'first'])
        ->and($recommendations[1]->packages)->toBe(['capell-app/core'])
        ->and($recommendations[1]->theme)->toBe('foundation')
        ->and($recommendations[1]->demo)->toBeTrue()
        ->and($repository->find(null))->toBeNull()
        ->and($repository->find(''))->toBeNull();
});

it('resolves explicit select, confirm, custom, and skip actions', function (): void {
    useInstallSiteTypes([
        'blog' => [
            'label' => 'Blog',
            'description' => 'A blog bundle.',
            'packages' => ['capell-app/core'],
        ],
    ]);

    $repository = resolve(InstallRecommendationRepository::class);

    $action = new ResolveInstallRecommendationAction($repository);

    expect($action->handle(InstallRecommendationAction::Select, 'blog'))->toBe(['capell-app/core'])
        ->and($action->handle(InstallRecommendationAction::Confirm, 'blog'))->toBe(['capell-app/core'])
        ->and($action->handle(InstallRecommendationAction::Custom, customPackages: ['b', 'a', 'b']))->toBe(['b', 'a'])
        ->and($action->handle(InstallRecommendationAction::Custom, customPackages: [' valid ', 123, ' ', 'valid']))->toBe(['valid'])
        ->and($action->handle(InstallRecommendationAction::Custom, customPackages: [' b ', ' ', 42, 'a', 'b']))->toBe(['b', 'a'])
        ->and($action->handle(InstallRecommendationAction::Skip))->toBe([]);

    expect(fn (): array => $action->handle(InstallRecommendationAction::Select, 'missing'))
        ->toThrow(InvalidArgumentException::class);
});

it('normalises recommendation values, ordering, and empty lookups', function (): void {
    useInstallSiteTypes([
        'zulu' => [
            'label' => ' Zulu ',
            'description' => ' Description ',
            'packages' => 'capell-app/core, capell-app/core, , missing/package',
            'theme' => '  ',
            'demo' => 'yes',
            'order' => '10',
        ],
        'alpha' => [
            'label' => 'Alpha',
            'description' => 'Alpha description',
            'packages' => ['capell-app/core'],
            'order' => -1,
        ],
        'invalid-label' => [
            'label' => ' ',
            'description' => 'Ignored',
        ],
        7 => ['label' => 'Ignored', 'description' => 'Ignored'],
        'not-an-array' => 'ignored',
    ]);

    $repository = resolve(InstallRecommendationRepository::class);

    expect($repository->find(null))->toBeNull()
        ->and($repository->find(' '))->toBeNull()
        ->and($repository->all())->toHaveCount(2)
        ->and($repository->all()[0]->key)->toBe('alpha')
        ->and($repository->all()[1]->key)->toBe('zulu')
        ->and($repository->find('zulu'))->toMatchObject([
            'label' => 'Zulu',
            'description' => 'Description',
            'packages' => ['capell-app/core'],
            'theme' => null,
            'demo' => null,
            'order' => 0,
        ]);
});

it('keeps recommended and optional extensions only when they are installed, core or downloadable', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage(name: 'vendor/installed');
    GetPluginsAction::mock()->shouldReceive('handle')->andReturn(collect([
        'vendor/downloadable' => new PackageData(name: 'vendor/downloadable', type: PackageTypeEnum::Plugin),
    ]));
    useInstallSiteTypes([
        'suite' => [
            'label' => 'Suite',
            'description' => 'A suite.',
            'recommended' => [
                'vendor/installed' => 'Already here.',
                'vendor/downloadable' => ' Fetchable. ',
                'vendor/ghost' => 'Nowhere.',
                'capell-app/admin' => 'Trusted core.',
                7 => 'Numeric keys are ignored.',
            ],
            'optional' => 'not a map',
        ],
    ]);

    $suite = collect(resolve(InstallRecommendationRepository::class)->suites())->firstWhere('key', 'suite');

    expect($suite?->recommended)->toBe([
        'vendor/installed' => 'Already here.',
        'vendor/downloadable' => 'Fetchable.',
        'capell-app/admin' => 'Trusted core.',
    ])->and($suite?->optional)->toBe([]);
});

it('offers only installed extensions when the marketplace catalogue cannot be reached', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage(name: 'vendor/installed');
    GetPluginsAction::mock()->shouldReceive('handle')->andThrow(new RuntimeException('offline'));
    useInstallSiteTypes([
        'suite' => [
            'label' => 'Suite',
            'description' => 'A suite.',
            'optional' => ['vendor/installed' => 'Here.', 'vendor/remote' => 'Unreachable.'],
        ],
    ]);

    expect(collect(resolve(InstallRecommendationRepository::class)->suites())->firstWhere('key', 'suite')?->optional)->toBe(['vendor/installed' => 'Here.']);
});

it('ships a curated catalogue whose suites are labelled and give a reason for every extension', function (): void {
    $suites = (new InstallSiteTypes)->siteTypes();

    expect($suites)->not->toBe([]);

    foreach ($suites as $key => $suite) {
        expect($suite['label'] ?? '')->not->toBe('', $key . ' needs a label')
            ->and($suite['description'] ?? '')->not->toBe('', $key . ' needs a description');

        foreach ([...($suite['recommended'] ?? []), ...($suite['optional'] ?? [])] as $package => $reason) {
            expect($package)->toMatch('/^capell-app\/[a-z0-9-]+$/')
                ->and($reason)->not->toBe('', $package . ' needs a reason');
        }
    }
});

it('keeps the cheap lookups free of marketplace calls so the browser installer can use them on every request', function (): void {
    CapellCore::clearPackages();
    GetPluginsAction::mock()->shouldNotReceive('handle');
    useInstallSiteTypes([
        'suite' => [
            'label' => 'Suite',
            'description' => 'A suite.',
            'recommended' => ['vendor/remote' => 'Needs the marketplace to verify.'],
        ],
    ]);

    $repository = resolve(InstallRecommendationRepository::class);

    expect($repository->all())->toHaveCount(1)
        ->and($repository->all()[0]->recommended)->toBe([])
        ->and($repository->find('suite')?->key)->toBe('suite');
});

it('never pre-ticks a download the catalogue does not mark free, so a paid extension cannot abort an install without licence access', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage(name: 'vendor/installed');
    GetPluginsAction::mock()->shouldReceive('handle')->andReturn(collect([
        'vendor/free' => new PackageData(name: 'vendor/free', type: PackageTypeEnum::Plugin, tier: 'free'),
        'vendor/premium' => new PackageData(name: 'vendor/premium', type: PackageTypeEnum::Plugin, tier: 'premium'),
        'vendor/untiered' => new PackageData(name: 'vendor/untiered', type: PackageTypeEnum::Plugin),
    ]));
    useInstallSiteTypes([
        'suite' => [
            'label' => 'Suite',
            'description' => 'A suite.',
            'recommended' => [
                'vendor/installed' => 'Already here.',
                'vendor/free' => 'Free download.',
                'vendor/premium' => 'Paid download.',
                'vendor/untiered' => 'Tier unknown.',
                'capell-app/admin' => 'Trusted core.',
            ],
            'optional' => ['vendor/premium' => 'Paid download.'],
        ],
    ]);

    $suite = collect(resolve(InstallRecommendationRepository::class)->suites())->firstWhere('key', 'suite');

    expect($suite?->mayNeedLicence)->toBe(['vendor/premium', 'vendor/untiered'])
        ->and($suite?->preselectedRecommended())->toBe(['vendor/installed', 'vendor/free', 'capell-app/admin']);
});

it('keeps the browser installer description separate from the richer CLI suite description', function (): void {
    CapellCore::clearPackages();
    GetPluginsAction::mock()->shouldReceive('handle')->andReturn(collect());
    useInstallSiteTypes([
        'suite' => [
            'label' => 'Suite',
            'description' => 'The admin workspace and public frontend.',
            'suite_description' => 'Everything a suite adds when its extensions are ticked.',
        ],
    ]);

    $repository = resolve(InstallRecommendationRepository::class);

    expect($repository->find('suite')?->description)->toBe('The admin workspace and public frontend.')
        ->and($repository->find('suite')?->suiteDescription)->toBeNull()
        ->and($repository->suites()[0]->suiteDescription)->toBe('Everything a suite adds when its extensions are ticked.');
});

it('ships plain-path descriptions that differ from the CLI suite descriptions for every suite with extensions', function (): void {
    foreach ((new InstallSiteTypes)->siteTypes() as $key => $suite) {
        if (($suite['recommended'] ?? []) === [] && ($suite['optional'] ?? []) === []) {
            continue;
        }

        expect($suite['suite_description'] ?? '')->not->toBe('', $key . ' needs a CLI suite description')
            ->and($suite['description'])->not->toBe($suite['suite_description'] ?? '', $key . ' must not promise its extensions on the plain path');
    }
});

it('pre-ticks the free Site Discovery package in every suite that publishes a site, so a default install serves its sitemap', function (string $suiteKey): void {
    CapellCore::clearPackages();
    $catalogue = collect((new InstallSiteTypes)->siteTypes())
        ->flatMap(fn (array $suite): array => array_keys([...($suite['recommended'] ?? []), ...($suite['optional'] ?? [])]))
        ->unique()
        ->mapWithKeys(fn (string $name): array => [$name => new PackageData(
            name: $name,
            type: PackageTypeEnum::Plugin,
            isPaid: $name !== 'capell-app/site-discovery',
        )]);
    GetPluginsAction::mock()->shouldReceive('handle')->andReturn($catalogue);

    $suite = collect(resolve(InstallRecommendationRepository::class)->suites())->firstWhere('key', $suiteKey);

    expect($suite?->recommended)->toHaveKey('capell-app/site-discovery')
        ->and($suite?->recommended['capell-app/site-discovery'])->not->toBe('')
        ->and($suite?->preselectedRecommended())->toBe(['capell-app/site-discovery']);
})->with(['marketing', 'blog', 'product', 'docs', 'agency']);

it('brings the preview with every site type, so an editor sees a change before visitors do', function (): void {
    $siteTypes = (new InstallSiteTypes)->siteTypes();

    expect($siteTypes)->not->toBe([]);
    foreach ($siteTypes as $siteType) {
        expect([...array_flip($siteType['packages'] ?? []), ...($siteType['recommended'] ?? [])])->toHaveKey('capell-app/filament-peek')
            ->and($siteType['optional'] ?? [])->not->toHaveKey('capell-app/filament-peek');
    }
});

it('pre-ticks the free page cache in every site type', function (): void {
    $siteTypes = (new InstallSiteTypes)->siteTypes();

    expect($siteTypes)->not->toBe([]);
    foreach ($siteTypes as $siteType) {
        expect($siteType['recommended'] ?? [])->toHaveKey('capell-app/html-cache')
            ->and($siteType['optional'] ?? [])->not->toHaveKey('capell-app/html-cache');
    }
});

it('reports recommended packages that are neither installed nor downloadable', function (): void {
    useInstallSiteTypes([
        'site' => [
            'label' => 'Site',
            'description' => 'A site bundle.',
            'packages' => ['capell-app/core'],
            'recommended' => [
                'capell-app/core' => 'Always there.',
                'capell-app/preview-only' => 'Not in the public channel.',
            ],
        ],
    ]);
    GetPluginsAction::mock()->shouldReceive('handle')->andReturn(collect());

    $suite = collect(resolve(InstallRecommendationRepository::class)->suites())->firstOrFail(fn (InstallRecommendationData $candidate): bool => $candidate->key === 'site');

    expect($suite->recommended)->toHaveKey('capell-app/core')->not->toHaveKey('capell-app/preview-only')
        ->and($suite->unavailable)->toBe(['capell-app/preview-only'])
        ->and(array_map(fn (InstallSkippedPackageData $skipped): array => [$skipped->package, $skipped->reason], $suite->skippedRecommended()))
        ->toBe([['capell-app/preview-only', InstallSkipReason::NotInPublicChannel]]);
});

it('reports a recommended package left out because it may need a licence', function (): void {
    $suite = new InstallRecommendationData(
        key: 'site',
        label: 'Site',
        description: 'A site bundle.',
        packages: [],
        recommended: ['vendor/paid' => 'Paid.', 'vendor/free' => 'Free.'],
        packageLicenceStates: [
            'vendor/paid' => InstallPackageLicenceState::Required,
            'vendor/free' => InstallPackageLicenceState::Free,
        ],
    );

    expect(array_map(fn (InstallSkippedPackageData $skipped): array => [$skipped->package, $skipped->reason], $suite->skippedRecommended()))
        ->toBe([['vendor/paid', InstallSkipReason::MayNeedLicence]]);
});

it('gives the true reason for a recommended package it leaves out, and asks about a licence only where one is needed', function (InstallPackageLicenceState $state, InstallSkipReason $reason): void {
    $suite = new InstallRecommendationData(
        key: 'site',
        label: 'Site',
        description: 'A site bundle.',
        packages: [],
        recommended: ['vendor/form' => 'A form.'],
        packageLicenceStates: ['vendor/form' => $state],
    );

    expect($suite->skippedRecommended()[0]->reason)->toBe($reason)
        ->and(__('capell-core::install.skipped.cannot_be_downloaded', ['package' => 'vendor/form']))->toContain('vendor/form')->not->toContain('licence')
        ->and(__('capell-core::install.skipped.licence_not_stated', ['package' => 'vendor/form']))->toContain('vendor/form')->not->toContain('licence');
})->with([
    'cannot be downloaded' => [InstallPackageLicenceState::Unavailable, InstallSkipReason::CannotBeDownloaded],
    'the catalogue does not say' => [InstallPackageLicenceState::Unknown, InstallSkipReason::LicenceNotStated],
    'sold' => [InstallPackageLicenceState::Required, InstallSkipReason::MayNeedLicence],
]);

it('offers the five fixed site types, each starting from a free theme', function (): void {
    expect(array_keys((new InstallSiteTypes)->siteTypes()))->toBe(['marketing', 'blog', 'product', 'docs', 'agency'])
        // Foundation and Blog are free; a theme the catalogue sells would stop an install without a licence.
        ->and(array_map(static fn (array $siteType): mixed => $siteType['theme'], (new InstallSiteTypes)->siteTypes()))->toBe([
            'marketing' => 'default',
            'blog' => 'blog',
            'product' => 'default',
            'docs' => 'default',
            'agency' => 'default',
        ]);
});

it('keeps developer tools and shop on the Extensions screen only', function (): void {
    $siteTypes = new InstallSiteTypes;

    expect(array_keys($siteTypes->extensionBundles()))->toBe([...array_keys($siteTypes->siteTypes()), ...InstallSiteTypes::EXTENSION_ONLY_KEYS])
        ->and(array_intersect(InstallSiteTypes::EXTENSION_ONLY_KEYS, array_keys($siteTypes->siteTypes())))->toBe([]);
});

it('ignores site types a host puts in config or in an override file', function (): void {
    config(['capell.install.recommendations' => ['host' => ['label' => 'Host', 'description' => 'From config.', 'packages' => []]]]);
    $path = base_path('capell-install-recommendations.json');
    File::put($path, '{"file":{"label":"File","description":"From a file.","packages":[]}}');

    try {
        $keys = array_map(static fn (InstallRecommendationData $siteType): string => $siteType->key, resolve(InstallRecommendationRepository::class)->all());
    } finally {
        File::delete($path);
    }

    expect($keys)->not->toBe([])
        ->not->toContain('host')
        ->not->toContain('file');
});

it('installs the layout editor with every site type', function (): void {
    $siteTypes = (new InstallSiteTypes)->siteTypes();

    expect($siteTypes)->not->toBe([]);

    foreach ($siteTypes as $siteType) {
        expect($siteType['packages'])->toContain('capell-app/layout-builder');
    }
});

it('recommends only packages a new site gets for free, and calls every paid one paid', function (): void {
    $bundles = (new InstallSiteTypes)->extensionBundles();
    $paid = ['capell-app/comments', 'capell-app/newsletter', 'capell-app/seo-suite', 'capell-app/shop', 'capell-app/shop-storefront', 'capell-app/shop-stripe'];

    foreach ($bundles as $key => $bundle) {
        // A default install that skips a recommended package tells a newcomer about licences they never asked for.
        expect(array_intersect(array_keys($bundle['recommended'] ?? []), $paid))->toBe([], $key);

        foreach ($bundle['optional'] ?? [] as $package => $reason) {
            expect(str_starts_with((string) $reason, 'Paid. '))->toBe(in_array($package, $paid, true), $key . ': ' . $package);
        }
    }

    expect($bundles['marketing']['suite_description'])->not->toContain('SEO');
});
