<?php

declare(strict_types=1);

use Capell\Admin\Console\Commands\Concerns\KeepsExistingSetup;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->workspace = new OwnedApplicationPaths(app());
    File::ensureDirectoryExists(base_path('resources/css'));
    File::put(base_path('resources/css/app.css'), '');

    config(['app.name' => 'Laravel', 'app.url' => 'https://example.test']);
    User::factory()->createOne(['email' => 'owner@example.com']);
});

afterEach(function (): void {
    $this->workspace->restore();
});

/** @param array<string, mixed> $options */
function runSetupAgain(array $options = []): string
{
    $exitCode = Artisan::call('capell:admin-setup', [
        '--url' => 'https://example.test',
        '--user' => 'owner@example.com',
        '--skip-shield' => true,
        '--skip-panel-integration' => true,
        '--no-interaction' => true,
        ...$options,
    ]);

    $output = Artisan::output();

    expect($exitCode)->toBe(0, $output);

    return $output;
}

/** Sets a site up and then changes everything setup made, as its owner would. */
function setUpSiteInUse(): Page
{
    runSetupAgain(['--sites' => ['Main Site'], '--languages' => ['en']]);

    Site::query()->sole()->update(['name' => 'Acme Bakery']);
    Language::query()->sole()->update(['name' => 'British English']);

    foreach (Layout::query()->get() as $layout) {
        $layout->update(['name' => 'Our ' . $layout->key, 'meta' => ['description' => 'Our own words']]);
    }

    foreach (Blueprint::query()->get() as $blueprint) {
        $blueprint->update(['name' => 'Our ' . $blueprint->key, 'admin' => ['notes' => 'Our own notes']]);
    }

    $theme = Theme::query()->sole();
    $theme->update(['name' => 'Bakery', 'meta' => [...(array) $theme->meta, 'colors' => ['primary' => '#123456'], 'header' => false]]);

    foreach (Page::query()->whereRelation('blueprint', 'key', '!=', PageTypeEnum::Home->value)->get() as $page) {
        $page->update(['name' => 'Our ' . $page->name, 'meta' => [...(array) $page->meta, 'note' => 'Ours']]);
    }

    $home = Page::query()->homePage()->sole();
    $home->update([
        'name' => 'Shop front',
        'order' => 4,
        'layout_id' => Layout::factory()->createOne(['key' => 'shop-front'])->id,
        'blueprint_id' => Blueprint::query()->where('type', BlueprintSubjectEnum::Page)->where('key', PageTypeEnum::Default->value)->sole()->id,
    ]);
    $home->translations()->sole()->update(['title' => 'Fresh bread', 'content' => '<p>Baked at six.</p>']);

    $settings = AdminSettings::instance();
    $settings->enabled_widgets = [...$settings->enabled_widgets, 'recent_activity' => false];
    $settings->save();

    return $home;
}

/** @return array<string, list<array<string, mixed>>> */
function everythingPeopleWorkOn(): array
{
    $rows = [];

    foreach ([Site::class, SiteDomain::class, Language::class, Theme::class, Blueprint::class, Layout::class, Page::class, Translation::class, PageUrl::class] as $model) {
        $table = (new $model)->getTable();
        $rows[$table] = array_values(DB::table($table)->orderBy('id')->get()->map(fn (stdClass $row): array => (array) $row)->all());
    }

    $rows['widgets'] = [AdminSettings::instance()->refresh()->enabled_widgets];

    return $rows;
}

it('changes nothing on a site in use when setup runs again', function (array $options): void {
    setUpSiteInUse();
    $before = everythingPeopleWorkOn();
    $this->travel(1)->hours();

    $output = runSetupAgain($options);

    expect(everythingPeopleWorkOn())->toBe($before)
        ->and($output)->toContain('This site is already set up. What is there stays as it is. Added: nothing.');
})->with([
    'with the name of the application' => [[]],
    'with the options the installer passes' => [['--sites' => ['Main Site'], '--languages' => ['en'], '--theme' => 'default', '--assets' => ['resources/css/other.css']]],
    'with another name and another address' => [['--sites' => ['Main Site'], '--url' => 'http://localhost']],
]);

it('changes nothing on a site in use when setup runs again and asks its questions', function (): void {
    setUpSiteInUse();
    $before = everythingPeopleWorkOn();

    artisanCommand('capell:admin-setup', [
        '--assets' => ['resources/css/app.css'],
        '--skip-shield' => true,
        '--skip-panel-integration' => true,
    ])
        ->expectsQuestion('What is the URL of the site?', 'https://example.test')
        ->expectsQuestion('What is the email of the super admin user?', 'owner@example.com')
        ->expectsOutput('This site is already set up. What is there stays as it is. Added: nothing.')
        ->assertExitCode(0);

    expect(everythingPeopleWorkOn())->toBe($before);
});

