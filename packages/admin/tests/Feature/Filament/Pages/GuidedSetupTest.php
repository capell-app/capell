<?php

declare(strict_types=1);

use Capell\Admin\Actions\CreateDefaultPagesAction;
use Capell\Admin\Actions\Dashboard\ResolveFirstRunStateAction;
use Capell\Admin\Actions\Publishing\PublishRecordAction;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\GuidedSetup;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Actions\FirstRun\MarkFreshInstallSitesAction;
use Capell\Core\Actions\FirstRun\PublishGuidedSetupSiteAction;
use Capell\Core\Actions\FirstRun\ReconcileSitePublicationMilestonesAction;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition;
use Capell\Core\Contracts\SiteSpec\SiteSpecApplier;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\GuidedSetupRefusedException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\FirstRun\SitePublicationMilestones;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FirstRun\GuidedSetupFixtureNavigationRenderer;
use Filament\Actions\Action;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Assert;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    CreateDefaultLanguagesAction::run(['en']);
    Queue::fake();
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    config()->set('capell-admin.dashboard.guided_setup.redirect', true);
});

/** A fresh install with its placeholder home. Include the other installer pages when the scenario needs them. */
function guidedSetupSite(bool $withSystemPages = false): Site
{
    $english = Language::query()->where('code', 'en')->firstOrFail();
    $theme = Theme::factory()->createOne(['key' => 'default', 'default' => true]);
    $site = Site::factory()->language($english)->withTranslations($english)->createOne(['theme_id' => $theme->getKey(), 'name' => 'My Laravel App']);
    CreateDefaultPagesAction::run($site->refresh(), $site->languages, $withSystemPages ? null : ['home']);
    // The install's completion marks the sites a first install made.
    MarkFreshInstallSitesAction::run();

    return $site->refresh();
}

/** The installer's pages beside the home page: not found, maintenance and welcome. */
const GUIDED_SETUP_INSTALLER_EXTRA_PAGES = 3;

/** @return array<int, Page> the pages guided setup added, without the install's own pages */
function guidedSetupWrittenPages(Site $site): array
{
    return Page::query()->where('site_id', $site->getKey())->with('translations')->get()
        ->reject(fn (Page $page): bool => in_array($page->translations->first()?->meta['slug'] ?? null, ['/', 'not-found', 'maintenance', 'welcome'], true))
        ->values()->all();
}

it('sends an administrator of a new site from the dashboard to guided setup', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    Livewire::test(CapellDashboard::class)->assertRedirect(GuidedSetup::getUrl());
});

it('sends one redirect when a checklist restore and guided setup are both due, restore first', function (): void {
    $this->actingAsAdmin();
    $user = $this->authenticatedUser();
    guidedSetupSite();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $store->setFirstRunChecklistHidden($user, true);

    // The restore redirect to the plain dashboard comes first, and setup is not also asked for in the same response.
    Livewire::withQueryParams([CapellDashboard::SHOW_FIRST_RUN_CHECKLIST_QUERY => '1'])
        ->test(CapellDashboard::class)
        ->assertRedirect(CapellDashboard::getUrl());

    expect($store->firstRunChecklistHidden($user->refresh()))->toBeFalse();

    // The plain dashboard address then sends the person on to guided setup.
    Livewire::withQueryParams([])->test(CapellDashboard::class)->assertRedirect(GuidedSetup::getUrl());
});

it('keeps the dashboard for a person who may not edit sites', function (): void {
    $this->actingAsUser();
    guidedSetupSite();

    expect(GuidedSetup::canAccess())->toBeFalse();

    Livewire::test(CapellDashboard::class)->assertNoRedirect();
    $this->get(GuidedSetup::getUrl())->assertForbidden();
});

it('keeps the dashboard once the site has been set up or skipped', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();

    Livewire::test(GuidedSetup::class)->call('skip');

    expect(GuidedSetup::canAccess())->toBeFalse()
        ->and(data_get($site->refresh()->meta, 'guided_setup.skipped_at'))->not->toBeNull();

    Livewire::test(CapellDashboard::class)->assertNoRedirect();
});

