<?php

declare(strict_types=1);

use Capell\Admin\Actions\CreateDefaultPagesAction;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Actions\FirstRun\AttachGuidedSetupLogoAction;
use Capell\Core\Actions\FirstRun\BuildGuidedSetupSpecAction;
use Capell\Core\Actions\FirstRun\CompleteGuidedSetupAction;
use Capell\Core\Actions\FirstRun\MarkFreshInstallSitesAction;
use Capell\Core\Actions\FirstRun\PublishGuidedSetupSiteAction;
use Capell\Core\Actions\FirstRun\RecordInstallSuiteAction;
use Capell\Core\Actions\FirstRun\RecordSitePublishedAction;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupStateAction;
use Capell\Core\Actions\FirstRun\SettleStrandedGuidedSetupAction;
use Capell\Core\Actions\FirstRun\SkipGuidedSetupAction;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Actions\Properties\SetPagePropertyValuesAction;
use Capell\Core\Actions\Publishing\TransitionPublicationAction;
use Capell\Core\Actions\SiteReplicatedAction;
use Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition;
use Capell\Core\Contracts\SiteSpec\SiteSpecApplier;
use Capell\Core\Data\FirstRun\GuidedSetupInputData;
use Capell\Core\Data\FirstRun\GuidedSetupStateData;
use Capell\Core\Data\Properties\PropertyValueData;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\SiteSpecPresetData;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Enums\PropertyType;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\GuidedSetupLogoNotAttachedException;
use Capell\Core\Exceptions\GuidedSetupRefusedException;
use Capell\Core\Exceptions\SiteSpecPublishRefusedException;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Core\Support\FirstRun\GuidedSetupLogo;
use Capell\Core\Support\FirstRun\SitePublicationMilestones;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecPresetRegistry;
use Capell\Core\Support\Upgrade\LiftGuidedSetupHiddenMarksUpgradeStep;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Illuminate\Validation\ValidationException;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    CreateDefaultLanguagesAction::run(['en']);
    Queue::fake();
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
});

function guidedSetupAdmin(): User
{
    return test()->createUserWithRole('super_admin');
}

/** A person's edit of a page, as the editor records it. */
function personRevision(Page $page): void
{
    PageRevision::query()->create([
        'page_uuid' => $page->uuid,
        'version' => (int) PageRevision::query()->where('page_uuid', $page->uuid)->max('version') + 1,
        'actor_id' => guidedSetupAdmin()->getKey(),
        'summary' => 'Edited',
        'is_rollback' => false,
        'source' => 'edit',
        'occurred_at' => now(),
    ]);
}

/**
 * A freshly installed site, built as the install builds it: the admin setup's default pages,
 * then the install's completion, which marks the sites a first install made.
 */
function installedSite(): Site
{
    $english = Language::query()->where('code', 'en')->firstOrFail();
    $theme = Theme::factory()->createOne(['key' => 'default', 'default' => true]);
    $site = Site::factory()->language($english)->withTranslations($english)->createOne(['theme_id' => $theme->getKey(), 'name' => 'My Laravel App']);
    CreateDefaultPagesAction::run($site->refresh(), $site->languages);
    MarkFreshInstallSitesAction::run();

    return $site->refresh();
}

/** The installer's pages beside the home page: not found and maintenance. */
const INSTALLER_EXTRA_PAGES = 2;

/** @return array<int, Page> the pages guided setup added, without the install's own pages */
function guidedSetupPages(Site $site): array
{
    return Page::query()->where('site_id', $site->getKey())->with('translations')->get()
        ->reject(fn (Page $page): bool => in_array($page->translations->first()?->meta['slug'] ?? null, ['/', 'not-found', 'maintenance'], true))
        ->values()->all();
}

function guidedInput(string ...$pageSlugs): GuidedSetupInputData
{
    return new GuidedSetupInputData(
        presetKey: 'service-business',
        siteName: 'Hartley Bookings',
        tagline: 'Booking software for independent gyms',
        primaryColour: '#0f766e',
        pageSlugs: $pageSlugs,
    );
}

/** Stands in for the Navigation extension, which owns the menu part of a spec. */
function registerNavigationApplier(): void
{
    resolve(SiteSpecApplierRegistry::class)->register(new class implements SiteSpecApplier
    {
        public function key(): string
        {
            return 'navigation';
        }

        /** @param array<string, Page> $pagesBySlug */
        public function apply(CapellSiteSpecData $spec, Site $site, array $pagesBySlug): void {}
    });
}

it('leaves the menu out when the Navigation extension is not installed', function (): void {
    $spec = BuildGuidedSetupSpecAction::run(guidedInput('about'));

    expect($spec->navigations)->toBe([]);
});

it('lays a name, one-line description, colour and page choices over the chosen preset', function (): void {
    registerNavigationApplier();

    $spec = BuildGuidedSetupSpecAction::run(guidedInput('about', 'contact'));

    expect($spec->site->name)->toBe('Hartley Bookings')
        ->and($spec->site->description)->toBe('Booking software for independent gyms')
        ->and($spec->theme->colors->primary)->toBe('#0f766e')
        ->and(array_map(fn ($page): string => $page->slug, $spec->pages))->toBe(['home', 'about', 'contact'])
        ->and($spec->navigations[0]->pageSlugs)->toBe(['home', 'about', 'contact'])
        ->and($spec->initialVisibility)->toBe('private');
});

it('always creates the home page, even when no page is ticked', function (): void {
    $spec = BuildGuidedSetupSpecAction::run(guidedInput());

    expect(array_map(fn ($page): string => $page->slug, $spec->pages))->toBe(['home']);
});

it('refuses a preset that is not registered', function (): void {
    BuildGuidedSetupSpecAction::run(new GuidedSetupInputData(presetKey: 'missing', siteName: 'Hartley Bookings'));
})->throws(InvalidArgumentException::class);

it('refuses a colour that is not a hex value', function (): void {
    BuildGuidedSetupSpecAction::run(new GuidedSetupInputData(presetKey: 'service-business', siteName: 'Hartley Bookings', primaryColour: 'teal'));
})->throws(ValidationException::class);

