<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\ResolveFirstRunStateAction;
use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Contracts\Pages\PageEditorProvider;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('widget');

// An install creates the default roles, and drawing a screen does not.
beforeEach(fn (): mixed => SeedRolePresetRolesAction::run());

/**
 * @param  array<string, mixed>  $homeAttributes
 * @return array{0: Site, 1: Page}
 */
function firstRunSite(array $homeAttributes = []): array
{
    $site = Site::factory()->createOne();
    SiteDomain::query()->where('site_id', $site->id)->forceDelete();
    SiteDomain::factory()->site($site)->default()->createOne();
    $home = Page::factory()->home()->site($site)->createOne([
        'visible_from' => PublishSentinel::draftValue(),
        ...$homeAttributes,
    ]);

    return [$site, $home];
}

/** @return array<string, bool> */
function firstRunTaskStates(): array
{
    $state = ResolveFirstRunStateAction::run(auth()->user());

    return collect($state->tasks)->mapWithKeys(fn ($task): array => [$task->key => $task->complete])->all();
}

it('shows the first-run tasks with what to do and why on a fresh install', function (): void {
    $this->actingAsAdmin();
    firstRunSite();

    expect(FirstRunChecklistFilamentWidget::canView())->toBeTrue();

    Livewire::test(FirstRunChecklistFilamentWidget::class)
        ->assertOk()
        ->assertSee(__('capell-admin::dashboard.first_run_heading'))
        ->assertSeeInOrder([
            __('capell-admin::dashboard.first_run_task_site_title'),
            __('capell-admin::dashboard.first_run_task_homepage_title'),
            __('capell-admin::dashboard.first_run_task_logo_title'),
            __('capell-admin::dashboard.first_run_task_team_title'),
            __('capell-admin::dashboard.first_run_task_publish_title'),
        ])
        ->assertSee(__('capell-admin::dashboard.first_run_task_logo_consequence'))
        ->assertSeeHtml('data-first-run-progress')
        ->assertSee(__('capell-admin::dashboard.first_run_description', ['done' => 0, 'total' => 5]))
        ->assertSee(__('capell-admin::dashboard.first_run_next', ['task' => __('capell-admin::dashboard.first_run_task_site_title')]));

    expect(firstRunTaskStates())->toBe([
        'site' => false,
        'homepage' => false,
        'logo' => false,
        'team' => false,
        'publish' => false,
    ]);
});

it('ticks tasks itself as they are done', function (): void {
    $this->actingAsAdmin();
    [$site, $home] = firstRunSite();
    $site->forceFill(['meta' => ['guided_setup' => ['completed_at' => now()->toIso8601String()]]])->save();

    Media::factory()->model($site)->createOne(['collection_name' => MediaCollectionEnum::Logo->value]);
    SiteDomain::query()->where('site_id', $site->id)->update(['domain' => 'example.org']);
    PageRevision::query()->create([
        'page_uuid' => $home->uuid,
        'version' => 1,
        'actor_id' => auth()->id(),
        'summary' => 'Edited',
        'is_rollback' => false,
        'source' => 'edit',
        'occurred_at' => now(),
    ]);

    expect(firstRunTaskStates())->toBe([
        'site' => true,
        'homepage' => true,
        'logo' => true,
        'team' => false,
        'publish' => false,
        'view' => false,
    ]);
});

it('ticks the logo when the site has chosen it from Media', function (): void {
    $this->actingAsAdmin();
    config()->set('filesystems.disks.public.visibility', 'public');
    [$site] = firstRunSite();
    $picture = Media::factory()->model($site)->createOne(['collection_name' => 'uploads', 'disk' => 'public', 'conversions_disk' => 'public', 'mime_type' => 'image/png']);
    expect(firstRunTaskStates()['logo'])->toBeFalse();

    $site->update(['meta' => [...($site->meta ?? []), 'logo_media_id' => $picture->id]]);

    expect(firstRunTaskStates()['logo'])->toBeTrue();
});

function firstRunPageEditor(?string $url, bool $edited): void
{
    app()->instance('tests.page-editor', new readonly class($url, $edited) implements PageEditorProvider
    {
        public function __construct(private ?string $url, private bool $edited) {}

        public function urlFor(Page $page): ?string
        {
            return $this->url;
        }

        public function editedByPerson(Page $page): bool
        {
            return $this->edited;
        }
    });
    app()->tag(['tests.page-editor'], PageEditorProvider::TAG);
}