it('tells the person where to carry on after skipping, with a link to the site settings', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();

    Livewire::test(GuidedSetup::class)->call('skip');

    // Read the sent notification the way Filament's own assertNotified() does.
    resolve(NotificationMailbox::class)->flush();
    $inbox = new Notifications;
    $inbox->mount();
    $inbox->pullNotifications();

    $notification = $inbox->notifications->first(fn (Notification $sent): bool => $sent->getTitle() === __('capell-admin::setup.skipped'));
    $actions = collect($notification?->getActions() ?? []);

    expect($notification)->not->toBeNull()
        ->and($actions->map(fn (Action $action): ?string => $action->getUrl())->all())->toContain(SiteResource::getUrl('edit', ['record' => $site]))
        ->and($actions->map(fn (Action $action): Htmlable|string|null => $action->getLabel())->all())->toContain(__('capell-admin::dashboard.first_run_task_site_action'));
});

it('offers installed page sets, defaults to the install suite and counts the chosen pages', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $site->forceFill(['meta' => [...($site->meta ?? []), 'install_suite' => 'marketing']])->save();

    $page = Livewire::test(GuidedSetup::class);

    expect(collect($page->instance()->presets())->pluck('key')->all())->toContain('service-business', 'shop-front', 'studio');
    $page->assertSet('data.presetKey', 'service-business')
        ->assertSet('data.siteName', 'My Laravel App')
        ->assertSee(__('capell-admin::setup.step_business'))
        ->assertSee(__('capell-admin::setup.skip'))
        ->assertSeeHtml('value="about"')
        ->assertDontSeeHtml('value="home"')
        ->assertSee(__('capell-admin::setup.pages_help'))
        ->assertSet('data.pageSlugs', ['about', 'services', 'reviews', 'contact']);

    expect($page->instance()->reviewBody())->toBe((string) __('capell-admin::setup.review_body', ['count' => 5]));

    $page->set('data.presetKey', 'studio')->assertSet('data.pageSlugs', ['work', 'services', 'about', 'contact']);
    expect(array_keys($page->instance()->pageOptions()))->toBe(['home', 'work', 'services', 'about', 'contact']);
});

it('renders the unsaved site in a sandboxed frame without writing anything', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $before = $site->getRawOriginal();
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $page = Livewire::test(GuidedSetup::class)
        ->set('data.siteName', 'Hartley Dental')
        ->set('data.tagline', 'Family dentist in Leeds')
        ->set('data.primaryColour', '#0f766e');
    $document = new DOMDocument;
    @$document->loadHTML($page->html() ?: '<html></html>');
    $frame = $document->getElementsByTagName('iframe')->item(0);

    Assert::assertInstanceOf(DOMElement::class, $frame);
    expect($frame->getAttribute('sandbox'))->toBe('')
        ->and($frame->hasAttribute('sandbox'))->toBeTrue()
        ->and($frame->getAttribute('title'))->toBe(__('capell-admin::setup.preview_title'));
    $html = $frame->getAttribute('srcdoc');
    expect($html)->toContain('Hartley Dental')->toContain('Family dentist in Leeds')->toContain('#0f766e')
        ->toContain('Why people choose us')->toContain('About us')
        ->not->toContain('wire:')->not->toContain('data-capell-edit')->not->toContain('signature=')
        ->not->toContain('contactEmail')->not->toContain('site_id')->not->toContain('<script');

    $page->set('data.pageSlugs', ['about']);
    @$document->loadHTML($page->html() ?: '<html></html>');
    expect($document->getElementsByTagName('iframe')->item(0)?->getAttribute('srcdoc'))->not->toContain('Our services')
        ->and($site->refresh()->getRawOriginal())->toBe($before)
        ->and($writes)->toBe([]);

    $page->call('skip')->assertRedirect(CapellDashboard::getUrl());
    expect(data_get($site->refresh()->meta, 'guided_setup.skipped_at'))->not->toBeNull();
});