it('creates the chosen pages as private drafts on the existing site and records that setup is done', function (): void {
    $site = installedSite();
    $user = guidedSetupAdmin();

    expect(ResolveGuidedSetupStateAction::run($user)->needsSetup)->toBeTrue();

    CompleteGuidedSetupAction::run(guidedInput('about', 'contact'), $site);

    $site->refresh();
    $slugs = $site->pages()->with('translations')->get()
        ->map(fn (Page $page): ?string => $page->translations->first()?->meta['slug'] ?? null)
        ->filter()->sort()->values()->all();

    expect($site->name)->toBe('Hartley Bookings')
        ->and($slugs)->toBe(['/', 'about', 'contact', 'maintenance', 'not-found'])
        ->and(collect(guidedSetupPages($site))->every(fn (Page $page): bool => $page->publishVisibilityState() !== PublishVisibilityStateEnum::published))->toBeTrue()
        ->and($site->pages()->homePage()->firstOrFail()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and(data_get($site->meta, 'guided_setup.preset_key'))->toBe('service-business')
        ->and(data_get($site->meta, 'guided_setup.completed_at'))->not->toBeNull()
        ->and(ResolveGuidedSetupStateAction::run($user)->needsSetup)->toBeFalse();
});

it('creates and publishes the pages of every kind of site when a package made two pages with one address', function (string $presetKey): void {
    $site = installedSite();
    allowPublishing();

    // Blog adds an archive page and an author page, both at the address "*".
    foreach (['Archive', 'Author'] as $name) {
        $page = Page::factory()->site($site)->withTranslations($site->language)->createOne(['name' => $name]);
        $translation = $page->translations()->firstOrFail();
        Translation::withoutEvents(fn () => $translation->update(['meta' => array_merge($translation->meta ?? [], ['slug' => '*'])]));
    }

    CompleteGuidedSetupAction::run(new GuidedSetupInputData(presetKey: $presetKey, siteName: 'Hartley Bookings', pageSlugs: ['about', 'contact']), $site);

    expect(data_get($site->refresh()->meta, 'guided_setup.page_uuids'))->not->toBeEmpty();

    PublishGuidedSetupSiteAction::run($site, guidedSetupAdmin());

    expect(data_get($site->refresh()->meta, 'guided_setup.published_at'))->not->toBeNull();
})->with('kinds of site');

it('holds the uploaded logo back from the site until it is published', function (): void {
    $site = installedSite();
    Storage::fake(GuidedSetupLogo::DISK);
    Storage::disk(GuidedSetupLogo::DISK)->put('guided-setup/logo.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z3h8AAAAASUVORK5CYII=', true));

    CompleteGuidedSetupAction::run(guidedInput(), $site, 'guided-setup/logo.png');

    expect($site->refresh()->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(0)
        ->and(data_get($site->meta, 'guided_setup.logo'))->toBe('guided-setup/logo.png');
});

it('accepts a held logo only from inside the guided setup directory and only as an image', function (string $stored): void {
    Storage::fake(GuidedSetupLogo::DISK);
    Storage::disk(GuidedSetupLogo::DISK)->put('secret.txt', 'APP_KEY=secret');
    Storage::disk(GuidedSetupLogo::DISK)->put('guided-setup/notes.txt', 'not an image');
    Storage::disk(GuidedSetupLogo::DISK)->put('outside.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z3h8AAAAASUVORK5CYII=', true));

    expect(GuidedSetupLogo::path($stored))->toBeNull();
})->with(['guided-setup/../secret.txt', '../secret.txt', 'secret.txt', '/etc/hosts', 'guided-setup/notes.txt', 'outside.png', 'guided-setup/../outside.png', '']);

it('leaves the site untouched when the spec is refused', function (): void {
    $site = installedSite();
    $pages = $site->pages()->count();

    try {
        CompleteGuidedSetupAction::run(new GuidedSetupInputData(presetKey: 'service-business', siteName: 'Hartley Bookings', primaryColour: 'teal'), $site);
    } catch (ValidationException) {
        // Expected: the colour is not a hex value.
    }

    expect($site->refresh()->name)->toBe('My Laravel App')
        ->and($site->pages()->count())->toBe($pages)
        ->and(data_get($site->meta, 'guided_setup.completed_at'))->toBeNull()
        ->and(data_get($site->meta, 'guided_setup.preset_key'))->toBeNull();
});

it('stops asking once setup is skipped', function (): void {
    $site = installedSite();
    $user = guidedSetupAdmin();

    SkipGuidedSetupAction::run($site);

    expect(ResolveGuidedSetupStateAction::run($user)->needsSetup)->toBeFalse()
        ->and($site->pages()->count())->toBe(1 + INSTALLER_EXTRA_PAGES);
});

it("still asks while the only public home page is the install's untouched placeholder", function (): void {
    $site = installedSite();
    $home = $site->pages()->homePage()->firstOrFail();

    expect($home->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->needsSetup)->toBeTrue();
});

it('never offers setup to a site the install did not mark, such as one installed before the mark existed', function (): void {
    $site = installedSite();
    $meta = $site->meta ?? [];
    Arr::forget($meta, ResolveGuidedSetupStateAction::FRESH_INSTALL_META_KEY);
    $site->forceFill(['meta' => $meta])->save();

    expect(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->needsSetup)->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::refusalFor($site->refresh()))->toBe(ResolveGuidedSetupStateAction::REASON_SET_UP);

    expect(fn (): mixed => CompleteGuidedSetupAction::run(guidedSetupInput(), $site))->toThrow(GuidedSetupRefusedException::class)
        ->and(data_get($site->refresh()->meta, 'guided_setup.completed_at'))->toBeNull();
});

it('never asks about a site that was built from an imported site spec', function (): void {
    $site = installedSite();
    $site->forceFill(['meta' => ['site_spec_hash' => 'abc123']])->save();

    expect(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->needsSetup)->toBeFalse();
});

it('does not ask when there is no site yet', function (): void {
    expect(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->needsSetup)->toBeFalse();
});

it('remembers the install suite once and offers it to guided setup', function (): void {
    $site = installedSite();

    RecordInstallSuiteAction::run('marketing');
    RecordInstallSuiteAction::run('blog');

    expect(data_get($site->refresh()->meta, 'install_suite'))->toBe('marketing')
        ->and(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->suiteKey)->toBe('marketing');
});

it('records nothing when the install had no suite', function (): void {
    $site = installedSite();

    RecordInstallSuiteAction::run(null);
    RecordInstallSuiteAction::run('  ');

    expect(data_get($site->refresh()->meta, 'install_suite'))->toBeNull();
});

it('reuses the installer home page instead of creating a second one', function (): void {
    $site = installedSite();
    $home = $site->pages()->homePage()->firstOrFail();

    CompleteGuidedSetupAction::run(guidedInput('about'), $site);

    expect($site->pages()->homePage()->count())->toBe(1)
        ->and($site->pages()->count())->toBe(2 + INSTALLER_EXTRA_PAGES)
        ->and($site->pages()->homePage()->firstOrFail()->is($home))->toBeTrue();
});

it('applies every shipped preset to a freshly installed site', function (string $presetKey): void {
    $site = installedSite();
    $preset = resolve(SiteSpecPresetRegistry::class)->get($presetKey);
    $slugs = array_column($preset?->spec['pages'] ?? [], 'slug');

    CompleteGuidedSetupAction::run(new GuidedSetupInputData(presetKey: $presetKey, siteName: 'Hartley Bookings', pageSlugs: $slugs), $site);

    expect($site->refresh()->pages()->count())->toBe(count($slugs) + INSTALLER_EXTRA_PAGES);
})->with(['service-business', 'shop-front', 'studio']);

/**
 * Stands in for the Form Builder extension, which owns the contact form part of a spec.
 *
 * @return ArrayObject<int, array<string, mixed>> what each apply received under `packageData.forms`
 */
function registerFormsApplier(): ArrayObject
{
    $received = new ArrayObject;

    resolve(SiteSpecApplierRegistry::class)->register(new readonly class($received) implements SiteSpecApplier
    {
        /** @param ArrayObject<int, array<string, mixed>> $received */
        public function __construct(private ArrayObject $received) {}

        public function key(): string
        {
            return 'forms';
        }

        /** @param array<string, Page> $pagesBySlug */
        public function apply(CapellSiteSpecData $spec, Site $site, array $pagesBySlug): void
        {
            $this->received->append(['forms' => $spec->packageData['forms'] ?? null, 'pages' => array_keys($pagesBySlug)]);
        }
    });

    return $received;
}

it('gives every shipped preset a contact form placed on its contact page', function (string $presetKey): void {
    $forms = resolve(SiteSpecPresetRegistry::class)->get($presetKey)?->spec['packageData']['forms'] ?? null;

    expect($forms)->toBeArray()->toHaveCount(1)
        ->and($forms[0]['handle'])->toBe('contact')
        ->and($forms[0]['placeOnPage'])->toBe('contact')
        ->and(array_column($forms[0]['fields'], 'type'))->toContain('email', 'textarea');
})->with(['service-business', 'shop-front', 'studio']);

it('adds the contact form, sent to the address given, when the Form Builder extension is installed', function (): void {
    registerFormsApplier();

    $spec = BuildGuidedSetupSpecAction::run(new GuidedSetupInputData(
        presetKey: 'service-business',
        siteName: 'Hartley Bookings',
        pageSlugs: ['contact'],
        contactEmail: 'reception@hartley.test',
    ));

    expect($spec->packageData['forms'])->toHaveCount(1)
        ->and($spec->packageData['forms'][0]['handle'])->toBe('contact')
        ->and($spec->packageData['forms'][0]['placeOnPage'])->toBe('contact')
        ->and($spec->packageData['forms'][0]['notify'])->toBe('reception@hartley.test');
});