/** @return array<string, ?string> */
function firstRunTaskUrls(): array
{
    $state = ResolveFirstRunStateAction::run(auth()->user());

    return collect($state->tasks)->mapWithKeys(fn ($task): array => [$task->key => $task->url])->all();
}

it('opens the homepage task in a package page editor when one is offered, and keeps publishing on the form', function (): void {
    $this->actingAsAdmin();
    [, $home] = firstRunSite();
    firstRunPageEditor('https://example.test/admin/pages/1/visual-editor', edited: false);

    $urls = firstRunTaskUrls();

    expect($urls['homepage'])->toBe('https://example.test/admin/pages/1/visual-editor')
        ->and($urls['publish'])->toBe(EditPage::getUrl(['record' => $home]))
        ->and(firstRunTaskStates()['homepage'])->toBeFalse();
});

it('ticks the homepage task once a person has saved in the package page editor', function (): void {
    $this->actingAsAdmin();
    firstRunSite();
    firstRunPageEditor('https://example.test/admin/pages/1/visual-editor', edited: true);

    expect(firstRunTaskStates()['homepage'])->toBeTrue();
});

it('keeps the form editor when the package page editor is not offered for the homepage', function (): void {
    $this->actingAsAdmin();
    [, $home] = firstRunSite();
    firstRunPageEditor(null, edited: true);

    expect(firstRunTaskUrls()['homepage'])->toBe(EditPage::getUrl(['record' => $home]))
        ->and(firstRunTaskStates()['homepage'])->toBeFalse();
});

it('does not count an import or console save of the homepage as done', function (): void {
    $this->actingAsAdmin();
    [, $home] = firstRunSite();
    PageRevision::query()->create(['page_uuid' => $home->uuid, 'version' => 1, 'actor_id' => auth()->id(), 'summary' => 'Imported', 'is_rollback' => false, 'source' => 'import', 'occurred_at' => now()]);
    PageRevision::query()->create(['page_uuid' => $home->uuid, 'version' => 2, 'actor_id' => null, 'summary' => 'Seeded', 'is_rollback' => false, 'source' => 'edit', 'occurred_at' => now()]);

    expect(firstRunTaskStates()['homepage'])->toBeFalse();
});

it('does not count the starter homepage or a local address as a live site to view', function (): void {
    $this->actingAsAdmin();
    [$site] = firstRunSite();
    SiteDomain::query()->where('site_id', $site->id)->update(['domain' => 'shop.test']);

    expect(firstRunTaskStates())->toMatchArray(['homepage' => false])
        ->not->toHaveKey('view');
});

it('leaves first-run state once the homepage is public', function (): void {
    $this->actingAsAdmin();
    [, $home] = firstRunSite();
    $home->forceFill(['visible_from' => now()->subDay()])->saveQuietly();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeFalse()
        ->and(FirstRunChecklistFilamentWidget::canView())->toBeFalse();
});

it('keeps a homepage published only as hidden from search engines in first-run state', function (): void {
    $this->actingAsAdmin();
    [, $home] = firstRunSite();
    $home->forceFill(['visible_from' => now()->subDay(), 'meta' => ['noindex' => true]])->saveQuietly();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeTrue();
});

it('is not first-run when there is no site or homepage yet', function (): void {
    $this->actingAsAdmin();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeFalse();

    Site::factory()->createOne();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeFalse()
        ->and(FirstRunChecklistFilamentWidget::canView())->toBeFalse();
});

it('is not first-run once every accessible site with a homepage is live', function (): void {
    $this->actingAsAdmin();
    $live = Site::factory()->createOne();
    Page::factory()->home()->site($live)->createOne(['visible_from' => now()->subDay()]);

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeFalse();

    firstRunSite();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeTrue();
});

it('treats a robots noindex homepage as not yet public', function (): void {
    $this->actingAsAdmin();
    [, $home] = firstRunSite();
    $home->forceFill(['visible_from' => now()->subDay(), 'meta' => ['robots' => 'noindex,nofollow']])->saveQuietly();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeTrue();
});