it('updates the selected theme stylesheet and tokens without exposing theme authoring settings', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();
    Theme::factory()->createOne(['key' => 'test-look', 'meta' => ['editor' => ['tokens' => ['primaryColor' => '#abcdef']], 'internal' => 'secret-authoring-value']]);
    resolve(ThemeRegistry::class)->register(new ThemeDefinitionData(
        key: 'test-look',
        name: 'Test look',
        description: '',
        package: 'test-theme',
        previewImage: '',
        tags: [],
        bestFit: [],
        presets: [new ThemePresetData(key: 'default', name: 'Default', description: '', previewImage: '', values: ['surfaceColor' => '#eefaff'])],
        assets: ['css' => 'vendor/test-look/theme.css', 'js' => 'vendor/test-look/editor.js'],
        frontend: ['setupPreviewNavigationRenderer' => GuidedSetupFixtureNavigationRenderer::class],
    ));

    CapellCore::registerPackage('test-theme', path: dirname(__DIR__, 6) . '/tests/fixtures/guided-setup-theme');
    resolve(SiteSpecApplierRegistry::class)->register(new class implements SiteSpecApplier
    {
        #[Override]
        public function key(): string
        {
            return 'navigation';
        }

        #[Override]
        public function apply(CapellSiteSpecData $spec, Site $site, array $pagesBySlug): void
        {
            throw new RuntimeException('Preview must not apply navigation.');
        }
    });
    $page = Livewire::test(GuidedSetup::class)->set('data.themeKey', 'test-look');
    $html = $page->instance()->previewHtml();

    expect($html)->toContain('fixture-theme-navigation')->toContain('fixture-theme-shell')->toContain('vendor/test-look/theme.css')->toContain('#abcdef')->toContain('#eefaff')
        ->not->toContain('secret-authoring-value')->not->toContain('editor.js');

    $page->set('data.primaryColour', '#123456');
    expect($page->instance()->previewHtml())->toContain('#123456');

    $page->set('data.themeKey', 'default');
    expect($page->instance()->previewHtml())->not->toContain('vendor/test-look/theme.css');
});

it('preserves the preview identity and menu for partial or incompatible theme templates', function (string $fixture): void {
    resolve(SiteSpecApplierRegistry::class)->register(new class implements SiteSpecApplier
    {
        #[Override]
        public function key(): string
        {
            return 'navigation';
        }

        #[Override]
        public function apply(CapellSiteSpecData $spec, Site $site, array $pagesBySlug): void
        {
            throw new RuntimeException('A preview must not apply navigation.');
        }
    });
    $this->actingAsAdmin();
    guidedSetupSite();
    Theme::factory()->createOne(['key' => 'partial-theme']);
    resolve(ThemeRegistry::class)->register(new ThemeDefinitionData(
        key: 'partial-theme',
        name: 'Partial theme',
        description: '',
        package: 'partial-theme',
        previewImage: '',
        tags: [],
        bestFit: [],
        presets: [],
        frontend: ['setupPreviewNavigationRenderer' => GuidedSetupFixtureNavigationRenderer::class],
    ));
    CapellCore::registerPackage('partial-theme', path: dirname(__DIR__, 6) . '/tests/fixtures/guided-setup-theme/' . $fixture);

    $html = Livewire::test(GuidedSetup::class)
        ->set('data.siteName', 'Hartley Dental')
        ->set('data.tagline', 'Family dentist in Leeds')
        ->set('data.themeKey', 'partial-theme')
        ->instance()->previewHtml();
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);

    $body = $document->getElementsByTagName('body')->item(0);
    $aboutLinks = $xpath->query('//nav//a[@href="#page-about"]');
    $homeArticles = $xpath->query('//article[@id="page-home"]');
    Assert::assertInstanceOf(DOMElement::class, $body);
    Assert::assertNotFalse($aboutLinks);
    Assert::assertNotFalse($homeArticles);
    $about = $aboutLinks->item(0);
    Assert::assertInstanceOf(DOMElement::class, $about);
    expect($body->textContent)->toContain('Hartley Dental')->toContain('Family dentist in Leeds')
        ->and($about->textContent)->toBe('About')
        ->and($homeArticles->length)->toBe(1);
    if ($fixture === 'navigation-only') {
        expect($html)->toContain('fixture-theme-navigation');
    }

    if ($fixture === 'page-only') {
        expect($html)->toContain('fixture-public-fonts')->toContain('data-heading-font="inter"');
    }
})->with(['navigation-only', 'page-only', 'incompatible-page', 'incompatible-navigation']);

