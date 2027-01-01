<?php

declare(strict_types=1);

use Capell\Admin\Actions\CreateDefaultPagesAction;
use Capell\Admin\Actions\Dashboard\ResolveFirstRunStateAction;
use Capell\Admin\Actions\Publishing\PublishRecordAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\GuidedSetup;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Actions\FirstRun\MarkFreshInstallSitesAction;
use Capell\Core\Actions\FirstRun\PublishGuidedSetupSiteAction;
use Capell\Core\Actions\FirstRun\ReconcileSitePublicationMilestonesAction;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\MergeSiteSpecThemeSettingsAction;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition;
use Capell\Core\Contracts\SiteSpec\SiteSpecApplier;
use Capell\Core\Data\FirstRun\GuidedSetupInputData;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\GuidedSetupRefusedException;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\FirstRun\SitePublicationMilestones;
use Capell\Core\Support\Install\InstallHelp;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecPresetRegistry;
use Capell\Tests\Support\ClipboardScriptRunner;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Filament\Actions\Action;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Contracts\Console\Kernel as ConsoleKernelContract;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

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

/** The installer's pages beside the home page: not found and maintenance. */
const GUIDED_SETUP_INSTALLER_EXTRA_PAGES = 2;

/** @return array<int, Page> the pages guided setup added, without the install's own pages */
function guidedSetupWrittenPages(Site $site): array
{
    return Page::query()->where('site_id', $site->getKey())->with('translations')->get()
        ->reject(fn (Page $page): bool => in_array($page->translations->first()?->meta['slug'] ?? null, ['/', 'not-found', 'maintenance'], true))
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
    guidedSetupSite();
    $this->actingAsUser();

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
        ->and($actions->map(fn (Action $action): Htmlable|string|null => $action->getLabel())->all())->toContain(__('capell-admin::dashboard.first_run_task_site_action'))
        // Skipping is a finished action, so the message goes away on its own.
        ->and($notification?->getDuration())->not->toBe('persistent');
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
        ->assertSee('What is this site for?')
        ->assertSee('Example: Booking software for independent gyms.')
        ->assertSee(__('capell-admin::setup.skip'))
        ->assertSeeHtml('value="about"')
        ->assertDontSeeHtml('value="home"')
        ->assertSee(__('capell-admin::setup.pages_help'))
        ->assertSet('data.pageSlugs', ['about', 'services', 'reviews', 'contact']);

    expect($page->instance()->reviewBody())->toContain('4 new pages');

    $page->set('data.presetKey', 'studio')->assertSet('data.pageSlugs', ['work', 'services', 'about', 'contact']);
    expect(array_keys($page->instance()->pageOptions()))->toBe(['home', 'work', 'services', 'about', 'contact']);
});

it('names the kinds of website in German', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();
    app()->setLocale('de');

    Livewire::test(GuidedSetup::class)
        ->assertSee(['Dienstleistung', 'Laden', 'Atelier oder Agentur', 'Startseite, Produkte, Über uns, Anfahrt und Kontakt'])
        ->assertDontSee(['Service business', 'Shop front', 'Home, Work, Services']);
});

it('names a kind of website in English as its page set does', function (): void {
    $texts = require dirname(__DIR__, 4) . '/resources/lang/en/setup.php';

    foreach (resolve(SiteSpecPresetRegistry::class)->all() as $preset) {
        expect($texts['presets'][$preset->key] ?? null)->toBe(['label' => $preset->label, 'description' => $preset->description]);
    }
});

it('creates the chosen pages as private drafts and offers to open the homepage or publish', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite(withSystemPages: true);

    Livewire::test(GuidedSetup::class)
        ->fillForm([
            'presetKey' => 'service-business',
            'siteName' => 'Hartley Bookings',
            'tagline' => 'Booking software for independent gyms',
            'pageSlugs' => ['about', 'contact'],
        ])
        ->call('createPages')
        ->assertHasNoFormErrors()
        ->assertSet('created', true)
        ->assertSet('draftPageCount', 2)
        ->assertSee(__('capell-admin::setup.open_home'));

    $site->refresh();
    $drafts = collect(guidedSetupWrittenPages($site));

    expect($site->name)->toBe('Hartley Bookings')
        ->and($site->pages()->count())->toBe(3 + GUIDED_SETUP_INSTALLER_EXTRA_PAGES)
        ->and($site->pages()->homePage()->count())->toBe(1)
        ->and(data_get($site->meta, 'guided_setup.completed_at'))->not->toBeNull()
        ->and($drafts)->toHaveCount(2)
        ->and($drafts->every(fn (Page $page): bool => $page->publishVisibilityState() === PublishVisibilityStateEnum::draft))->toBeTrue();
});