it('changes nothing on a site in use when it is installed again or upgraded', function (string $command, array $options, int $exitCode): void {
    setUpSiteInUse();
    $before = everythingPeopleWorkOn();

    artisanCommand($command, $options)->assertExitCode($exitCode);

    expect(everythingPeopleWorkOn())->toBe($before);
})->with([
    'capell:install refuses' => ['capell:install', ['--url' => 'https://example.test', '--admin-email' => 'owner@example.com', '--no-interaction' => true], Command::FAILURE],
    'capell:admin-install' => ['capell:admin-install', ['--no-interaction' => true], Command::SUCCESS],
    'capell:upgrade' => ['capell:upgrade', ['--force' => true, '--no-clear-cache' => true], Command::SUCCESS],
]);

it('makes only what is missing when setup runs again, and says what it added', function (): void {
    $home = setUpSiteInUse();
    Layout::query()->where('key', LayoutEnum::Results->value)->sole()->forceDelete();
    $before = everythingPeopleWorkOn();

    $output = runSetupAgain(['--languages' => ['en', 'fr'], '--sites' => ['Main Site', 'Second Site']]);

    $after = everythingPeopleWorkOn();

    foreach ($before as $table => $rows) {
        expect(array_slice($after[$table], 0, count($rows)))->toBe($rows, $table);
    }

    expect($output)->toContain('Added: 1 site, 1 language, 1 layout, 3 pages.')
        ->and(Site::query()->pluck('name')->all())->toBe(['Acme Bakery', 'Second Site'])
        ->and(Layout::query()->where('key', LayoutEnum::Results->value)->exists())->toBeTrue()
        ->and($home->translations()->count())->toBe(2)
        ->and(Page::query()->where('site_id', $home->site_id)->count())->toBe(3);
});

it('finishes a setup that stopped before the site had an address', function (): void {
    runSetupAgain(['--sites' => ['Main Site']]);
    PageUrl::query()->forceDelete();
    SiteDomain::query()->forceDelete();

    runSetupAgain(['--sites' => ['Main Site']]);

    expect(Site::query()->count())->toBe(1)
        ->and(SiteDomain::query()->sole()->domain)->toBe('example.test')
        ->and(PageUrl::query()->where('url', '/')->count())->toBe(1);
});

it('finishes a setup that stopped before the site had a language', function (): void {
    runSetupAgain(['--sites' => ['Main Site']]);
    PageUrl::query()->forceDelete();
    SiteDomain::query()->forceDelete();
    Translation::query()->forceDelete();

    runSetupAgain(['--sites' => ['Main Site']]);

    expect(Site::query()->sole()->languages()->count())->toBe(1)
        ->and(SiteDomain::query()->sole()->domain)->toBe('example.test')
        ->and(Page::query()->homePage()->sole()->translations()->count())->toBe(1);
});

it('finishes a setup that stopped before a second language had an address', function (): void {
    $options = ['--sites' => ['Main Site'], '--languages' => ['en', 'fr']];
    runSetupAgain($options);
    $french = Language::query()->where('code', 'fr')->sole();
    PageUrl::query()->where('language_id', $french->id)->forceDelete();
    SiteDomain::query()->where('language_id', $french->id)->forceDelete();

    runSetupAgain($options);

    expect(SiteDomain::query()->where('language_id', $french->id)->count())->toBe(1)
        ->and(SiteDomain::query()->count())->toBe(2);
});

it('never asks for the roles of an application that Capell is added to', function (bool $hasSite): void {
    if ($hasSite) {
        Site::factory()->createOne();
    }

    config(['capell.install.mode' => 'embedded', 'permission.table_names.roles' => 'no_such_table']);

    $command = new class
    {
        use KeepsExistingSetup;

        public function mode(): PermissionSyncMode
        {
            return $this->permissionSyncMode();
        }
    };

    expect($command->mode())->toBe(PermissionSyncMode::Install);
})->with(['on a first install' => false, 'when it runs again' => true]);

it('gives a default role its own permission again after the site lost it', function (): void {
    runSetupAgain(['--skip-shield' => false]);
    Permission::query()->where('name', 'Delete:PageUrl')->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    runSetupAgain(['--skip-shield' => false]);

    expect(Role::findByName('administrator')->hasPermissionTo('Delete:PageUrl'))->toBeTrue();
});

it('does not give a role back what was taken from it when setup runs again', function (string $command, array $options): void {
    runSetupAgain(['--skip-shield' => false]);
    $editor = Role::findByName('editor');
    $editor->revokePermissionTo('Update:Page');

    expect(Artisan::call($command, $options))->toBe(0);

    expect(Role::findByName('editor')->hasPermissionTo('Update:Page'))->toBeFalse()
        ->and(Role::findByName('editor')->permissions()->exists())->toBeTrue();
})->with([
    'capell:admin-setup' => ['capell:admin-setup', ['--url' => 'https://example.test', '--user' => 'owner@example.com', '--skip-panel-integration' => true, '--no-interaction' => true]],
    'capell:admin-install' => ['capell:admin-install', ['--no-interaction' => true]],
]);