it('keeps the preview usable while answers are incomplete and escapes typed markup', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();
    $page = Livewire::test(GuidedSetup::class)
        ->set('data.siteName', '')
        ->set('data.primaryColour', '#12')
        ->set('data.contactEmail', 'unfinished@');

    expect($page->instance()->previewHtml())->toContain(__('capell-admin::setup.preview_empty_name'));

    $page->set('data.siteName', '<script>parent.alert(1)</script>')
        ->set('data.tagline', '</iframe><img src=x onerror=alert(1)>');
    $document = new DOMDocument;
    @$document->loadHTML($page->instance()->previewHtml());
    expect($document->getElementsByTagName('script')->length)->toBe(0)
        ->and($document->getElementsByTagName('img')->length)->toBe(0)
        ->and($document->getElementsByTagName('h1')->item(0)?->textContent)->toBe('<script>parent.alert(1)</script>');

    $page->set('data.presetKey', 'removed-preset')->call('skip')->assertRedirect(CapellDashboard::getUrl());
});

it('creates the chosen pages as private drafts and offers to open the homepage or publish', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite(withSystemPages: true);

    Livewire::test(GuidedSetup::class)
        ->fillForm([
            'presetKey' => 'service-business',
            'siteName' => 'Hartley Dental',
            'tagline' => 'Family dentist in Leeds',
            'pageSlugs' => ['about', 'contact'],
        ])
        ->call('createPages')
        ->assertHasNoFormErrors()
        ->assertSet('created', true)
        ->assertSet('createdPageCount', 3)
        ->assertSee(__('capell-admin::setup.created'))
        ->assertSee(__('capell-admin::setup.open_home'));

    $site->refresh();
    $drafts = collect(guidedSetupWrittenPages($site));

    expect($site->name)->toBe('Hartley Dental')
        ->and($site->pages()->count())->toBe(3 + GUIDED_SETUP_INSTALLER_EXTRA_PAGES)
        ->and($site->pages()->homePage()->count())->toBe(1)
        ->and(data_get($site->meta, 'guided_setup.completed_at'))->not->toBeNull()
        ->and($drafts)->toHaveCount(2)
        ->and($drafts->every(fn (Page $page): bool => $page->publishVisibilityState() === PublishVisibilityStateEnum::draft))->toBeTrue();
});

it('requires a site name before anything is created', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();

    Livewire::test(GuidedSetup::class)
        ->fillForm(['siteName' => ''])
        ->call('createPages')
        ->assertHasFormErrors(['siteName' => 'required']);

    expect($site->refresh()->pages()->count())->toBe(1);
});

it('reports a failed creation and changes nothing', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();

    Livewire::test(GuidedSetup::class)
        ->fillForm(['primaryColour' => '#0f766e'])
        ->set('data.primaryColour', 'teal')
        ->call('createPages')
        ->assertSet('created', false);

    expect($site->refresh()->name)->toBe('My Laravel App')
        ->and($site->pages()->count())->toBe(1);
});