it('shows the finished card with Publish site as the only primary action', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite(withSystemPages: true);

    $html = Livewire::test(GuidedSetup::class)
        ->fillForm([
            'presetKey' => 'service-business',
            'siteName' => 'Hartley Bookings',
            'tagline' => 'Booking software for independent gyms',
            'pageSlugs' => ['about', 'contact'],
        ])
        ->call('createPages')
        ->assertSet('created', true)
        ->html();

    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($document);
    $query = function (string $expression) use ($xpath): DOMNodeList {
        $nodes = $xpath->query($expression);
        throw_unless($nodes instanceof DOMNodeList, LogicException::class, 'Invalid XPath: ' . $expression);

        return $nodes;
    };
    $card = '//*[contains(concat(" ", normalize-space(@class), " "), " capell-guided-setup-result ")]';
    $primary = [];

    foreach ($query($card . '//*[contains(@class, "fi-btn") and contains(@class, "fi-color-primary") and not(contains(@class, "fi-outlined"))]') as $button) {
        $primary[] = trim((string) preg_replace('/\s+/', ' ', $button->textContent));
    }

    expect($query($card . '//*[contains(@class, "fi-section-header-heading")]')->item(0)?->textContent)
        ->toContain(trans_choice('capell-admin::setup.created', 2, ['count' => 2]))
        ->and($query($card . '//*[contains(@class, "fi-section-header-description")]')->item(0)?->textContent)
        ->toContain(__('capell-admin::setup.created_home_placeholder'))
        ->and($primary)->toBe([(string) __('capell-admin::setup.publish_site')])
        ->and($query($card . '//a[contains(@class, "fi-btn") and contains(@class, "fi-outlined") and contains(., "' . __('capell-admin::setup.open_home') . '")]')->length)->toBe(1)
        ->and($query($card . '//*[contains(@class, "fi-ac")]//a[contains(@class, "fi-link") and @target="_blank" and contains(., "' . __('capell-admin::setup.view_site') . '")]')->length)->toBe(1);
});

it('previews the chosen fonts and colour and stores the pairing where the public head reads it', function (): void {
    $input = new GuidedSetupInputData(presetKey: 'service-business', siteName: 'Acme', typePairing: 'playfair+source-sans', lookPreset: 'bold');
    $spec = CapellSiteSpecData::from(['site' => ['name' => 'Acme'], 'theme' => ['key' => 'default', 'typePairing' => $input->typePairing, 'preset' => $input->lookPreset], 'pages' => []]);
    $theme = Theme::factory()->create(['meta' => []]);

    $meta = MergeSiteSpecThemeSettingsAction::run($theme, $spec)->meta;

    expect(data_get($meta, 'editor.tokens.headingFont'))->toBe('playfair')
        ->and(data_get($meta, 'editor.tokens.bodyFont'))->toBe('source-sans')
        ->and(data_get($meta, 'editor.preset.active'))->toBe('bold');

    $this->actingAsAdmin();
    guidedSetupSite();
    $page = Livewire::test(GuidedSetup::class)->set('data.typePairing', 'playfair+source-sans')->set('data.primaryColour', '#0f766e')->instance();

    expect($page->lookPreview()['headingFont'])->toContain('Playfair Display')
        ->and($page->lookPreview()['bodyFont'])->toContain('Source Sans 3')
        ->and($page->lookPreview()['colour'])->toBe('#0f766e');
});