it('ticks the homepage task after the homepage is saved as a draft through the admin editor', function (): void {
    $this->actingAsAdmin();
    [$site] = firstRunSite();
    Page::query()->where('site_id', $site->id)->forceDelete();
    $home = Page::factory()->home()->site($site)->withTranslations()->createOne(['visible_from' => PublishSentinel::draftValue()]);

    expect(firstRunTaskStates()['homepage'])->toBeFalse();

    Livewire::test(EditPage::class, ['record' => $home->getRouteKey()])
        ->fillForm(['name' => 'Our new homepage'])
        ->call('saveAsDraft')
        ->assertHasNoFormErrors();

    expect($home->refresh()->name)->toBe('Our new homepage');

    app()->forgetScopedInstances();

    expect(firstRunTaskStates()['homepage'])->toBeTrue();
});

it('ticks Set up your site from guided setup or an imported site spec, and not from skipping it', function (array $meta, bool $expected): void {
    $this->actingAsAdmin();
    [$site] = firstRunSite();
    $site->forceFill(['meta' => $meta])->save();

    expect(firstRunTaskStates()['site'])->toBe($expected);
})->with([
    'nothing recorded' => [[], false],
    'skipped' => [['guided_setup' => ['skipped_at' => '2026-11-12T10:00:00+00:00']], false],
    'guided setup finished' => [['guided_setup' => ['completed_at' => '2026-11-12T10:00:00+00:00']], true],
    'site spec imported' => [['site_spec_applied_hash' => 'abc123'], true],
]);

it('gives someone who can neither change the site nor edit its home page no setup to-dos', function (): void {
    [$site] = firstRunSite();
    SiteDomain::query()->where('site_id', $site->id)->update(['domain' => 'example.org']);
    $reviewer = RealSiteScopedAdminResourceUser::query()->whereKey(test()->createUser()->getKey())->firstOrFail();
    $role = Role::query()->firstOrCreate(['name' => 'reader', 'guard_name' => 'web']);
    $role->givePermissionTo([
        Permission::findOrCreate('ViewAny:Page'),
        Permission::findOrCreate('View:Page'),
    ]);
    $reviewer->assignRoleForSite($site, $role);
    test()->actingAs($reviewer);

    expect(ResolveFirstRunStateAction::run($reviewer)->isFirstRun)->toBeFalse()
        ->and(FirstRunChecklistFilamentWidget::canView())->toBeFalse();
});

it('counts only someone who can open the admin as the team, and shows progress as steps are done', function (): void {
    $this->actingAsAdmin();
    firstRunSite();
    expect(firstRunTaskStates()['team'])->toBeFalse();

    RealSiteScopedAdminResourceUser::query()->create(['name' => 'Customer', 'email' => 'customer@example.org', 'password' => 'secret-password']);
    expect(firstRunTaskStates()['team'])->toBeFalse();

    $this->createUserWithRole('super_admin');

    expect(firstRunTaskStates()['team'])->toBeTrue();
    Livewire::test(FirstRunChecklistFilamentWidget::class)->assertSeeHtml('aria-valuenow="1"');
});

it("does not tick the brand name while the site still has the installer's stand-in", function (): void {
    $this->actingAsAdmin();
    [$site] = firstRunSite();
    $site->forceFill(['meta' => [...($site->meta ?? []), 'guided_setup' => ['completed_at' => now()->toIso8601String()]]])->save();
    expect(firstRunTaskStates()['site'])->toBeTrue();

    $site->update(['name' => InstallSiteName::STAND_IN]);

    expect(firstRunTaskStates()['site'])->toBeFalse();
});

it('links the live site by its own address, scheme and port', function (): void {
    $this->actingAsAdmin();
    [$site] = firstRunSite();
    SiteDomain::query()->where('site_id', $site->id)->update(['domain' => 'example.org', 'scheme' => 'http', 'port' => 8080]);

    $view = collect(ResolveFirstRunStateAction::run(auth()->user())->tasks)->firstWhere('key', 'view');

    expect($view?->url)->toBe(SiteDomain::query()->where('site_id', $site->id)->firstOrFail()->full_url)
        ->and($view?->url)->toContain('example.org');
});