/**
 * Stands in for the Form Builder extension, which owns the contact form part of a spec.
 *
 * @return ArrayObject<int, mixed> the `packageData.forms` each apply received
 */
function guidedSetupFormsApplier(): ArrayObject
{
    $received = new ArrayObject;

    resolve(SiteSpecApplierRegistry::class)->register(new readonly class($received) implements SiteSpecApplier
    {
        /** @param ArrayObject<int, mixed> $received */
        public function __construct(private ArrayObject $received) {}

        public function key(): string
        {
            return 'forms';
        }

        /** @param array<string, Page> $pagesBySlug */
        public function apply(CapellSiteSpecData $spec, Site $site, array $pagesBySlug): void
        {
            $this->received->append($spec->packageData['forms'] ?? null);
        }
    });

    return $received;
}

it('shows the contact form preview and address only while Contact is selected', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();
    $received = guidedSetupFormsApplier();

    $page = Livewire::test(GuidedSetup::class)->assertFormFieldVisible('contactEmail');
    $preview = $page->instance()->contactFormPreview();

    expect($page->instance()->reviewBody())->toBe((string) __('capell-admin::setup.review_body_form', ['count' => 5]))
        ->and($page->get('data.contactEmail'))->toBe($this->authenticatedUser()->email)
        ->and($preview)->toContain('Contact', 'Email address')
        ->and($page->html())->toContain(e($preview));

    $page->set('data.pageSlugs', ['about'])
        ->assertFormFieldHidden('contactEmail')
        ->assertDontSee((string) __('capell-admin::setup.contact_email'));

    expect($page->instance()->createsContactForm())->toBeFalse()
        ->and($page->instance()->contactFormPreview())->toBe('')
        ->and($page->instance()->reviewBody())->toBe((string) __('capell-admin::setup.review_body', ['count' => 2]))
        ->and($page->html())->not->toContain(e($preview));

    $page->set('data.pageSlugs', ['about', 'contact'])
        ->assertFormFieldVisible('contactEmail')
        ->assertSee((string) __('capell-admin::setup.contact_email'));

    $page->fillForm(['siteName' => 'Hartley Dental', 'contactEmail' => ''])
        ->set('data.pageSlugs', ['about'])
        ->call('createPages')
        ->assertHasNoFormErrors()
        ->assertSet('created', true);

    expect(array_filter($received->getArrayCopy()))->toBeEmpty();
});

it('validates the contact address before creating pages and passes the corrected address to Form Builder', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $received = guidedSetupFormsApplier();

    $page = Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Dental', 'pageSlugs' => ['about', 'contact'], 'contactEmail' => 'reception'])
        ->call('createPages')
        ->assertHasFormErrors(['contactEmail'])
        ->assertSet('created', false);

    expect($received)->toHaveCount(0)
        ->and($site->pages()->count())->toBe(1);

    $page->fillForm(['contactEmail' => 'reception@hartley.test'])
        ->call('createPages')
        ->assertHasNoFormErrors()
        ->assertSet('created', true);

    expect($received)->toHaveCount(1)
        ->and($received[0][0]['notify'])->toBe('reception@hartley.test')
        ->and($received[0][0]['placeOnPage'])->toBe('contact');
});

it('leaves pages private and keeps the dashboard available when publishing is refused', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $page = Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Dental', 'pageSlugs' => ['about']])
        ->call('createPages')
        ->assertSet('created', true);
    app()->instance(AuthorizesPublicationTransition::class, new readonly class implements AuthorizesPublicationTransition
    {
        public function allows(PublicationTransitionRequestData $request): bool
        {
            return false;
        }
    });

    Livewire::test(CapellDashboard::class)->assertNoRedirect()->assertNotNotified(__('capell-admin::setup.awaiting_publication'));
    $page->call('publishSite')->assertSet('sitePublished', false);

    expect(collect(guidedSetupWrittenPages($site))->contains(fn (Page $created): bool => $created->publishVisibilityState() === PublishVisibilityStateEnum::published))->toBeFalse();
});