it('leaves the theme fonts alone when the pairing is not a catalogue pair', function (): void {
    $spec = CapellSiteSpecData::from(['site' => ['name' => 'Acme'], 'theme' => ['key' => 'default', 'typePairing' => 'comic+sans'], 'pages' => []]);
    $theme = Theme::factory()->create(['meta' => []]);

    expect(data_get(MergeSiteSpecThemeSettingsAction::run($theme, $spec)->meta, 'editor.tokens'))->toBeNull();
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

/**
 * Presses Next as a browser does while another request of the page runs: Livewire has marked what waits for any request,
 * and the press goes down from the wizard to the button and back up.
 *
 * @return int how often the wizard was asked for the next step
 */
function guidedSetupPressNextWhileSaving(string $html): int
{
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $button = $page->querySelector('[x-on\\:click*="requestNextStep"] button');
    throw_unless($button instanceof Element, RuntimeException::class, 'The setup page has no Next button.');

    $path = [];

    for ($element = $button; $element instanceof Element; $element = $element->parentElement) {
        $marked = $element->getAttribute('wire:loading.attr');

        if ($marked !== null && ! $element->hasAttribute('wire:target')) {
            $element->setAttribute($marked, 'true');
        }

        $path[] = $element;
    }

    $elements = array_map(static function (Element $element) use ($button, $path): array {
        $down = $element->getAttribute('x-on:click.capture');
        preg_match_all("/closest\('([^']+)'\)/", (string) $down, $selectors);

        return [
            'attributes' => $element->getAttributeNames(),
            'down' => $down,
            'up' => $element->getAttribute('x-on:click'),
            'closest' => array_map(static fn (string $selector): int|false => array_search($button->closest($selector), $path, true), array_combine($selectors[1], $selectors[1])),
        ];
    }, $path);

    $script = <<<'JS_WRAP'
    const path = JSON.parse(process.argv[1])
    const elements = path.map(({ attributes }) => {
        const held = new Set(attributes)
        return { hasAttribute: (name) => held.has(name), removeAttribute: (name) => held.delete(name) }
    })
    let asked = 0
    let stopped = elements[0].hasAttribute('disabled')
    const hear = (index, listener) => {
        if (stopped || !listener) return
        const $event = {
            target: { closest: (selector) => elements[path[index].closest[selector]] ?? null },
            preventDefault() {},
            stopImmediatePropagation: () => (stopped = true),
            stopPropagation: () => (stopped = true),
        }
        const read = (body) => new Function('$el', '$event', 'requestNextStep', body)
        let handler
        try { handler = read('return (' + listener + ')') } catch { handler = read(listener) }
        handler(elements[index], $event, () => (asked += 1))
    }
    for (let index = path.length - 1; index >= 0; index -= 1) hear(index, path[index].down)
    for (let index = 0; index < path.length; index += 1) hear(index, path[index].up)
    console.log(asked)
    JS_WRAP;

    $process = new Process(['node', '--input-type=module', '-e', $script, json_encode($elements, JSON_THROW_ON_ERROR)]);
    $process->mustRun();

    return (int) trim($process->getOutput());
}

it('shows the contact form preview and address only while Contact is selected', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();
    $received = guidedSetupFormsApplier();

    $page = Livewire::test(GuidedSetup::class)->assertFormFieldVisible('contactEmail');
    $preview = $page->instance()->contactFormPreview();

    expect($page->instance()->reviewBody())->toContain('4 new pages')->toContain((string) __('capell-admin::setup.review_extras_form'))
        ->and($page->get('data.contactEmail'))->toBe($this->authenticatedUser()->email)
        ->and($preview)->toContain('Contact', 'Email address')
        ->and($page->html())->toContain(e($preview));

    $page->set('data.pageSlugs', ['about'])
        ->assertFormFieldHidden('contactEmail')
        ->assertDontSee((string) __('capell-admin::setup.contact_email'));

    expect($page->instance()->createsContactForm())->toBeFalse()
        ->and($page->instance()->contactFormPreview())->toBe('')
        ->and($page->instance()->reviewBody())->toContain('1 new page')->not->toContain((string) __('capell-admin::setup.review_extras_form'))
        ->and($page->html())->not->toContain(e($preview));

    $page->set('data.pageSlugs', ['about', 'contact'])
        ->assertFormFieldVisible('contactEmail')
        ->assertSee((string) __('capell-admin::setup.contact_email'));

    $page->fillForm(['siteName' => 'Hartley Bookings', 'contactEmail' => ''])
        ->set('data.pageSlugs', ['about'])
        ->call('createPages')
        ->assertHasNoFormErrors()
        ->assertSet('created', true);

    expect(array_filter($received->getArrayCopy()))->toBeEmpty();
});

it('says beside the address for form messages that it is the own one of the person, and that it can be changed', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();
    guidedSetupFormsApplier();

    $html = Livewire::test(GuidedSetup::class)->assertFormFieldVisible('contactEmail')->html();
    $field = ClipboardScriptRunner::element($html, "//*[contains(concat(' ', normalize-space(@class), ' '), ' fi-fo-field ')][.//input[contains(@id, 'contactEmail')]]");

    expect($field->textContent)->toContain('your own address')->toContain('change it');
});

it('moves on at the first press of Next while the field just left is still saving', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    expect(guidedSetupPressNextWhileSaving(Livewire::test(GuidedSetup::class)->html()))->toBe(1);
});

it('validates the contact address before creating pages and passes the corrected address to Form Builder', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $received = guidedSetupFormsApplier();

    $page = Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about', 'contact'], 'contactEmail' => 'reception'])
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
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about']])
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
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about']])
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
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about']])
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
            ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about'], 'logo' => UploadedFile::fake()->image('logo.png')])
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
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings'])
        ->call('createPages')
        ->assertSet('created', false)
        ->assertDontSee('secret table detail');

    Exceptions::assertReported(RuntimeException::class);
    expect(expectPresent(FilamentNotificationSnapshots::pull()->last())->getTitle())
        ->toContain((string) __('capell-admin::setup.create_failed', ['reason' => '']))
        ->not->toContain('secret table detail');
});

it('gives the person a text to ask for help with when creation breaks, and takes it away once it works', function (): void {
    Exceptions::fake();
    $this->actingAsAdmin();
    guidedSetupSite();
    $breaks = true;
    Site::updating(function () use (&$breaks): void {
        throw_if($breaks, RuntimeException::class, "SQLSTATE[HY000]: General error: 1 no such table: hartley_sites in /home/petra/hartley/database.sqlite (Connection: sqlite, SQL: update sites set name = 'Hartley Bookings')");
    });

    $page = Livewire::test(GuidedSetup::class)
        ->assertDontSeeHtml('data-setup-help')
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings'])
        ->call('createPages')
        ->assertSeeHtml('data-setup-help')
        ->assertSee(__('capell-core::install_help.heading'))
        ->assertSeeHtml(InstallHelp::formUrl());

    expect((string) $page->get('helpText'))->toContain('SQLSTATE[HY000]')->toContain('no such table')
        ->toContain(InstallHelp::SETUP_CREATE_PAGES)
        ->not->toContain('artley')->not->toContain('petra');

    $breaks = false;
    $page->call('createPages')
        ->assertSet('created', true)
        ->assertDontSeeHtml('data-setup-help');
});