it('leaves the contact form out when the Form Builder extension is not installed', function (): void {
    $spec = BuildGuidedSetupSpecAction::run(new GuidedSetupInputData(presetKey: 'service-business', siteName: 'Hartley Bookings', pageSlugs: ['contact'], contactEmail: 'reception@hartley.test'));

    expect($spec->packageData)->not->toHaveKey('forms');
});

it('leaves the contact form out when the contact page is not chosen', function (): void {
    registerFormsApplier();

    $spec = BuildGuidedSetupSpecAction::run(guidedInput('about'));

    expect($spec->packageData)->not->toHaveKey('forms');
});

it('refuses a contact address that is not an email address', function (): void {
    registerFormsApplier();

    BuildGuidedSetupSpecAction::run(new GuidedSetupInputData(presetKey: 'service-business', siteName: 'Hartley Bookings', pageSlugs: ['contact'], contactEmail: 'reception'));
})->throws(ValidationException::class);

it('hands the contact form to the Form Builder extension with the created contact page', function (): void {
    $site = installedSite();
    $received = registerFormsApplier();

    CompleteGuidedSetupAction::run(new GuidedSetupInputData(
        presetKey: 'service-business',
        siteName: 'Hartley Bookings',
        pageSlugs: ['about', 'contact'],
        contactEmail: 'reception@hartley.test',
    ), $site);

    expect($received)->toHaveCount(1)
        ->and(data_get($received->getArrayCopy(), '0.forms.0.notify'))->toBe('reception@hartley.test')
        ->and(data_get($received->getArrayCopy(), '0.pages'))->toContain('contact');
});

it('keeps a site awaiting publication from the moment its pages are created until it is published', function (): void {
    $site = installedSite();
    $actor = guidedSetupAdmin();
    $state = resolve(ResolveGuidedSetupStateAction::class);

    expect($state->awaitingPublication($actor))->toBeNull();

    CompleteGuidedSetupAction::run(guidedInput(), $site);

    expect($state->awaitingPublication($actor)?->is($site))->toBeTrue();

    // A go-live recorded some other way does not take away Publish: only setup's own publish does.
    RecordSitePublishedAction::run((int) $site->getKey());

    expect($state->awaitingPublication($actor)?->is($site))->toBeTrue();

    $meta = $site->refresh()->meta ?? [];
    data_set($meta, 'guided_setup.published_at', now()->toIso8601String());
    $site->forceFill(['meta' => $meta])->save();

    expect($state->awaitingPublication($actor))->toBeNull();
});

it('stops taking the home page as the placeholder once a person edits it', function (): void {
    $site = installedSite();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $home = $site->pages()->homePage()->firstOrFail();

    expect(ResolveGuidedSetupStateAction::isPlaceholderHome($site->refresh(), $home))->toBeTrue();

    $this->travel(1)->seconds();
    editAsPerson($home, '<p>Written by the person</p>');

    expect(ResolveGuidedSetupStateAction::isPlaceholderHome($site, $home->refresh()))->toBeFalse();
});

it('leaves a home page alone that was written directly, with no revision, after the install', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $home = $site->pages()->homePage()->firstOrFail();
    $this->travel(1)->seconds();
    // As the inline editor saves it: the translation alone, with no page save and no revision.
    $translation = $home->translations()->firstOrFail();
    $translation->title = 'Our own title';
    $translation->content = '<p>Our own words</p>';
    $translation->save();

    expect(PageRevision::query()->where('page_uuid', $home->uuid)->whereNotNull('actor_id')->where('source', 'edit')->exists())->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::placeholderHome($site->refresh()))->toBeNull()
        ->and(ResolveGuidedSetupStateAction::make()->awaitingPublication(guidedSetupAdmin())?->is($site))->toBeTrue();

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    $translation->refresh();
    expect($translation->title)->toBe('Our own title')
        ->and((string) $translation->content)->toBe('<p>Our own words</p>')
        ->and(createdPage($site, 'about')->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);
});

it('does not take a home page as the placeholder once one of its translations is deleted', function (): void {
    $site = installedSite();
    $home = $site->pages()->homePage()->firstOrFail();
    $home->translations()->firstOrFail()->delete();

    expect(ResolveGuidedSetupStateAction::isPlaceholderHome($site->refresh(), $home->refresh()))->toBeFalse();
});

it('does not take another home page with the same copy as the placeholder', function (): void {
    $site = installedSite();
    $mark = data_get($site->meta, ResolveGuidedSetupStateAction::FRESH_INSTALL_META_KEY);
    $home = $site->pages()->homePage()->firstOrFail();

    expect($mark['home_uuid'] ?? null)->toBe((string) $home->uuid);

    $meta = $site->meta;
    data_set($meta, ResolveGuidedSetupStateAction::FRESH_INSTALL_META_KEY . '.home_uuid', (string) Str::uuid());
    $site->forceFill(['meta' => $meta])->save();

    expect(ResolveGuidedSetupStateAction::isPlaceholderHome($site->refresh(), $home))->toBeFalse();
});

it('writes the spec home page over the placeholder and records the go-live when a private spec is published from the command line', function (): void {
    $site = installedSite();
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $placeholder = (string) $home->translations->first()?->content;
    app()->instance(AuthorizesPublicationTransition::class, new readonly class implements AuthorizesPublicationTransition
    {
        public function allows(PublicationTransitionRequestData $request): bool
        {
            return true;
        }
    });
    $user = config('auth.providers.users.model')::factory()->createOne();
    $path = (string) tempnam(sys_get_temp_dir(), 'capell-guided-spec-');
    file_put_contents($path, json_encode(BuildGuidedSetupSpecAction::run(guidedInput('about'), $site)->toArray(), JSON_THROW_ON_ERROR));

    try {
        $command = $this->artisan('capell:site-spec-import', ['spec' => $path, '--site' => (string) $site->getKey(), '--publish' => true, '--user' => $user->email]);
        assert($command instanceof PendingCommand);
        $command->assertExitCode(0)->run();
    } finally {
        unlink($path);
    }

    $home->refresh()->load('translations');

    expect((string) $home->translations->first()?->content)->not->toBe($placeholder)
        ->and(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeTrue();
});

it('keeps the copy of a site it replicates free of setup and go-live state', function (): void {
    $site = installedSite();
    RecordSitePublishedAction::run((int) $site->getKey());

    $replica = SiteReplicatedAction::run($site->refresh(), ['name' => 'Copy']);

    expect(data_get($replica->meta, 'guided_setup'))->toBeNull()
        ->and(data_get($replica->meta, 'first_run.published_at'))->toBeNull()
        ->and(data_get($site->refresh()->meta, 'first_run.published_at'))->not->toBeNull();
});

it('never asks about a site that has gone live, even if its home page is private again', function (): void {
    $site = installedSite();
    $user = guidedSetupAdmin();

    expect(ResolveGuidedSetupStateAction::run($user)->needsSetup)->toBeTrue();

    resolve(SitePublicationMilestones::class)->record((int) $site->getKey(), CarbonImmutable::now());

    expect(ResolveGuidedSetupStateAction::run($user)->needsSetup)->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::make()->awaitingPublication($user))->toBeNull();
});

it('keeps meta recorded since the site was loaded when setup is skipped from a stale copy', function (): void {
    $site = installedSite();
    $stale = Site::query()->findOrFail($site->getKey());
    RecordInstallSuiteAction::run('marketing');

    SkipGuidedSetupAction::run($stale);

    $meta = $site->refresh()->meta;

    expect(data_get($meta, 'install_suite'))->toBe('marketing')
        ->and(data_get($meta, 'guided_setup.skipped_at'))->toBeString();
});