function liveClientSite(): Site
{
    $english = Language::query()->where('code', 'en')->firstOrFail();
    $site = Site::factory()->language($english)->withTranslations($english)->createOne(['name' => 'Client Co']);
    Page::factory()->home()->site($site)->createOne(['visible_from' => now()->subMonth()]);

    return $site;
}

it('refuses a browser that points setup at another site', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();
    $live = liveClientSite();

    $page = Livewire::test(GuidedSetup::class);

    expect(fn () => $page->set('siteId', $live->getKey()))->toThrow(Exception::class, 'Cannot update locked property')
        ->and(fn () => $page->set('created', true))->toThrow(Exception::class, 'Cannot update locked property');

    expect($live->refresh()->name)->toBe('Client Co')
        ->and(data_get($live->meta, 'guided_setup'))->toBeNull();
});

it('does nothing the second time Create pages is sent, so edits made in between are kept', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $page = Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Dental', 'pageSlugs' => ['about']])
        ->call('createPages')
        ->assertSet('created', true);

    $site->refresh()->update(['name' => 'Renamed by a person']);

    $page->call('createPages')
        ->assertNotified(__('capell-admin::setup.create_failed', ['reason' => __('capell-admin::setup.create_refused_already_set_up')]));

    expect($site->refresh()->name)->toBe('Renamed by a person');
});

it('refuses to publish before the pages have been created', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    // What setup stores is present, so only the check that the pages are waiting to be published can refuse.
    $meta = $site->meta ?? [];
    data_set($meta, 'guided_setup.preset_key', 'service-business');
    data_set($meta, 'guided_setup.page_slugs', ['about']);
    $site->forceFill(['meta' => $meta])->save();

    Livewire::test(GuidedSetup::class)->call('publishSite')->assertForbidden();

    expect(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeFalse();
});

it('refuses a replayed publish once the site is live, so pages taken down since stay private', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $page = Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Dental', 'pageSlugs' => ['about']])
        ->call('createPages')
        ->assertSet('created', true)
        ->call('publishSite')
        ->assertSet('sitePublished', true);
    $published = $page->instance();

    $about = Page::query()->where('site_id', $site->getKey())->notHomePage()->with('translations')->get()
        ->first(fn (Page $created): bool => ($created->translations->first()?->meta['slug'] ?? null) === 'about');
    throw_unless($about instanceof Page, LogicException::class, 'Setup should have created the About page.');
    $about->update(['visible_from' => PublishSentinel::draftValue()]);

    // The same component state sent again, as a saved snapshot would be.
    // The page itself is closed once the site is live; the publish step must refuse on its own as well,
    // so the same component state sent again, as a saved snapshot would be, cannot republish anything.
    $page->call('publishSite')->assertForbidden();
    expect(fn () => $published->publishSite())->toThrow(HttpException::class);

    expect($about->refresh()->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::published);
});