it('offers no help for an answer that already says where to go', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    $first = Livewire::test(GuidedSetup::class)->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings']);
    $second = Livewire::test(GuidedSetup::class)->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings']);
    $first->call('createPages')->assertSet('created', true);

    $second->call('createPages')->assertSet('created', false)->assertSet('helpText', null);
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
            ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about']]);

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
        ->assertSet('siteId', $site->getKey())
        ->assertSee(__('capell-admin::setup.open_home'))
        ->call('publishSite')
        ->assertSet('sitePublished', true);

    $home->refresh()->load('translations');
    expect((string) $home->translations->first()?->content)->not->toBe($placeholder)->not->toBe('')
        // Only the home page goes live: the others hold advice, so they wait for the person.
        ->and(collect(guidedSetupWrittenPages($site->refresh()))->map(fn (Page $page): PublishVisibilityStateEnum => $page->publishVisibilityState())->unique()->all())->toBe([PublishVisibilityStateEnum::draft])
        ->and(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeTrue();

    expect(fn (): int => PublishGuidedSetupSiteAction::run($site->refresh(), $this->authenticatedUser()))
        ->toThrow(GuidedSetupRefusedException::class);

    Livewire::test(CapellDashboard::class)->assertNoRedirect();
});

function createGuidedSetupPages(): void
{
    Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about']])
        ->call('createPages')
        ->assertSet('created', true);

    // Save times are whole seconds, and nobody edits a page within the second of the install.
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
}

it('tells somebody who left setup before its Publish, at their next sign-in, that the site waits, until it is published', function (?string $headingTo): void {
    $signIn = function () use ($headingTo): void {
        Auth::guard('web')->logout();
        app()->forgetScopedInstances();
        session()->flush();

        if ($headingTo !== null) {
            session()->put('url.intended', $headingTo);
        }

        Livewire::test(Login::class)->fillForm(['email' => 'owner@example.test', 'password' => 'a-long-password'])->call('authenticate')->assertHasNoFormErrors();
        expect(Auth::guard('web')->check())->toBeTrue();
    };
    Filament::setCurrentPanel(FilamentPanels::get('admin'));
    $this->actingAsAdmin();
    $this->authenticatedUser()->forceFill(['email' => 'owner@example.test', 'password' => Hash::make('a-long-password')])->save();
    guidedSetupSite();
    createGuidedSetupPages();

    $signIn();

    Notification::assertNotified(__('capell-admin::setup.awaiting_publication'));
    Livewire::test(GuidedSetup::class)->call('publishSite')->assertSet('sitePublished', true);

    $signIn();

    Notification::assertNotNotified(__('capell-admin::setup.awaiting_publication'));
})->with([
    'the sign-in leads to the home page editor' => [null],
    'the sign-in leads to a page they asked for' => ['http://localhost/admin/media'],
]);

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

it('keeps offering Publish after the person edits the home page, and keeps their home page', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $home->translations->first()?->update(['content' => '<p>Written by the person</p>']);
    PageSavedAction::run($home->refresh());

    Livewire::test(CapellDashboard::class)->assertNoRedirect()->assertNotified(__('capell-admin::setup.awaiting_publication'));
    Livewire::test(GuidedSetup::class)->call('publishSite')->assertSet('sitePublished', true);

    expect((string) $home->refresh()->translations()->firstOrFail()->content)->toBe('<p>Written by the person</p>')
        ->and(collect(guidedSetupWrittenPages($site))->every(fn (Page $page): bool => $page->publishVisibilityState() === PublishVisibilityStateEnum::draft))->toBeTrue()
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

it('says that setup is finished, not that a role is too small, once the site is set up', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    PageSavedAction::run($site->pages()->homePage()->firstOrFail()->fresh());
    $site->pages()->homePage()->firstOrFail()->translations()->firstOrFail()->update(['title' => 'Our own words']);

    $this->get(GuidedSetup::getUrl())
        ->assertForbidden()
        ->assertSee(__('capell-admin::problem.setup_done_message'))
        ->assertDontSee('Your role');

    // Somebody who may not set a site up still reads that it is their role.
    $this->actingAsUser();
    $this->get(GuidedSetup::getUrl())->assertForbidden()->assertDontSee(__('capell-admin::problem.setup_done_message'));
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
            ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about'], 'logo' => UploadedFile::fake()->image('logo.png')])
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

it('names what setup will add, and what it will not touch, before anything is created', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    $page = Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'tagline' => 'Booking software for independent gyms', 'pageSlugs' => ['about', 'contact']]);
    $summary = $page->instance()->reviewSummary();

    expect($summary)->toMatchArray([
        (string) __('capell-admin::setup.site_name') => 'Hartley Bookings',
        (string) __('capell-admin::setup.one_liner') => 'Booking software for independent gyms',
    ])
        ->and($summary[(string) __('capell-admin::setup.theme')])->not->toBe('')
        ->and($summary[(string) __('capell-admin::setup.review_new_pages')])->toContain('About')->toContain('Contact')
        // Home already exists, so it is not counted as a page setup adds.
        ->and($page->instance()->reviewBody())->toContain('2 new pages')->not->toContain('3 new pages');
    $page->assertSee('Hartley Bookings')->assertSee('Booking software for independent gyms');
});