it('refuses to skip setup on a site that has gone live', function (): void {
    $site = installedSite();
    resolve(SitePublicationMilestones::class)->record((int) $site->getKey(), CarbonImmutable::now());

    expect(fn (): mixed => SkipGuidedSetupAction::run($site))->toThrow(GuidedSetupRefusedException::class)
        ->and(data_get($site->refresh()->meta, 'guided_setup.skipped_at'))->toBeNull();
});

it('tells the first-run checklist and guided setup the same thing about a site being set up', function (): void {
    $site = installedSite();

    expect(ResolveGuidedSetupStateAction::isSetUp($site))->toBeFalse();

    SkipGuidedSetupAction::run($site);

    expect(ResolveGuidedSetupStateAction::isSetUp($site->refresh()))->toBeFalse();

    $site->forceFill(['meta' => [...($site->meta ?? []), 'guided_setup' => ['completed_at' => now()->toIso8601String()]]])->save();

    expect(ResolveGuidedSetupStateAction::isSetUp($site->refresh()))->toBeTrue();
});

function guidedSetupInput(): GuidedSetupInputData
{
    return new GuidedSetupInputData(presetKey: 'service-business', siteName: 'Harbour Plumbing', pageSlugs: ['about']);
}

it('refuses to run twice, so a repeated submit cannot overwrite edits made in between', function (): void {
    $site = installedSite();

    CompleteGuidedSetupAction::run(guidedSetupInput(), $site);

    $about = Page::query()->where('site_id', $site->getKey())->notHomePage()->with('translations')->get()
        ->first(fn (Page $page): bool => $page->translations->contains(fn (Translation $translation): bool => ($translation->meta['slug'] ?? null) === 'about'));
    throw_unless($about instanceof Page, LogicException::class, 'Setup should have created the About page.');
    $translation = $about->translations->first();
    throw_unless($translation instanceof Translation, LogicException::class, 'The About page should have a translation.');
    $translation->forceFill(['title' => 'Written by a person'])->save();

    expect(fn (): mixed => CompleteGuidedSetupAction::run(guidedSetupInput(), $site))
        ->toThrow(GuidedSetupRefusedException::class)
        ->and($translation->refresh()->title)->toBe('Written by a person');
});

it('refuses a live site, whatever the request says', function (): void {
    $site = installedSite();
    $site->pages()->get()->each(fn (Page $page) => $page->update(['visible_from' => now()->subDay()]));
    resolve(SitePublicationMilestones::class)->record((int) $site->getKey(), CarbonImmutable::now());

    expect(fn (): mixed => CompleteGuidedSetupAction::run(guidedSetupInput(), $site))
        ->toThrow(GuidedSetupRefusedException::class)
        ->and(data_get($site->refresh()->meta, 'guided_setup.completed_at'))->toBeNull()
        ->and($site->pages()->count())->toBe(1 + INSTALLER_EXTRA_PAGES);
});

it('does not owe setup to an unlaunched site that holds a page a person made, and refuses it if forced', function (): void {
    $site = installedSite();
    $about = Page::factory()->site($site)->createOne(['visible_from' => PublishSentinel::draftValue()]);
    personRevision($about);
    $user = guidedSetupAdmin();

    expect(ResolveGuidedSetupStateAction::run($user)->needsSetup)->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::hasExistingWork($site))->toBeTrue();

    expect(fn (): mixed => CompleteGuidedSetupAction::run(guidedSetupInput(), $site))
        ->toThrow(GuidedSetupRefusedException::class, 'already has pages or edits')
        ->and($site->pages()->count())->toBe(2 + INSTALLER_EXTRA_PAGES)
        ->and($about->refresh()->exists)->toBeTrue();
});

it('owes setup to a site the install marked, with only the pages the install made', function (): void {
    $site = installedSite();

    expect($site->pages()->count())->toBe(1 + INSTALLER_EXTRA_PAGES)
        ->and(ResolveGuidedSetupStateAction::isFreshInstall($site))->toBeTrue()
        ->and(ResolveGuidedSetupStateAction::hasExistingWork($site))->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->needsSetup)->toBeTrue();
});

it('is not stopped by pages a package seeded, wherever they came from', function (): void {
    $site = installedSite();
    resolve(PageCreator::class)->createPage(['name' => 'Sitemap', 'translation' => ['slug' => 'sitemap']], $site, $site->languages);

    expect(ResolveGuidedSetupStateAction::hasExistingWork($site))->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->needsSetup)->toBeTrue();
});

it("does not owe setup once a person has edited one of the install's other pages", function (): void {
    $site = installedSite();
    personRevision($site->pages()->notHomePage()->firstOrFail());

    expect(ResolveGuidedSetupStateAction::hasExistingWork($site))->toBeTrue()
        ->and(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->needsSetup)->toBeFalse();
});

