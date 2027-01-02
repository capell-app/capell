<?php

declare(strict_types=1);

use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Tests\Support\Media\LibraryPicture;
use Capell\Frontend\Contracts\StaticErrorPageStore;
use Capell\Frontend\Observers\ErrorPageModelInvalidationObserver;
use Capell\Frontend\Support\Error\ErrorPageFallbackManifestStore;
use Capell\Frontend\Support\Error\ErrorPageManifestStore;
use Capell\Frontend\Support\Error\ErrorPageRegenerationScope;
use Capell\Frontend\Tests\Support\ParentPageUpdateObserver;
use Capell\Frontend\Tests\Support\RecordingStaticErrorPageStore;
use Capell\Frontend\Tests\Support\ThirdPartyErrorPage;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Decorators\JobDecorator;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    File::delete(resolve(ErrorPageManifestStore::class)->path());
    File::delete(resolve(ErrorPageFallbackManifestStore::class)->path());

    $this->storedErrorPages = new RecordingStaticErrorPageStore;
    app()->instance(StaticErrorPageStore::class, $this->storedErrorPages);
    app()->instance(ThemePreviewRendererInterface::class, new class implements ThemePreviewRendererInterface
    {
        public function render(Theme $theme, Site $site, Page $page, ?Language $language = null, ?SiteDomain $siteDomain = null): Response
        {
            return new Response('<h1>Error page of site ' . $site->getKey() . '</h1>');
        }
    });
});

afterEach(function (): void {
    File::delete(resolve(ErrorPageManifestStore::class)->path());
    File::delete(resolve(ErrorPageFallbackManifestStore::class)->path());
});

/**
 * @return array{site: Site, siteDomain: SiteDomain, errorPage: Page}
 */
function makeErrorPageSite(): array
{
    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['language_id' => $language->id])
        ->create();

    $site = $siteDomain->site;
    $errorPage = resolve(PageCreator::class)->createErrorPage($site, $site->getAllLanguages());

    return ['site' => $site, 'siteDomain' => $siteDomain, 'errorPage' => $errorPage];
}

/** @return list<string> the different error pages stored again by the change */
function errorPagesStoredAgainBy(Closure $change): array
{
    $store = resolve(StaticErrorPageStore::class);
    $store->files = [];

    $change();

    return array_values(array_unique($store->files));
}

/** @return list<string> */
function storedErrorPagesOf(Site $site): array
{
    return ['<h1>Error page of site ' . $site->getKey() . '</h1>'];
}

it('stores the error pages again for a site update', function (): void {
    ['site' => $site] = makeErrorPageSite();

    expect(errorPagesStoredAgainBy(fn (): bool => $site->update(['name' => 'Renamed site'])))->toBe(storedErrorPagesOf($site));
});

it('leaves the pages to the installer while a first installation runs its steps, and only then', function (): void {
    InstallRunState::rememberInitialInstallation(true);
    ['site' => $site] = makeErrorPageSite();

    try {
        InstallRunState::followOwnWrites();
        $duringAStep = errorPagesStoredAgainBy(fn (): bool => $site->update(['name' => 'Named by a step']));

        // An installation that was given up must not keep a site in use from getting new pages.
        InstallRunState::stopFollowingOwnWrites();
        $afterwards = errorPagesStoredAgainBy(fn (): bool => $site->update(['name' => 'Named by a person']));
    } finally {
        InstallRunState::stopFollowingOwnWrites();
        InstallRunState::completeClosingWork();
    }

    expect($duringAStep)->toBe([])
        ->and($afterwards)->toBe(storedErrorPagesOf($site));
});

it('deduplicates queued regeneration per request without suppressing the next request', function (): void {
    $application = app();
    $originalEnvironment = $application->environment();
    $runningInConsole = new ReflectionProperty(Application::class, 'isRunningInConsole');
    $originalRunningInConsole = $runningInConsole->getValue($application);

    try {
        $application->detectEnvironment(fn (): string => 'local');
        $runningInConsole->setValue($application, false);
        Bus::fake();

        $site = new Site;
        $site->forceFill(['id' => 47, 'name' => 'Before']);
        $site->syncOriginal();
        $site->name = 'After';
        $site->syncChanges();

        $observer = resolve(ErrorPageModelInvalidationObserver::class);

        $observer->updatedFromEvent('eloquent.updated', [$site]);
        $observer->updatedFromEvent('eloquent.updated', [$site]);

        Bus::assertDispatchedAfterResponse(JobDecorator::class, 1);

        $application->forgetScopedInstances();
        $observer->updatedFromEvent('eloquent.updated', [$site]);

        Bus::assertDispatchedAfterResponse(JobDecorator::class, 2);
    } finally {
        $application->detectEnvironment(fn (): string => $originalEnvironment);
        $runningInConsole->setValue($application, $originalRunningInConsole);
    }
});