it('shows the pages instruction above the page choices', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    $html = Livewire::test(GuidedSetup::class)->html();

    $help = mb_strpos($html, (string) __('capell-admin::setup.pages_help'));
    $choices = mb_strpos($html, 'value="about"');

    expect($help)->toBeInt()->and($choices)->toBeInt()->and($help < $choices)->toBeTrue();
});

it('counts the new drafts, says the home page is still the placeholder, and links to the site', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();

    $page = Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about', 'contact']])
        ->call('createPages')
        ->assertSet('created', true)
        ->assertSet('draftPageCount', 2)
        ->assertSet('homeIsPlaceholder', true)
        ->assertSee(__('capell-admin::setup.created_home_placeholder'))
        ->assertSee(__('capell-admin::setup.view_site'));

    expect($page->get('siteUrl'))->toBe($site->refresh()->defaultDomain?->full_url);
    $page->assertSeeHtml('href="' . $page->get('siteUrl') . '"');
});

it('offers the logo retry only once a logo upload has failed, never after a setup without a logo', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['about']])
        ->call('createPages')
        ->assertSet('created', true)
        ->assertSet('logoPending', false)
        ->assertDontSee(__('capell-admin::setup.retry_logo'));
});

/** Whether the last step's row shows as done in the rendered page. */
function tryItRowDone(string $html, string $row): ?bool
{
    if (preg_match('/data-try-it-row="' . preg_quote($row, '/') . '"\s+data-done="(true|false)"/', $html, $match) !== 1) {
        return null;
    }

    return $match[1] === 'true';
}

/** Whether the last step's Finish button is disabled, or null when it is not shown. */
function tryItFinishDisabled(string $html): ?bool
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $buttons = new DOMXPath($document)->query('//button[contains(normalize-space(.), "' . __('capell-admin::setup.try_it_finish') . '")]');
    $button = $buttons instanceof DOMNodeList ? $buttons->item(0) : null;

    return $button instanceof DOMElement ? ($button->hasAttribute('disabled') || $button->getAttribute('aria-disabled') === 'true') : null;
}

/** The person's own save, or a restore from History, as the history index records it. */
function guidedSetupHistoryRow(Page $page, int $actorId, bool $rollback = false): void
{
    // A second later, as a person's save would be: the step counts changes from the second after publishing.
    Date::setTestNow(now()->addSecond());
    PageRevision::query()->create([
        'page_uuid' => $page->uuid,
        'version' => (int) PageRevision::query()->where('page_uuid', $page->uuid)->max('version') + 1,
        'actor_id' => $actorId,
        'summary' => $rollback ? 'Rolled back' : 'Edited',
        'is_rollback' => $rollback,
        'source' => $rollback ? 'rollback' : 'edit',
        'occurred_at' => now(),
    ]);
}

it('ticks publish, change a line and restore only after each is done, and enables Finish only then', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    $home = $site->pages()->homePage()->firstOrFail();
    $actorId = (int) $this->authenticatedUser()->getKey();

    $page = Livewire::test(GuidedSetup::class);
    expect([tryItRowDone($page->html(), 'publish'), tryItRowDone($page->html(), 'edit'), tryItRowDone($page->html(), 'restore')])->toBe([false, false, false])
        ->and($page->html())->toContain(__('capell-admin::setup.try_it_edit_blocked'))
        ->and(tryItFinishDisabled($page->html()))->toBeNull();

    // Publishing opens the home page editor; the last step is still there for whoever comes back to it.
    $page->call('publishSite')->assertSet('sitePublished', true);
    $page = Livewire::test(GuidedSetup::class);
    $html = $page->html();
    expect([tryItRowDone($html, 'publish'), tryItRowDone($html, 'edit'), tryItRowDone($html, 'restore')])->toBe([true, false, false])
        ->and($html)->toContain(__('capell-admin::setup.try_it_restore_blocked'))
        ->and(tryItFinishDisabled($html))->toBeTrue();
    $page->call('finishTryIt')->assertForbidden();

    guidedSetupHistoryRow($home, $actorId);
    $html = Livewire::test(GuidedSetup::class)->html();
    expect([tryItRowDone($html, 'publish'), tryItRowDone($html, 'edit'), tryItRowDone($html, 'restore')])->toBe([true, true, false])
        ->and($html)->toContain('action=versionHistory');

    guidedSetupHistoryRow($home, $actorId, rollback: true);
    $page = Livewire::test(GuidedSetup::class);
    expect([tryItRowDone($page->html(), 'publish'), tryItRowDone($page->html(), 'edit'), tryItRowDone($page->html(), 'restore')])->toBe([true, true, true])
        ->and(tryItFinishDisabled($page->html()))->toBeFalse();

    $page->call('finishTryIt')->assertRedirect(CapellDashboard::getUrl());

    expect(data_get($site->refresh()->meta, 'guided_setup.try_it_closed_at'))->not->toBeNull()
        ->and(ResolveFirstRunStateAction::run($this->authenticatedUser())->isFirstRun)->toBeFalse();
    $this->get(GuidedSetup::getUrl())->assertForbidden();
});