it('reads an uploaded logo from the local disk wherever that disk is rooted', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    // Laravel's default local disk before private files moved under storage/app/private.
    config()->set('filesystems.disks.local.root', storage_path('app'));
    Storage::forgetDisk('local');
    $before = Storage::disk('local')->files('guided-setup');

    try {
        $page = Livewire::test(GuidedSetup::class)
            ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Dental', 'pageSlugs' => ['about'], 'logo' => UploadedFile::fake()->image('logo.png')])
            ->call('createPages')
            ->assertHasNoFormErrors()
            ->assertSet('created', true);

        // Held back until the site is published, so it never reaches a live site early.
        expect($site->refresh()->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(0);

        $page->call('publishSite')->assertSet('sitePublished', true);
    } finally {
        Storage::disk('local')->delete(array_diff(Storage::disk('local')->files('guided-setup'), $before));
    }

    expect($site->refresh()->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(1);
});

it('tells the person what to do next without showing internal error text when creation breaks', function (): void {
    Exceptions::fake();
    $this->actingAsAdmin();
    guidedSetupSite();
    Site::updating(fn () => throw new RuntimeException('SQLSTATE[HY000]: secret table detail'));

    Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Dental'])
        ->call('createPages')
        ->assertSet('created', false)
        ->assertNotified(__('capell-admin::setup.create_failed', ['reason' => __('capell-admin::setup.create_failed_unknown')]))
        ->assertDontSee('secret table detail');

    Exceptions::assertReported(RuntimeException::class);
});

it("does not take the installer's public home page as a sign the site has gone live", function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();

    ReconcileSitePublicationMilestonesAction::run();

    expect(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeFalse()
        ->and(ResolveFirstRunStateAction::run($this->authenticatedUser())->isFirstRun)->toBeTrue()
        ->and(GuidedSetup::isOwed())->toBeTrue();
});

it('never reads a logo path the browser made up, so no server file can be copied into the site', function (string $path): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $secret = storage_path('app/guided-setup-secret.txt');
    file_put_contents($secret, 'APP_KEY=secret');

    try {
        $page = Livewire::test(GuidedSetup::class)
            ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Dental', 'pageSlugs' => ['about']]);

        try {
            $page->set('data.logo', ['x' => $path])->call('createPages');
        } catch (Throwable) {
            // Refusing the state outright is as good as ignoring it.
        }
    } finally {
        @unlink($secret);
    }

    expect($site->refresh()->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(0)
        ->and(Media::query()->where('file_name', 'like', '%secret%')->orWhere('file_name', 'like', '%.env%')->exists())->toBeFalse();
})->with([
    'traversal to the environment file' => ['../../../.env'],
    'traversal to a private file' => ['../guided-setup-secret.txt'],
    'absolute path' => ['/etc/hosts'],
]);

it('records the launch of a site whose setup was skipped once a person has edited its public home page', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    Livewire::test(GuidedSetup::class)->call('skip');
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $home->translations->first()?->update(['content' => '<p>Our own homepage</p>']);
    PageSavedAction::run($home->refresh());

    expect(ResolveFirstRunStateAction::run($this->authenticatedUser())->isFirstRun)->toBeFalse();

    ReconcileSitePublicationMilestonesAction::run();

    expect(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeTrue();
});

it('keeps the placeholder live until the person reopens setup and publishes their pages', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite(withSystemPages: true);
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $placeholder = (string) $home->translations->first()?->content;

    createGuidedSetupPages();

    $home->refresh()->load('translations');
    expect($home->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and((string) $home->translations->first()?->content)->toBe($placeholder);

    Livewire::test(CapellDashboard::class)->assertNoRedirect()->assertNotified(__('capell-admin::setup.awaiting_publication'));
    $this->get(GuidedSetup::getUrl())->assertOk();

    Livewire::test(GuidedSetup::class)
        ->assertSet('created', true)
        ->assertSet('createdPageCount', 2)
        ->assertSet('siteId', $site->getKey())
        ->assertSee(__('capell-admin::setup.open_home'))
        ->call('publishSite')
        ->assertSet('sitePublished', true);

    $home->refresh()->load('translations');
    expect((string) $home->translations->first()?->content)->not->toBe($placeholder)->not->toBe('')
        ->and($site->refresh()->pages()->get()->every(fn (Page $page): bool => $page->publishVisibilityState() === PublishVisibilityStateEnum::published))->toBeTrue()
        ->and(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeTrue();

    expect(fn (): int => PublishGuidedSetupSiteAction::run($site->refresh(), $this->authenticatedUser()))
        ->toThrow(GuidedSetupRefusedException::class);

    Livewire::test(CapellDashboard::class)->assertNoRedirect();
});

function createGuidedSetupPages(): void
{
    Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Dental', 'pageSlugs' => ['about']])
        ->call('createPages')
        ->assertSet('created', true);
}

it('does not trap anyone on setup when the chosen page set is removed after the pages are created', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    $meta = $site->refresh()->meta;
    data_set($meta, 'guided_setup.preset_key', 'a-removed-page-set');
    $site->forceFill(['meta' => $meta])->save();

    Livewire::test(CapellDashboard::class)->assertNoRedirect();
    $this->get(CapellDashboard::getUrl())->assertOk();
    $this->get(GuidedSetup::getUrl())->assertOk();
});

it('keeps offering Publish for the untouched pages after the person edits the home page, and keeps their home page', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $home->translations->first()?->update(['content' => '<p>Written by the person</p>']);
    PageSavedAction::run($home->refresh());

    Livewire::test(CapellDashboard::class)->assertNoRedirect()->assertNotified(__('capell-admin::setup.awaiting_publication'));
    Livewire::test(GuidedSetup::class)->call('publishSite')->assertSet('sitePublished', true);

    expect((string) $home->refresh()->translations()->firstOrFail()->content)->toBe('<p>Written by the person</p>')
        ->and(collect(guidedSetupWrittenPages($site))->every(fn (Page $page): bool => $page->publishVisibilityState() === PublishVisibilityStateEnum::published))->toBeTrue()
        ->and(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeTrue();
});

it('stops offering Publish once the person has touched everything setup created', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    $home = $site->pages()->homePage()->firstOrFail();
    PageSavedAction::run($home);
    foreach (guidedSetupWrittenPages($site) as $page) {
        PublishRecordAction::run($page, $this->authenticatedUser());
    }

    Livewire::test(CapellDashboard::class)->assertNoRedirect()->assertNotNotified(__('capell-admin::setup.awaiting_publication'));
    $this->get(GuidedSetup::getUrl())->assertForbidden();
});