it('stores the error pages again for a site domain update', function (): void {
    ['site' => $site, 'siteDomain' => $siteDomain] = makeErrorPageSite();

    expect(errorPagesStoredAgainBy(fn (): bool => $siteDomain->update(['domain' => 'changed.test'])))->toBe(storedErrorPagesOf($site))
        ->and(array_keys($this->storedErrorPages->files))->each->toContain('changed.test');
});

it('updates the error pages of both owners when a domain is transferred', function (bool $transaction): void {
    ['site' => $oldSite, 'siteDomain' => $domain] = makeErrorPageSite();
    $newSite = Site::factory()->create();
    $entries = static fn (Site $site): array => data_get(resolve(ErrorPageManifestStore::class)->read(), 'sites.' . $site->id . '.entries', []);
    expect($entries($oldSite))->not->toBeEmpty()->and($entries($newSite))->toBeEmpty();

    $transfer = fn (): bool => $domain->update(['site_id' => $newSite->id]);
    $stored = errorPagesStoredAgainBy(fn (): bool => $transaction ? DB::transaction($transfer) : $transfer());

    // The old owner no longer answers on the domain, and the new owner does.
    expect($stored)->toBe(storedErrorPagesOf($newSite))
        ->and($entries($oldSite))->toBeEmpty()
        ->and($entries($newSite))->not->toBeEmpty();
})->with([false, true]);

it('leaves the error pages of both owners alone for a rolled back transfer', function (): void {
    ['siteDomain' => $domain] = makeErrorPageSite();
    $newSite = Site::factory()->create();
    $manifest = resolve(ErrorPageManifestStore::class)->read();

    $stored = errorPagesStoredAgainBy(function () use ($domain, $newSite): void {
        DB::beginTransaction();
        try {
            $domain->update(['site_id' => $newSite->id]);
        } finally {
            DB::rollBack();
        }
    });

    expect($stored)->toBe([])
        ->and(resolve(ErrorPageManifestStore::class)->read())->toBe($manifest);
});

it('stores the error pages again for an error page update', function (): void {
    ['site' => $site, 'errorPage' => $errorPage] = makeErrorPageSite();

    expect(errorPagesStoredAgainBy(fn (): bool => $errorPage->update(['name' => 'Updated error page'])))->toBe(storedErrorPagesOf($site));
});

it('stores the error pages again for an update through a third-party page subclass', function (): void {
    ['site' => $site, 'errorPage' => $errorPage] = makeErrorPageSite();
    $thirdPartyPage = ThirdPartyErrorPage::query()->findOrFail($errorPage->id);
    ParentPageUpdateObserver::$handled = false;
    Page::observe(ParentPageUpdateObserver::class);

    expect(errorPagesStoredAgainBy(fn (): bool => $thirdPartyPage->update(['name' => 'Updated extension error page'])))->toBe(storedErrorPagesOf($site))
        // The subclass really does not reach what listens to the parent class.
        ->and(ParentPageUpdateObserver::$handled)->toBeFalse();
});

it('stores the error pages again for a site-level translation update', function (): void {
    ['site' => $site] = makeErrorPageSite();

    $translation = $site->translations()->first();
    throw_unless($translation instanceof Translation, RuntimeException::class, 'Expected a site translation.');

    expect(errorPagesStoredAgainBy(fn (): bool => $translation->update(['title' => 'New site title'])))->toBe(storedErrorPagesOf($site));
});

it('stores the error pages again for an error page translation update', function (): void {
    ['site' => $site, 'errorPage' => $errorPage] = makeErrorPageSite();

    $translation = $errorPage->translations()->first();
    throw_unless($translation instanceof Translation, RuntimeException::class, 'Expected an error page translation.');

    expect(errorPagesStoredAgainBy(fn (): bool => $translation->update(['title' => 'New error title'])))->toBe(storedErrorPagesOf($site));
});

it('stores the error pages again for a replaced site logo', function (): void {
    ['site' => $site] = makeErrorPageSite();
    $media = Media::factory()
        ->model($site)
        ->collection(MediaCollectionEnum::LogoInverted)
        ->create();

    expect(errorPagesStoredAgainBy(fn (): bool => $media->update(['file_name' => 'replaced-logo.svg'])))->toBe(storedErrorPagesOf($site));
});