it('closes the last step on Skip for now but keeps the restore task open on the dashboard until it is done', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    Livewire::test(GuidedSetup::class)->call('publishSite')->call('skipTryIt')->assertRedirect(CapellDashboard::getUrl());

    $this->get(GuidedSetup::getUrl())->assertForbidden();
    $state = ResolveFirstRunStateAction::run($this->authenticatedUser());
    $tasks = collect($state->tasks)->keyBy('key');

    expect($state->isFirstRun)->toBeTrue()
        ->and($state->replacesDashboard())->toBeFalse()
        ->and($tasks->keys()->last())->toBe('restore')
        ->and($tasks['publish']->complete)->toBeTrue()
        ->and($tasks['restore']->complete)->toBeFalse()
        ->and($tasks['restore']->url)->toContain('action=versionHistory');

    $home = $site->pages()->homePage()->firstOrFail();
    guidedSetupHistoryRow($home, (int) $this->authenticatedUser()->getKey());
    guidedSetupHistoryRow($home, (int) $this->authenticatedUser()->getKey(), rollback: true);

    expect(ResolveFirstRunStateAction::run($this->authenticatedUser())->isFirstRun)->toBeFalse();
});

it('shows the developer track screen, creates one private sample page and reaches the last step, leaving the business steps as they were', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();

    Livewire::test(GuidedSetup::class)
        ->assertSet('track', 'business')
        ->assertSee(__('capell-admin::setup.step_business'))
        ->assertDontSee(__('capell-admin::setup.developer_create_sample'))
        ->set('track', 'developer')
        ->assertSee(__('capell-admin::setup.developer_create_sample'))
        ->assertSee('php artisan capell:doctor')
        // The export command needs the site, so the line shown runs as copied.
        ->assertSee('php artisan capell:site-spec-export ' . $site->getKey())
        // Each copy button reads its command from the row, so no Blade directive reaches the browser unrendered.
        ->assertDontSee('@js(', false)
        ->assertSeeHtml("command: 'php artisan capell:doctor'")
        ->assertSee('app/Filament/Configurators/Pages')
        ->assertSee(GuidedSetup::DOCS_FRONTEND_URL)
        ->assertDontSee(__('capell-admin::setup.step_business'))
        ->call('createSamplePage')
        ->assertSet('created', true)
        ->assertSee(__('capell-admin::setup.try_it_edit_title', ['page' => 'Sample page']));

    $written = guidedSetupWrittenPages($site->refresh());

    expect($written)->toHaveCount(1)
        ->and($written[0]->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
        ->and(data_get($site->meta, 'guided_setup.try_it_page_uuid'))->toBe((string) $written[0]->uuid);
});

it('copies a developer command on a plain-HTTP host, where the browser has no Clipboard API, and keeps focus on the button', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    $html = Livewire::test(GuidedSetup::class)->set('track', 'developer')->html();
    $button = ClipboardScriptRunner::element($html, "//li[.//*[@data-developer-command][normalize-space() = 'php artisan capell:doctor']]//button");

    $outcome = ClipboardScriptRunner::run($button->getAttribute('x-on:click'), 'missing', ['command' => 'php artisan capell:doctor', 'copied' => false]);

    expect($outcome['error'])->toBeNull()
        ->and($outcome['execCommand'])->toBe([['command' => 'copy', 'value' => 'php artisan capell:doctor', 'selected' => true]])
        ->and($outcome['scope']['copied'])->toBeTrue()
        ->and($outcome['focusReturned'])->toBeTrue();
});

it('opens on the developer track when the install chose it', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $meta = $site->meta;
    data_set($meta, 'guided_setup.fresh_install_at.track', 'developer');
    $site->forceFill(['meta' => $meta])->save();

    Livewire::test(GuidedSetup::class)->assertSet('track', 'developer')->assertSee(__('capell-admin::setup.developer_create_sample'));
});

it('offers the site import command once the optional site importer registers it', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();
    $import = 'php artisan ' . GuidedSetup::IMPORT_SITE_COMMAND . ' https://example.com --plan';

    Livewire::test(GuidedSetup::class)->set('track', 'developer')->assertDontSee($import);

    // The importer is detected by its command alone, so Core never has to name the optional package.
    $kernel = resolve(ConsoleKernelContract::class);
    throw_unless($kernel instanceof ConsoleKernel, LogicException::class, 'Expected the framework console kernel.');
    $kernel->registerCommand(new ClosureCommand(GuidedSetup::IMPORT_SITE_COMMAND . ' {url} {--plan}', static fn (): int => 0));

    Livewire::test(GuidedSetup::class)->set('track', 'developer')->assertSee($import);
});

it('shows only developer commands that exist, so a renamed command fails here', function (): void {
    $registered = array_keys(Artisan::all());

    foreach (GuidedSetup::DEVELOPER_COMMANDS as $command) {
        expect($registered)->toContain(explode(' ', $command)[0]);
    }
});