it('leaves the placeholder home page public and as it was after setup, and still holds nothing else back', function (): void {
    $site = installedSite();
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $before = (string) $home->translations->first()?->content;
    registerNavigationApplier();

    $plan = CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $home->refresh()->load('translations');

    expect($home->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and((string) $home->translations->first()?->content)->toBe($before)
        ->and($plan->packagePartsHeld)->toBeFalse()
        ->and(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeFalse();
});

it('does not owe setup to a site whose home page a person has edited', function (): void {
    $site = installedSite();
    $home = Page::query()->where('site_id', $site->getKey())->homePage()->firstOrFail();
    PageRevision::query()->create([
        'page_uuid' => $home->uuid,
        'version' => 1,
        'actor_id' => guidedSetupAdmin()->getKey(),
        'summary' => 'Edited',
        'is_rollback' => false,
        'source' => 'edit',
        'occurred_at' => now(),
    ]);

    expect(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->needsSetup)->toBeFalse();
});

it('remembers what is owed for the request and forgets it when setup finishes', function (): void {
    $site = installedSite();
    $user = guidedSetupAdmin();

    expect(ResolveGuidedSetupStateAction::run($user)->needsSetup)->toBeTrue();

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    ResolveGuidedSetupStateAction::run($user);
    ResolveGuidedSetupStateAction::run($user);

    expect($queries)->toBe(0);

    CompleteGuidedSetupAction::run(guidedSetupInput(), $site);

    expect(ResolveGuidedSetupStateAction::run($user)->needsSetup)->toBeFalse();
});

it('stores what was chosen so the pages can be published later', function (): void {
    $site = installedSite();

    CompleteGuidedSetupAction::run(guidedSetupInput(), $site);

    expect(data_get($site->refresh()->meta, 'guided_setup.preset_key'))->toBe('service-business')
        ->and(data_get($site->meta, 'guided_setup.page_slugs'))->toBe(['about']);
});

it('treats a home page a person switched to blocks as no longer the placeholder, without failing', function (): void {
    $site = installedSite();
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $home->forceFill(['content_structure_override' => ContentStructure::Blocks->value])->save();
    $home->translations->first()?->update(['content' => [['type' => 'text', 'data' => ['content' => '<p>Blocks</p>']]]]);
    personRevision($home);

    expect(ResolveGuidedSetupStateAction::isPlaceholderHome($site->refresh(), $home->refresh()))->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::run(guidedSetupAdmin())->needsSetup)->toBeFalse();
});

it('marks a first install whose home page holds blocks, without failing the install', function (): void {
    $english = Language::query()->where('code', 'en')->firstOrFail();
    $theme = Theme::factory()->createOne(['key' => 'default', 'default' => true]);
    $site = Site::factory()->language($english)->withTranslations($english)->createOne(['theme_id' => $theme->getKey()]);
    CreateDefaultPagesAction::run($site->refresh(), $site->languages);
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $home->forceFill(['content_structure_override' => ContentStructure::Blocks->value])->save();
    $home->translations->first()?->update(['content' => [['type' => 'text', 'data' => ['content' => '<p>Blocks</p>']]]]);

    MarkFreshInstallSitesAction::run();

    expect(ResolveGuidedSetupStateAction::isPlaceholderHome($site->refresh(), $home->refresh()))->toBeTrue();
});

it('never throws while deciding about a home page of any shape', function (Closure $shape): void {
    $site = installedSite();
    $home = $site->pages()->homePage()->with('translations')->firstOrFail();
    $shape($home);
    $admin = guidedSetupAdmin();
    $home = Page::withTrashed()->whereKey($home->getKey())->firstOrFail();

    // Each call runs directly, so an exception escaping any of them errors the test.
    $isOwedTo = ResolveGuidedSetupStateAction::isOwedTo($site->refresh());
    ResolveGuidedSetupStateAction::refusalFor($site);
    $isPlaceholderHome = ResolveGuidedSetupStateAction::isPlaceholderHome($site, $home);
    ResolveGuidedSetupStateAction::placeholderHome($site);
    $untouchedSetupPages = ResolveGuidedSetupStateAction::untouchedSetupPages($site);
    $awaitsPublication = ResolveGuidedSetupStateAction::awaitsPublication($site);
    ResolveGuidedSetupStateAction::make()->awaitingPublication($admin);
    ResolveGuidedSetupStateAction::make()->strandedSetup($admin);
    $state = ResolveGuidedSetupStateAction::run($admin);

    expect($isOwedTo)->toBeBool()
        ->and($isPlaceholderHome)->toBeBool()
        ->and($untouchedSetupPages)->toBeArray()
        ->and($awaitsPublication)->toBeBool()
        ->and($state)->toBeInstanceOf(GuidedSetupStateData::class);
})->with([
    'html' => [fn (Page $home): bool => (bool) $home->translations->first()?->update(['content' => '<p>Hello</p>'])],
    'blocks' => [function (Page $home): void {
        $home->forceFill(['content_structure_override' => ContentStructure::Blocks->value])->save();
        $home->translations->first()?->update(['content' => [['type' => 'text', 'data' => ['content' => '<p>Blocks</p>']]]]);
    }],
    'empty content' => [fn (Page $home): bool => (bool) $home->translations->first()?->update(['content' => null])],
    'missing translation' => [fn (Page $home): mixed => $home->translations()->forceDelete()],
    'soft-deleted translation' => [fn (Page $home): mixed => $home->translations()->delete()],
    'deleted home' => [fn (Page $home): ?bool => $home->delete()],
]);

/** The page setup created at the given slug. */
function createdPage(Site $site, string $slug): Page
{
    $page = collect(guidedSetupPages($site))->first(fn (Page $page): bool => ($page->translations->first()?->meta['slug'] ?? null) === $slug);

    return $page instanceof Page ? $page : throw new RuntimeException(sprintf('Setup created no page at [%s].', $slug));
}

/** Lets anyone publish, or nobody, so these tests turn on what setup does rather than on a role's permissions. */
function allowPublishing(bool $allowed = true): void
{
    app()->instance(AuthorizesPublicationTransition::class, new readonly class($allowed) implements AuthorizesPublicationTransition
    {
        public function __construct(private bool $allowed) {}

        public function allows(PublicationTransitionRequestData $request): bool
        {
            return $this->allowed;
        }
    });
}

/** A copy of the service business page set under its own key, so a test can change or remove it after setup. */
function swapTestPreset(?Closure $change = null): void
{
    $spec = (resolve(SiteSpecPresetRegistry::class)->get('service-business') ?? throw new RuntimeException('The service business page set is missing.'))->spec;
    $registry = new SiteSpecPresetRegistry(app());

    if ($change instanceof Closure) {
        $registry->register(new SiteSpecPresetData(key: 'test-pages', label: 'Test pages', description: 'Test pages', spec: $change($spec)));
    }

    app()->instance(SiteSpecPresetRegistry::class, $registry);
}

it('publishes the home page setup prepared when the page set is removed after the pages are created', function (): void {
    $site = installedSite();
    allowPublishing();
    swapTestPreset(fn (array $spec): array => $spec);
    CompleteGuidedSetupAction::run(new GuidedSetupInputData(presetKey: 'test-pages', siteName: 'Hartley Bookings', pageSlugs: ['about']), $site);
    swapTestPreset();

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect(homeTranslation($site)->title)->toBe('Hartley Bookings')
        ->and(guidedSetupPages($site))->toHaveCount(1);
});

it('publishes the home page setup prepared when the page set gains a page after the pages are created', function (): void {
    $site = installedSite();
    allowPublishing();
    swapTestPreset(fn (array $spec): array => $spec);
    CompleteGuidedSetupAction::run(new GuidedSetupInputData(presetKey: 'test-pages', siteName: 'Hartley Bookings', pageSlugs: ['about', 'team']), $site);
    swapTestPreset(function (array $spec): array {
        $about = collect($spec['pages'])->firstWhere('slug', 'about');
        $spec['pages'][] = [...Arr::except($about, ['url']), 'slug' => 'team', 'name' => 'Team', 'title' => 'Team', 'order' => 99];

        return $spec;
    });

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect(guidedSetupPages($site))->toHaveCount(1)
        ->and(homeTranslation($site)->title)->toBe('Hartley Bookings');
});

it('leaves a page the person deleted deleted when it publishes the home page', function (): void {
    $site = installedSite();
    allowPublishing();
    $admin = guidedSetupAdmin();
    CompleteGuidedSetupAction::run(guidedInput('about', 'contact'), $site);
    $pages = guidedSetupPages($site);
    $pages[0]->delete();

    PublishGuidedSetupSiteAction::run($site->refresh(), $admin);

    expect(Page::withTrashed()->whereKey($pages[0]->getKey())->firstOrFail()->trashed())->toBeTrue()
        ->and($pages[1]->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);
});

it('reports a logo that could not be attached after publishing, and keeps the file so it can be tried again', function (): void {
    $site = installedSite();
    allowPublishing();
    Storage::disk(GuidedSetupLogo::DISK)->put('guided-setup/logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    CompleteGuidedSetupAction::run(guidedInput('about'), $site, 'guided-setup/logo.png');
    config()->set('media-library.disk_name', 'a-disk-that-does-not-exist');

    expect(fn (): int => PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin()))->toThrow(GuidedSetupLogoNotAttachedException::class)
        ->and(data_get($site->refresh()->meta, 'guided_setup.published_at'))->not->toBeNull()
        ->and(Storage::disk(GuidedSetupLogo::DISK)->exists('guided-setup/logo.png'))->toBeTrue()
        ->and(AttachGuidedSetupLogoAction::pending($site))->toBeTrue();

    config()->set('media-library.disk_name', 'public');
    AttachGuidedSetupLogoAction::run($site->refresh());

    expect($site->refresh()->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(1)
        ->and(AttachGuidedSetupLogoAction::pending($site))->toBeFalse()
        ->and(Storage::disk(GuidedSetupLogo::DISK)->exists('guided-setup/logo.png'))->toBeFalse();
});

/** A person's save of a page in the editor, which records their revision. Nobody edits within the second of the install. */
function editAsPerson(Page $page, string $content): void
{
    CarbonImmutable::setTestNow(now()->addMinute());
    test()->actingAs(guidedSetupAdmin());
    $page->translations()->firstOrFail()->update(['content' => $content]);
    PageSavedAction::run($page->refresh());
}

/** A person publishing, scheduling, unpublishing or reverting a page from the editor. */
function transitionAsPerson(Page $page, PublicationTransition $transition, ?CarbonImmutable $at = null): void
{
    $admin = guidedSetupAdmin();
    test()->actingAs($admin);
    TransitionPublicationAction::run(new PublicationTransitionRequestData($page->refresh(), $transition, $admin, CarbonImmutable::now(), $at));
}

/** A one-pixel PNG held back by setup, as an upload leaves it. */
function holdSetupLogo(): string
{
    Storage::disk(GuidedSetupLogo::DISK)->put('guided-setup/logo.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true));

    return 'guided-setup/logo.png';
}

it('keeps Publish on offer after the person edits the home page, and leaves their home page as they wrote it', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $home = $site->pages()->homePage()->firstOrFail();
    editAsPerson($home, '<p>Our own words</p>');

    expect(ResolveGuidedSetupStateAction::make()->awaitingPublication(guidedSetupAdmin())?->is($site))->toBeTrue();

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect((string) $home->refresh()->translations()->firstOrFail()->content)->toBe('<p>Our own words</p>')
        ->and(createdPage($site, 'about')->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
        ->and(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeTrue();
});

it('keeps Publish on offer after a page is published and unpublished from the editor, and never republishes it', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about', 'contact'), $site);
    $about = createdPage($site, 'about');
    transitionAsPerson($about, PublicationTransition::PublishNow);
    transitionAsPerson($about, PublicationTransition::Unpublish);

    expect(ResolveGuidedSetupStateAction::make()->awaitingPublication(guidedSetupAdmin())?->is($site))->toBeTrue()
        ->and(data_get($site->refresh()->meta, 'guided_setup.published_at'))->toBeNull();

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect($about->refresh()->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::published)
        ->and(createdPage($site, 'contact')->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);
});

it('never republishes a page the person published and put back to draft', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about', 'contact'), $site);
    $about = createdPage($site, 'about');
    transitionAsPerson($about, PublicationTransition::PublishNow);
    transitionAsPerson($about, PublicationTransition::RevertToDraft);

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect($about->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
        ->and(createdPage($site, 'contact')->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);
});

it('attaches nothing early when a page is scheduled from the editor, and leaves it scheduled on Publish', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about', 'contact'), $site, holdSetupLogo());
    $about = createdPage($site, 'about');
    transitionAsPerson($about, PublicationTransition::SchedulePublish, CarbonImmutable::now()->addWeek());
    $scheduled = $about->refresh()->visible_from;

    expect($site->refresh()->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(0)
        ->and(data_get($site->meta, 'guided_setup.published_at'))->toBeNull();

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect($about->refresh()->visible_from?->toDateString())->toBe($scheduled?->toDateString())
        ->and($about->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::published)
        ->and($site->refresh()->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(1);
});

it('counts a property value written on the home page as a person edit, so Publish leaves the home page as it is', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $home = $site->pages()->homePage()->firstOrFail();
    $before = (string) $home->translations()->firstOrFail()->getRawOriginal('content');
    $set = PropertySet::factory()->create(['key' => 'test.home']);
    PropertyDefinition::factory()->create(['property_set_id' => $set->id, 'key' => 'headline', 'type' => PropertyType::Text]);
    BlueprintPropertySet::factory()->create(['blueprint_id' => $home->blueprint_id, 'property_set_id' => $set->id]);
    test()->actingAs(guidedSetupAdmin());

    SetPagePropertyValuesAction::run($home->refresh(), [new PropertyValueData(propertyKey: 'headline', type: PropertyType::Text, value: 'Our headline')]);

    expect(ResolveGuidedSetupStateAction::isPlaceholderHome($site->refresh(), $home->refresh()))->toBeFalse();

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect((string) $home->refresh()->translations()->firstOrFail()->getRawOriginal('content'))->toBe($before);
});

it('stops offering Publish, without recording a publish, once nothing setup created is untouched', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    editAsPerson($site->pages()->homePage()->firstOrFail(), '<p>Our own words</p>');
    transitionAsPerson(createdPage($site, 'about'), PublicationTransition::PublishNow);

    expect(ResolveGuidedSetupStateAction::make()->awaitingPublication(guidedSetupAdmin()))->toBeNull()
        ->and(data_get($site->refresh()->meta, 'guided_setup.published_at'))->toBeNull()
        ->and(fn (): int => PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin()))->toThrow(GuidedSetupRefusedException::class);
});

it('settles a site set up before setup kept its spec, once, and never offers its Publish', function (): void {
    $site = installedSite();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $meta = $site->refresh()->meta;
    Arr::forget($meta, ['guided_setup.spec', 'guided_setup.page_uuids']);
    $site->forceFill(['meta' => $meta])->save();
    $admin = guidedSetupAdmin();

    expect(ResolveGuidedSetupStateAction::make()->awaitingPublication($admin))->toBeNull()
        ->and(ResolveGuidedSetupStateAction::make()->strandedSetup($admin)?->is($site))->toBeTrue()
        ->and(SettleStrandedGuidedSetupAction::run($site))->toBeTrue()
        ->and(SettleStrandedGuidedSetupAction::run($site->refresh()))->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::make()->strandedSetup($admin))->toBeNull()
        ->and(fn (): int => PublishGuidedSetupSiteAction::run($site->refresh(), $admin))->toThrow(GuidedSetupRefusedException::class);
});