it('settles a site whose setup predates the stored spec, says so once, and never offers Publish', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    $meta = $site->refresh()->meta;
    data_forget($meta, 'guided_setup.spec');
    $site->forceFill(['meta' => $meta])->save();

    Livewire::test(CapellDashboard::class)->assertNoRedirect()
        ->assertNotified(__('capell-admin::setup.stranded'))
        ->assertNotNotified(__('capell-admin::setup.awaiting_publication'));
    $this->get(GuidedSetup::getUrl())->assertForbidden();
    Livewire::test(CapellDashboard::class)->assertNotNotified(__('capell-admin::setup.stranded'));
});

it('opens the dashboard for a site whose home page holds blocks, without taking it for the placeholder', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $home->forceFill(['content_structure_override' => ContentStructure::Blocks->value])->save();
    $home->translations->first()?->update(['content' => [['type' => 'text', 'data' => ['content' => '<p>Blocks</p>']]]]);

    $this->get(CapellDashboard::getUrl())->assertOk();
    Livewire::test(CapellDashboard::class)->assertNoRedirect();
});

it('says the site is published but the logo was not added, and adds it on a second try', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $before = Storage::disk('local')->files('guided-setup');

    try {
        $page = Livewire::test(GuidedSetup::class)
            ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Dental', 'pageSlugs' => ['about'], 'logo' => UploadedFile::fake()->image('logo.png')])
            ->call('createPages');
        config()->set('media-library.disk_name', 'a-disk-that-does-not-exist');

        $page->call('publishSite')
            ->assertSet('sitePublished', true)
            ->assertSet('logoPending', true)
            ->assertNotified(__('capell-admin::setup.logo_not_attached'));

        expect($site->refresh()->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(0)
            ->and(array_diff(Storage::disk('local')->files('guided-setup'), $before))->toHaveCount(1);

        config()->set('media-library.disk_name', 'public');
        $page->call('retryLogo')->assertSet('logoPending', false)->assertNotified(__('capell-admin::setup.logo_attached'));
    } finally {
        Storage::disk('local')->delete(array_diff(Storage::disk('local')->files('guided-setup'), $before));
    }

    expect($site->refresh()->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(1);
});