it('offers restoring a version only to a person who may restore versions, on the setup page and the dashboard', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    Livewire::test(GuidedSetup::class)->call('publishSite')->assertSet('sitePublished', true);
    $home = $site->pages()->homePage()->firstOrFail();

    // May set up the site and edit its pages, but not restore versions.
    $editor = $this->createUserWithPermission(array_map(
        static fn (string $name): PermissionContract => Permission::findOrCreate($name, 'web'),
        ['ViewAny:Site', 'View:Site', 'Update:Site', 'ViewAny:Page', 'View:Page', 'Update:Page'],
    ));
    $editor->assignedSiteIds = collect([(int) $site->getKey()]);
    $this->actingAs($editor);
    guidedSetupHistoryRow($home, (int) $editor->getKey());

    $html = Livewire::test(GuidedSetup::class)->html();
    expect(tryItRowDone($html, 'edit'))->toBeTrue()
        ->and($html)->toContain(__('capell-admin::setup.try_it_restore_not_allowed'))
        ->and($html)->not->toContain('action=versionHistory')
        ->and(collect(ResolveFirstRunStateAction::run($editor)->tasks)->pluck('key')->all())->not->toContain('restore');

    $editor->givePermissionTo([
        Permission::findOrCreate(CapellPermission::RollbackPage->name(), 'web'),
        Permission::findOrCreate(CapellPermission::PublishPage->name(), 'web'),
    ]);

    $html = Livewire::test(GuidedSetup::class)->html();
    expect($html)->toContain('action=versionHistory')
        ->and($html)->not->toContain(__('capell-admin::setup.try_it_restore_not_allowed'))
        ->and(collect(ResolveFirstRunStateAction::run($editor)->tasks)->pluck('key')->all())->toContain('restore');
});

it('asks for the name instead of offering the one the installer stood in with', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite()->update(['name' => InstallSiteName::STAND_IN]);

    Livewire::test(GuidedSetup::class)
        ->assertSet('data.siteName', '')
        ->fillForm(['presetKey' => 'service-business', 'pageSlugs' => []])
        ->call('createPages')
        ->assertHasFormErrors(['siteName' => 'required']);
});

it('opens the finished home page in the editor once the site is published', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();

    Livewire::test(GuidedSetup::class)
        ->call('publishSite')
        ->assertRedirect(GetEditPageResourceUrlAction::run($site->pages()->homePage()->firstOrFail()));
});

it("ticks the home page task after a person's edit, not after setup wrote it", function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    Livewire::test(GuidedSetup::class)->call('publishSite')->assertSet('sitePublished', true);
    $ticked = fn (): ?bool => collect(ResolveFirstRunStateAction::run($this->authenticatedUser())->tasks)->firstWhere('key', 'homepage')?->complete;

    expect($ticked())->toBeFalse();

    guidedSetupHistoryRow($site->pages()->homePage()->firstOrFail(), (int) $this->authenticatedUser()->getKey());

    expect($ticked())->toBeTrue();
});

it('says the same number of new pages before and after making them, without the ones the site has', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $contact = Page::factory()->site($site)->withTranslations($site->language, ['title' => 'Call Sam', 'meta' => ['slug' => 'contact']])->createOne(['name' => 'Contact']);

    $page = Livewire::test(GuidedSetup::class);
    expect(array_keys($page->instance()->pageOptions()))->not->toContain('contact');
    $page->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings']);
    expect($page->instance()->reviewBody())->toContain('3 new pages');

    $page->call('createPages')->assertHasNoFormErrors()->assertSet('draftPageCount', 3);
    expect($contact->refresh()->translations()->firstOrFail()->title)->toBe('Call Sam');
});

it('refuses a main colour that is hard to read on the page', function (string $colour, bool $refused): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    $page = Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'primaryColour' => $colour, 'pageSlugs' => []])
        ->call('createPages');

    $refused
        ? $page->assertHasFormErrors(['primaryColour'])->assertSee(__('capell-admin::setup.colour_hard_to_read'))
        : $page->assertHasNoFormErrors();
})->with(['pale yellow' => ['#fff3a0', true], 'dark teal' => ['#0f766e', false]]);

it('says when the main colour also changes another site with the same theme', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $shared = __('capell-admin::setup.colour_shared');
    $theme = Theme::factory()->create();
    $site->update(['theme_id' => $theme->getKey()]);

    Livewire::test(GuidedSetup::class)->assertDontSee($shared);

    Site::factory()->create(['theme_id' => $theme->getKey()]);

    Livewire::test(GuidedSetup::class)->assertSee($shared);
});

it('names the fonts and logo in the summary, and says when the theme decides', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();
    $page = Livewire::test(GuidedSetup::class);

    expect($page->instance()->lookPreview()['themeDecides'])->toBeTrue();
    $page->assertSee(__('capell-admin::setup.preview_theme_decides'));

    $page->set('data.typePairing', 'fraunces+inter')->set('data.primaryColour', '#0f766e');

    expect($page->instance()->lookPreview()['themeDecides'])->toBeFalse()
        ->and($page->instance()->reviewSummary())->toHaveKey((string) __('capell-admin::setup.fonts'));
    $page->assertDontSee(__('capell-admin::setup.preview_theme_decides'));
});