it('stores the error pages again for a deleted site logo', function (): void {
    ['site' => $site] = makeErrorPageSite();
    $media = Media::factory()
        ->model($site)
        ->collection(MediaCollectionEnum::Logo)
        ->create();

    expect(errorPagesStoredAgainBy(fn (): ?bool => $media->delete()))->toBe(storedErrorPagesOf($site));
});

it('leaves the error pages alone for an unrelated page and its translation', function (): void {
    ['site' => $site] = makeErrorPageSite();

    $page = Page::factory()->state(['site_id' => $site->id])->create();
    $translation = $page->translations()->create([
        'language_id' => $site->language?->id,
        'title' => 'Regular page',
        'content' => 'Body',
    ]);

    expect(errorPagesStoredAgainBy(fn (): bool => $page->update(['name' => 'Updated regular page'])))->toBe([])
        ->and(errorPagesStoredAgainBy(fn (): bool => $translation->update(['title' => 'Updated regular title'])))->toBe([]);
});

it('leaves the error pages alone for site media that is not a logo', function (): void {
    ['site' => $site] = makeErrorPageSite();
    $media = Media::factory()
        ->model($site)
        ->collection(MediaCollectionEnum::Image)
        ->create();

    expect(errorPagesStoredAgainBy(fn (): bool => $media->update(['file_name' => 'replaced-image.jpg'])))->toBe([]);
});

it('leaves the error pages alone for a timestamp-only update', function (): void {
    ['site' => $site] = makeErrorPageSite();

    expect(errorPagesStoredAgainBy(fn (): bool => $site->touch()))->toBe([]);
});

it('stores the error pages again when a picture that the site takes from the library changes', function (string $setting, Closure $change): void {
    LibraryPicture::install();
    $chosen = LibraryPicture::query()->create(['path' => 'chosen.png']);
    $other = LibraryPicture::query()->create(['path' => 'other.png']);
    ['site' => $site] = makeErrorPageSite();
    $site->update(['meta' => [...($site->meta ?? []), $setting => $chosen->id]]);

    expect(errorPagesStoredAgainBy(fn () => $change($chosen->refresh())))->not->toBe([])
        // A picture that no site shows costs nothing.
        ->and(errorPagesStoredAgainBy(fn () => $change($other->refresh())))->toBe([]);
})->with(['logo' => 'logo_id', 'logo for dark backgrounds' => 'logo_inverted_id', 'picture for shared links' => 'image_id'])->with([
    'renamed' => static fn (LibraryPicture $picture): bool => $picture->update(['path' => 'renamed-' . $picture->path]),
    'no longer for visitors' => static fn (LibraryPicture $picture): bool => $picture->update(['visibility' => 'private']),
    'removed' => static fn (LibraryPicture $picture): ?bool => $picture->delete(),
]);

it('stores the error pages again when the logo that the site chose from Media is replaced', function (string $setting): void {
    config()->set('filesystems.disks.public.visibility', 'public');
    ['site' => $site] = makeErrorPageSite();
    $inMedia = ['collection_name' => 'uploads', 'disk' => 'public', 'conversions_disk' => 'public', 'mime_type' => 'image/png'];
    $chosen = Media::factory()->model($site)->createOne($inMedia);
    $other = Media::factory()->model($site)->createOne($inMedia);
    $site->update(['meta' => [...($site->meta ?? []), $setting => $chosen->id]]);

    // A replaced picture keeps its address.
    expect(errorPagesStoredAgainBy(fn (): bool => $chosen->update(['size' => 4321])))->toBe(storedErrorPagesOf($site))
        ->and(errorPagesStoredAgainBy(fn (): bool => $other->update(['size' => 4321])))->toBe([]);
})->with(['logo' => 'logo_media_id', 'logo for dark backgrounds' => 'logo_inverted_media_id', 'picture for shared links' => 'image_media_id']);

it('saves the change and says so in the log when the error pages cannot be looked at', function (): void {
    ['site' => $site] = makeErrorPageSite();
    app()->bind(ErrorPageRegenerationScope::class, static fn (): never => throw new RuntimeException('Out of order.'));
    $log = Log::spy();

    expect($site->update(['name' => 'Renamed site']))->toBeTrue();
    $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => ($context['exception'] ?? null) instanceof RuntimeException)->atLeast()->once();
});