it('attaches the held logo once when a second request read the site before the first attached it', function (): void {
    $site = installedSite();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site, holdSetupLogo());
    $meta = $site->refresh()->meta;
    data_set($meta, 'guided_setup.published_at', now()->toIso8601String());
    $site->forceFill(['meta' => $meta])->save();
    $stale = Site::query()->findOrFail($site->getKey());

    AttachGuidedSetupLogoAction::run($site);
    $attached = $site->refresh()->getFirstMedia(MediaCollectionEnum::Logo->value)?->getKey();
    holdSetupLogo();
    AttachGuidedSetupLogoAction::run($stale);

    expect($attached)->not->toBeNull()
        ->and($site->refresh()->getFirstMedia(MediaCollectionEnum::Logo->value)?->getKey())->toBe($attached);
});

it('leaves a created page that a package scheduled, with no person involved, as it is on Publish', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about', 'contact'), $site);
    $about = createdPage($site, 'about');
    $about->forceFill(['visible_from' => CarbonImmutable::now()->addWeek()])->save();
    $scheduled = $about->refresh()->visible_from?->toDateString();

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect($about->refresh()->visible_from?->toDateString())->toBe($scheduled)
        ->and(createdPage($site, 'contact')->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);
});

/** The words visitors read on the home page. */
function homeTranslation(Site $site): Translation
{
    return $site->pages()->homePage()->firstOrFail()->translations()->firstOrFail();
}

/** Every kind of site setup offers, read from the files so a new one is covered as soon as it is added. */
dataset('kinds of site', fn (): array => array_map(
    static fn (string $file): string => (string) data_get(json_decode((string) file_get_contents($file), true), 'key'),
    (array) glob(dirname(__DIR__, 3) . '/resources/site-spec/presets/*.json'),
));

it('puts only the home page live, with finished text that says nothing the business has not said', function (string $presetKey): void {
    $site = installedSite();
    allowPublishing();
    $slugs = array_column(resolve(SiteSpecPresetRegistry::class)->get($presetKey)?->spec['pages'] ?? [], 'slug');
    CompleteGuidedSetupAction::run(new GuidedSetupInputData(presetKey: $presetKey, siteName: 'Marlow & Finch', pageSlugs: $slugs), $site);

    expect(PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin()))->toBe(0);

    $home = homeTranslation($site);
    $words = html_entity_decode(strip_tags(implode(' ', [$home->title, (string) data_get($home->meta, 'hero'), $home->content, (string) data_get($home->meta, 'description')])), ENT_QUOTES);

    expect($home->title)->toBe('Marlow & Finch')
        ->and($home->content)->toContain('Marlow &amp; Finch')
        ->and(mb_substr_count(mb_strtolower($words), 'welcome'))->toBeLessThanOrEqual(1)
        ->and($words)->not->toContain(':site')
        // Advice to the owner, in the words the page sets use for it.
        ->and($words)->not->toMatch('/\b(say|tell|add|list|name the|point|introduce|describe|mention|show|explain|invite|customers? (buy|need|can))\b/i')
        // Promises only the business can make.
        ->and($words)->not->toMatch('/\b(guarantee\w*|free|prices?|quot\w+|within|always|best|qualified|years|deliver\w*|promise\w*|soon)\b/i');

    foreach (guidedSetupPages($site) as $page) {
        expect($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);
    }
})->with('kinds of site');