it('says the home page is offline, and how to put it back, instead of saying the site is live', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    createGuidedSetupPages();
    $home = $site->pages()->homePage()->firstOrFail();
    $home->forceFill(['visible_from' => null, 'visible_until' => now()->subMinute()])->save();
    guidedSetupHistoryRow($home, (int) $this->authenticatedUser()->getKey());

    Livewire::test(GuidedSetup::class)->call('publishSite')->assertSet('sitePublished', false)->assertNoRedirect();

    resolve(NotificationMailbox::class)->flush();
    $inbox = new Notifications;
    $inbox->mount();
    $inbox->pullNotifications();

    $sent = $inbox->notifications->first();

    expect($inbox->notifications->values()->map(fn (Notification $notification): string => (string) $notification->getTitle())->all())->toBe([__('capell-admin::setup.home_offline')])
        ->and($sent?->getBody())->toBe(__('capell-admin::setup.home_offline_body'))
        ->and(collect($sent?->getActions())->map(fn (Action $action): ?string => $action->getUrl())->all())->toBe([GetEditPageResourceUrlAction::run($home)]);
});

it('asks a developer for the name of the site too, and writes it on the home page', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $site->update(['name' => InstallSiteName::STAND_IN]);

    Livewire::test(GuidedSetup::class)
        ->set('track', 'developer')
        ->assertSee(__('capell-admin::setup.site_name'))
        ->call('createSamplePage')
        ->assertHasFormErrors(['siteName' => 'required'], 'developerForm')
        ->assertSet('created', false)
        ->fillForm(['siteName' => 'Hartley Bookings'], 'developerForm')
        ->call('createSamplePage')
        ->assertSet('created', true)
        ->call('publishSite')
        ->assertSet('sitePublished', true);

    expect($site->refresh()->name)->toBe('Hartley Bookings')
        ->and($site->pages()->homePage()->firstOrFail()->translations()->firstOrFail()->title)->toBe('Hartley Bookings');
});

it('takes one email address or phone number for visitors, and repeats it before anything is created', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();
    $page = Livewire::test(GuidedSetup::class);

    expect($page->instance()->reviewSummary()[(string) __('capell-admin::setup.public_contact')])->toBe(__('capell-admin::setup.review_not_set'));

    $page->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => [], 'publicContact' => 'ask for Sam'])
        ->call('createPages')
        ->assertHasFormErrors(['publicContact'])
        ->assertSee(__('capell-admin::setup.public_contact_invalid'))
        ->fillForm(['publicContact' => '020 7946 0018']);

    expect($page->instance()->reviewSummary()[(string) __('capell-admin::setup.public_contact')])->toBe('020 7946 0018');

    $page->call('createPages')->assertHasNoFormErrors()->call('publishSite')->assertSet('sitePublished', true);

    expect((string) $site->pages()->homePage()->firstOrFail()->translations()->firstOrFail()->content)->toContain('Call us on <a href="tel:02079460018">020 7946 0018</a>');
});

it('lets the name of each setup step wrap, so none is cut off', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    Livewire::test(GuidedSetup::class)->assertSeeHtml('capell-guided-setup-wizard');

    expect((string) file_get_contents(dirname(__DIR__, 4) . '/resources/css/capell-admin.css'))
        ->toContain('.capell-guided-setup-wizard .fi-sc-wizard-header-step-text');
});

it('asks before leaving with what was typed, and not once the pages are created', function (): void {
    $this->actingAsAdmin();
    guidedSetupSite();

    $hash = static fn (mixed $data): string => md5((string) str((string) json_encode($data, JSON_UNESCAPED_UNICODE))->replace('\\', ''));

    // The page carries the script that asks; its component holds what counts as saved.
    $this->get(GuidedSetup::getUrl())->assertOk()->assertSee('setUpFilamentUnsavedDataChangesAlert', false);

    $screen = Livewire::test(GuidedSetup::class);
    expect($screen->get('savedDataHash'))->toBe($hash($screen->get('data')));

    $screen->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['contact']]);
    expect($screen->get('savedDataHash'))->not->toBe($hash($screen->get('data')));

    $screen->call('createPages')->assertSet('created', true);
    expect($screen->get('savedDataHash'))->toBe($hash($screen->get('data')));
});

it('skips at once when nothing was typed', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();

    Livewire::test(GuidedSetup::class)
        ->mountAction('skip')
        ->assertActionNotMounted();

    expect(data_get($site->refresh()->meta, 'guided_setup.skipped_at'))->not->toBeNull();
});

it('asks before skipping throws away typed answers', function (): void {
    $this->actingAsAdmin();
    $site = guidedSetupSite();

    $page = Livewire::test(GuidedSetup::class)
        ->set('data.tagline', 'Fresh bread every morning')
        ->mountAction('skip')
        ->assertActionMounted('skip');

    expect($page->instance()->getMountedAction()?->getModalHeading())->toBe(__('capell-admin::setup.skip_confirm_heading'));

    expect(data_get($site->refresh()->meta, 'guided_setup.skipped_at'))->toBeNull();

    $saved = $page->get('savedDataHash');
    $page->callMountedAction();

    // What was typed is let go, so the browser does not ask a second time while leaving.
    expect(data_get($site->refresh()->meta, 'guided_setup.skipped_at'))->not->toBeNull()
        ->and($page->get('savedDataHash'))->not->toBe($saved);
});
