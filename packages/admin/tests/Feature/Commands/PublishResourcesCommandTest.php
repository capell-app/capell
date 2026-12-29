<?php

declare(strict_types=1);

use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Support\Facades\File;

afterEach(fn () => Mockery::close());

it('publishes resources into the application', function (array $options): void {
    $workspace = new OwnedApplicationPaths(app());

    try {
        CapellAdmin::contributeToAdminSurface(
            AdminSurfaceContributionData::resource(PageResource::class, group: 'Page', name: 'PageResource'),
        );

        artisanCommand('capell:admin-publish-resources', [
            ...$options,
            '--force' => true,
            '--no-interaction' => true,
        ])->assertExitCode(0)->run();

        $published = app_path('Filament/Resources/Pages/PageResource.php');

        expect(File::exists($published))->toBeTrue()
            ->and(File::get($published))->toContain('namespace App\\Filament\\Resources\\Pages;')
            ->toContain('class PageResource');
    } finally {
        $workspace->restore();
    }
})->with([
    'every resource' => [[]],
    'by type' => [['--type' => 'Page']],
    'by name' => [['--resource' => 'PageResource']],
]);

it('returns failure for invalid resource', function (): void {
    File::shouldReceive('exists')->zeroOrMoreTimes()->andReturn(false);
    File::shouldReceive('ensureDirectoryExists')->never();
    File::shouldReceive('put')->never();

    artisanCommand('capell:admin-publish-resources', [
        '--resource' => 'NotAResource',
        '--force' => true,
        '--no-interaction' => true,
    ])->assertExitCode(1);
});

it('returns success but does nothing for invalid type', function (): void {
    File::shouldReceive('exists')->zeroOrMoreTimes()->andReturn(false);
    File::shouldReceive('ensureDirectoryExists')->never();
    File::shouldReceive('put')->never();

    artisanCommand('capell:admin-publish-resources', [
        '--type' => 'NotAType',
        '--force' => true,
        '--no-interaction' => true,
    ])->assertExitCode(0);
});

it('reports skipped resources unless force overwrite is requested', function (): void {
    CapellAdmin::contributeToAdminSurface(
        AdminSurfaceContributionData::resource(PageResource::class, group: 'Page', name: 'PageResource'),
    );

    File::shouldReceive('exists')
        ->andReturn(true);

    File::shouldReceive('ensureDirectoryExists')
        ->zeroOrMoreTimes()
        ->andReturn(true);

    File::shouldReceive('put')->never();

    artisanCommand('capell:admin-publish-resources', [
        '--resource' => 'PageResource',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Skipped 1 file')
        ->expectsOutputToContain('Use --force to overwrite skipped files.')
        ->assertExitCode(0);
});

it('reports failed writes when the destination cannot be written', function (): void {
    CapellAdmin::contributeToAdminSurface(
        AdminSurfaceContributionData::resource(PageResource::class, group: 'Page', name: 'PageResource'),
    );

    File::shouldReceive('exists')
        ->andReturn(false);

    File::shouldReceive('ensureDirectoryExists')
        ->zeroOrMoreTimes()
        ->andReturn(true);

    File::shouldReceive('put')
        ->once()
        ->andReturn(false);

    artisanCommand('capell:admin-publish-resources', [
        '--resource' => PageResource::class,
        '--force' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Failed to publish resource')
        ->assertExitCode(0);
});