it('puts the one line the person gave under the name and in search results, as they typed it', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(new GuidedSetupInputData(presetKey: 'shop-front', siteName: 'Marlow & Finch', tagline: 'Bread <& cake> for :site'), $site);
    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect(homeTranslation($site)->meta)->toMatchArray([
        'description' => 'Bread <& cake> for :site',
        'hero' => '<p>Bread &lt;&amp; cake&gt; for :site</p>',
        'slug' => '/',
    ]);
});

it('lets search engines find a page setup drafted as soon as the person publishes it', function (): void {
    $site = installedSite();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $about = createdPage($site, 'about');

    expect($about->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
        ->and($about->meta)->not->toHaveKey('robots')
        ->and($about->meta['noindex'] ?? false)->toBeFalse()
        ->and($about->translations->first()?->meta['robots'] ?? null)->toBe('index,follow');
});

it('writes the name everywhere visitors see it, and leaves a title somebody wrote', function (): void {
    $site = installedSite();
    $title = $site->translations()->firstOrFail();
    $title->update(['title' => $site->name]);

    $french = Language::factory()->createOne(['code' => 'fr']);
    $site->translations()->create(['language_id' => $french->getKey(), 'title' => 'La boulangerie']);

    CompleteGuidedSetupAction::run(guidedInput(), $site);

    expect($site->refresh()->name)->toBe('Hartley Bookings')
        ->and($title->refresh()->title)->toBe('Hartley Bookings')
        ->and($site->translations()->where('language_id', $french->getKey())->value('title'))->toBe('La boulangerie');
});

it('leaves a page the site already has exactly as it is, whether it is live or a draft', function (bool $live): void {
    $site = installedSite();
    allowPublishing();
    registerNavigationApplier();
    $contact = resolve(PageCreator::class)->createPage(['name' => 'Contact', 'translations' => ['en' => ['title' => 'Call Sam', 'content' => '<p>Sam is on the workshop line.</p>', 'slug' => 'contact']]], $site, $site->languages);
    assert($contact instanceof Page);
    $contact->forceFill(['visible_from' => $live ? now()->subDay() : PublishSentinel::draftValue()])->saveQuietly();
    $before = [$contact->refresh()->getRawOriginal(), $contact->translations()->firstOrFail()->getRawOriginal()];

    $plan = CompleteGuidedSetupAction::run(guidedInput('about', 'contact'), $site);
    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect([$contact->refresh()->getRawOriginal(), $contact->translations()->firstOrFail()->getRawOriginal()])->toBe($before)
        // One finished page no longer holds back the menu.
        ->and($plan->packagePartsHeld)->toBeFalse()
        ->and($plan->appliers)->toContain('navigation')
        ->and(data_get($site->refresh()->meta, 'guided_setup.page_uuids'))->toBe([(string) createdPage($site, 'about')->uuid]);
})->with(['live' => true, 'draft' => false]);

it('gives the chosen colour to the buttons and links of the theme visitors see', function (?string $chosen, string $expected): void {
    $site = installedSite();
    $site->theme?->update(['key' => 'house']);
    Theme::factory()->createOne(['key' => 'other']);
    resolve(ThemeStudioSettings::class)->fill(['themeOverrides' => [$expected => ['radius' => 'none']]])->save();

    CompleteGuidedSetupAction::run(new GuidedSetupInputData(presetKey: 'studio', siteName: 'Hartley Bookings', themeKey: $chosen, primaryColour: '#0f766e', typePairing: 'fraunces+inter'), $site->refresh());

    $theme = $site->refresh()->theme;

    expect($theme?->key)->toBe($expected)
        ->and(data_get($theme?->meta, 'editor.tokens.headingFont'))->toBe('fraunces')
        // MySQL stores the keys of a JSON column in an order of its own.
        ->and(resolve(ThemeStudioSettings::class)->refresh()->themeOverrides)->toEqual([$expected => ['radius' => 'none', 'primaryColor' => '#0f766e', 'accentColor' => '#0f766e']]);
})->with(["the site's own theme" => [null, 'house'], 'another theme' => ['other', 'other']]);

it("does not count setup's own text as the person's edit of the home page", function (): void {
    $site = installedSite();
    allowPublishing();
    $this->actingAs(guidedSetupAdmin());
    CompleteGuidedSetupAction::run(guidedInput(), $site);
    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect(ResolveGuidedSetupStateAction::hasExistingWork($site))->toBeFalse();
});

/** A site where setup made its pages on 1.0.99 and nobody pressed Publish site, from what a real 1.0.99 install stored. */
function siteSetUpOn1099(): Site
{
    /** @var array{site_name: string, guided_setup: array<string, mixed>, pages: list<array{uuid: string, name: string, meta: array<string, mixed>, translation: array<string, mixed>}>} $stored */
    $stored = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/first-run/guided-setup-1.0.99.json'), true, flags: JSON_THROW_ON_ERROR);
    $site = installedSite();

    foreach ($stored['pages'] as $page) {
        $created = Page::factory()->site($site)->withTranslations($site->language, $page['translation'])->createOne([
            'uuid' => $page['uuid'],
            'name' => $page['name'],
            'visible_from' => PublishSentinel::draftValue(),
        ]);
        // As the rows were stored: today's save rules may not have touched them.
        Page::query()->whereKey($created->getKey())->toBase()->update(['meta' => json_encode($page['meta'])]);
        $created->translations()->toBase()->update(['meta' => json_encode($page['translation']['meta'])]);
    }

    $meta = $site->meta ?? [];
    $meta['guided_setup'] = [...$meta['guided_setup'], ...$stored['guided_setup']];
    $site->forceFill(['name' => $stored['site_name'], 'meta' => $meta])->save();
    // 1.0.99 wrote the new name on the site only; the title kept the installer's.
    $site->translations()->firstOrFail()->update(['title' => InstallSiteName::STAND_IN]);

    return $site->refresh();
}

/** Whether search engines may list the page once it is public. */
function isFindable(Page $page): bool
{
    $page->refresh();

    return ! str_contains((string) json_encode([$page->meta['robots'] ?? null, $page->translations()->firstOrFail()->meta['robots'] ?? null]), 'noindex')
        && ($page->meta['noindex'] ?? false) === false;
}

it('publishes a setup begun on 1.0.99 with the home page as setup writes it today, and lets its other pages be found', function (): void {
    $site = siteSetUpOn1099();
    allowPublishing();
    $about = createdPage($site, 'about');

    expect(isFindable($about))->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::make()->awaitingPublication(guidedSetupAdmin())?->is($site))->toBeTrue();

    PublishGuidedSetupSiteAction::run($site, guidedSetupAdmin());

    $home = homeTranslation($site);

    expect($home->title)->toBe('Marlow & Finch')
        ->and($site->translations()->value('title'))->toBe('Marlow & Finch')
        ->and($home->content)->toContain('This is the website of Marlow &amp; Finch.')->not->toContain('better than anyone nearby')
        ->and($home->meta)->toMatchArray(['description' => 'Pots and plates, made in Kent.', 'hero' => '<p>Pots and plates, made in Kent.</p>', 'slug' => '/']);

    foreach (guidedSetupPages($site) as $page) {
        expect($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
            ->and(isFindable($page))->toBeTrue();
    }

    transitionAsPerson($about, PublicationTransition::PublishNow);

    expect($about->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and(isFindable($about))->toBeTrue();
});

it('keeps the words a person wrote on the home page of a setup begun on 1.0.99', function (): void {
    $site = siteSetUpOn1099();
    allowPublishing();
    editAsPerson($site->pages()->homePage()->firstOrFail(), '<p>Our own words</p>');

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect((string) homeTranslation($site)->content)->toBe('<p>Our own words</p>')
        ->and(isFindable(createdPage($site, 'about')))->toBeTrue();
});

it('lets the pages of a setup begun on 1.0.99 be found when they are published by hand and Publish site is never used', function (): void {
    $site = siteSetUpOn1099();
    // Choices somebody made since, on the page or on its words, are theirs.
    $services = createdPage($site, 'services');
    $services->forceFill(['meta' => [...($services->meta ?? []), 'robots' => ['noindex' => true]]])->save();
    $reviews = createdPage($site, 'reviews')->translations()->firstOrFail();
    $reviews->forceFill(['meta' => [...($reviews->meta ?? []), 'robots' => ['noindex']]])->save();
    $context = new UpgradeContext([], [], []);
    $step = collect(app()->tagged('capell.upgrade-steps'))->first(fn (object $step): bool => $step instanceof LiftGuidedSetupHiddenMarksUpgradeStep);

    expect($step?->shouldRun($context))->toBeTrue()
        ->and($step?->run($context))->toBeTrue()
        ->and($step?->run($context))->toBeTrue()
        ->and(isFindable(createdPage($site, 'about')))->toBeTrue()
        ->and(isFindable($services))->toBeFalse()
        ->and(isFindable(createdPage($site, 'reviews')))->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::hasExistingWork($site))->toBeFalse();
});

it('lifts the mark on the words of a page whose own mark is gone, and leaves a page somebody still hides', function (): void {
    $site = siteSetUpOn1099();
    // Somebody cleared the box on the page: its own mark goes, and the one on its words has no box.
    $about = createdPage($site, 'about');
    $about->forceFill(['meta' => [...Arr::except($about->meta ?? [], ['robots']), 'noindex' => false]])->save();
    $services = createdPage($site, 'services');
    $services->forceFill(['meta' => [...Arr::except($services->meta ?? [], ['robots']), 'noindex' => true]])->save();

    expect(isFindable($about))->toBeFalse();

    (new LiftGuidedSetupHiddenMarksUpgradeStep)->run(new UpgradeContext([], [], []));

    expect(isFindable($about))->toBeTrue()
        ->and(isFindable($services))->toBeFalse()
        ->and($services->meta['noindex'] ?? null)->toBeTrue();
});

it('gives a site that setup named on 1.0.99 its own name in the browser tab, and leaves other titles', function (): void {
    $site = siteSetUpOn1099();
    $french = Language::factory()->createOne(['code' => 'fr']);
    $site->translations()->create(['language_id' => $french->getKey(), 'title' => 'Chez Marlow']);

    (new LiftGuidedSetupHiddenMarksUpgradeStep)->run(new UpgradeContext([], [], []));

    expect($site->translations()->where('language_id', $site->language_id)->value('title'))->toBe('Marlow & Finch')
        ->and($site->translations()->where('language_id', $french->getKey())->value('title'))->toBe('Chez Marlow');
});

it('keeps the name somebody gave the home page when Publish site writes its text', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $home = $site->pages()->homePage()->firstOrFail();
    CarbonImmutable::setTestNow(now()->addMinute());
    test()->actingAs(guidedSetupAdmin());
    $home->update(['name' => 'Front desk']);
    PageSavedAction::run($home->refresh());

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect($home->refresh()->name)->toBe('Front desk')
        ->and((string) homeTranslation($site)->content)->toContain('Hartley Bookings');
});

