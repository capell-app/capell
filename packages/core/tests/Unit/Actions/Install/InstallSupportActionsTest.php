<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\GenerateSitemapAction;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Support\Upgrade\EnsureMorphMapUpgradeStep;
use Capell\Core\Tests\Support\Fixtures\Autoload\InstallSupportActionReporter;
use Capell\Core\Tests\Support\Fixtures\Autoload\WhenBootedShimFallbackTestModel;
use Capell\Core\Tests\Support\Fixtures\Autoload\WhenBootedShimParentBase;
use Capell\Core\Tests\Support\Fixtures\Autoload\WhenBootedShimParentTestModel;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Artisan;

afterEach(function (): void {
    Relation::morphMap([], false);
});

it('generates the sitemaps and reports it', function (): void {
    $generated = false;
    Artisan::command('capell:xml-sitemap', function () use (&$generated): int {
        $generated = true;

        return 0;
    });

    $reporter = new InstallSupportActionReporter;

    GenerateSitemapAction::run($reporter);

    expect($generated)->toBeTrue()
        ->and(array_column($reporter->lines, 0))->toBe(['step', 'report']);
});

it('completes the install step with a clear message when no package provides the sitemap command', function (): void {
    // The command is not in this application, and the fresh-process probe lists no sitemap command either.
    FakeProcessFactory::bind()->push(output: json_encode([
        'commands' => [['name' => 'list']],
        'namespaces' => [['id' => '_global', 'commands' => ['list']]],
    ], JSON_THROW_ON_ERROR));

    $reporter = new InstallSupportActionReporter;

    GenerateSitemapAction::run($reporter);

    expect(array_column($reporter->lines, 0))->toBe(['step', 'report'])
        ->and($reporter->lines[1][1])->toContain('capell-app/site-discovery');
});

it('still fails the sitemap step when the sitemap command itself fails', function (): void {
    Artisan::command('capell:xml-sitemap', fn (): int => 1);

    expect(fn (): mixed => GenerateSitemapAction::run(new InstallSupportActionReporter))
        ->toThrow(RuntimeException::class, 'capell:xml-sitemap');
});

it('adds missing core models to the morph map without removing existing entries', function (): void {
    Relation::morphMap(['existing' => stdClass::class], false);
    CapellCore::shouldReceive('getModels')
        ->andReturn([
            'PageUrl' => 'App\\Models\\PageUrl',
            'SiteDomain' => 'App\\Models\\SiteDomain',
        ]);

    $step = new EnsureMorphMapUpgradeStep;
    $context = new UpgradeContext([], [], []);

    expect($step->id())->toBe('core.ensure-morph-map')
        ->and($step->run($context))->toBeTrue()
        ->and(Relation::morphMap())->toMatchArray([
            'existing' => stdClass::class,
            'page_url' => 'App\\Models\\PageUrl',
            'site_domain' => 'App\\Models\\SiteDomain',
        ]);
});

it('runs boot callbacks immediately when the parent model has no whenBooted helper', function (): void {
    $called = false;

    WhenBootedShimFallbackTestModel::callWhenBooted(function () use (&$called): void {
        $called = true;
    });

    expect($called)->toBeTrue();
});

it('delegates boot callbacks to the parent helper when it exists', function (): void {
    WhenBootedShimParentTestModel::callWhenBooted(fn (): string => 'parent-called');

    expect(WhenBootedShimParentBase::$received)->toBe('parent-called');
});

it('registers page boot callbacks against the concrete model', function (): void {
    Page::clearBootedModels();

    Page::query()->getModel();

    $root = Page::factory()->createOne();
    $child = Page::factory()->site($root->site)->createOne();
    $child->appendToNode($root)->save();

    expect($child->fresh()?->ancestors()->pluck('id')->all())->toContain($root->id)
        ->and($root->fresh()?->descendants()->pluck('id')->all())->toContain($child->id);
});