it('has nothing to lift on a site setup never made pages for', function (): void {
    installedSite();

    expect((new LiftGuidedSetupHiddenMarksUpgradeStep)->shouldRun(new UpgradeContext([], [], [])))->toBeFalse();
});

it('refuses Publish site to a person who may not publish the home page, whoever wrote it', function (bool $edited): void {
    $site = installedSite();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site, holdSetupLogo());

    if ($edited) {
        editAsPerson($site->pages()->homePage()->firstOrFail(), '<p>Our own words</p>');
    }

    $before = homeTranslation($site)->getRawOriginal();
    allowPublishing(false);

    expect(fn (): int => PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin()))->toThrow(SiteSpecPublishRefusedException::class)
        ->and(homeTranslation($site)->getRawOriginal())->toBe($before)
        ->and(data_get($site->refresh()->meta, 'guided_setup.published_at'))->toBeNull()
        ->and(resolve(SitePublicationMilestones::class)->hasPublished((int) $site->getKey()))->toBeFalse()
        ->and($site->getMedia(MediaCollectionEnum::Logo->value))->toHaveCount(0);
})->with(['the placeholder' => false, 'a home page they edited' => true]);

it('changes nothing while the home page is offline, and finishes once it is back', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $home = $site->pages()->homePage()->firstOrFail();
    CarbonImmutable::setTestNow(now()->addMinute());
    transitionAsPerson($home, PublicationTransition::Unpublish);
    $reason = null;

    try {
        PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());
    } catch (GuidedSetupRefusedException $guidedSetupRefusedException) {
        $reason = $guidedSetupRefusedException->reason;
    }

    expect($reason)->toBe(GuidedSetupRefusedException::HOME_OFFLINE)
        ->and(data_get($site->refresh()->meta, 'guided_setup.published_at'))->toBeNull()
        ->and($home->refresh()->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::published);

    transitionAsPerson($home, PublicationTransition::PublishNow);
    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    // Putting the page back changed none of its words, so it still gets the finished text.
    expect(data_get($site->refresh()->meta, 'guided_setup.published_at'))->not->toBeNull()
        ->and((string) homeTranslation($site)->content)->toContain('This is the website of Hartley Bookings.');
});

it('keeps the words of a home page a person put back after changing them', function (): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(guidedInput('about'), $site);
    $home = $site->pages()->homePage()->firstOrFail();
    CarbonImmutable::setTestNow(now()->addMinute());
    transitionAsPerson($home, PublicationTransition::Unpublish);
    CarbonImmutable::setTestNow(now()->addMinute());
    editAsPerson($home, '<p>Our own words</p>');
    transitionAsPerson($home, PublicationTransition::PublishNow);

    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());

    expect((string) homeTranslation($site)->content)->toBe('<p>Our own words</p>');
});

it('ends the home page with the way to reach the business, only when the person gave one', function (?string $contact, ?string $line): void {
    $site = installedSite();
    allowPublishing();
    CompleteGuidedSetupAction::run(new GuidedSetupInputData(presetKey: 'service-business', siteName: 'Hartley Bookings', publicContact: $contact), $site);
    PublishGuidedSetupSiteAction::run($site->refresh(), guidedSetupAdmin());
    $content = (string) homeTranslation($site)->content;

    $line === null
        ? expect($content)->not->toContain('href')
        : expect($content)->toEndWith($line);
})->with([
    'nothing' => [null, null],
    'an email address' => ['hello@hartley.test', '<p>Email us at <a href="mailto:hello@hartley.test">hello@hartley.test</a></p>'],
    'a phone number' => ['+44 (0)20 7946 0018', '<p>Call us on <a href="tel:+442079460018">+44 (0)20 7946 0018</a></p>'],
]);

it('refuses a way to reach the business that is neither an email address nor a phone number', function (string $contact): void {
    expect(fn (): mixed => BuildGuidedSetupSpecAction::run(new GuidedSetupInputData(presetKey: 'service-business', siteName: 'Hartley Bookings', publicContact: $contact)))
        ->toThrow(ValidationException::class);
})->with(['call Sam', '12', 'hello@', 'javascript:alert(1)', 'hello@hartley.test, 020 7946 0018', '020 7946 0018 / 0019']);

it('reads a slash after a dialling code as part of one phone number', function (string $contact, string $link): void {
    expect(BuildGuidedSetupSpecAction::contactLink($contact))->toBe($link);
})->with([
    'a dialling code' => ['030/1234567', 'tel:0301234567'],
    'a country code and a dialling code' => ['+49 (0)30 / 123 45 67', 'tel:+49301234567'],
]);
