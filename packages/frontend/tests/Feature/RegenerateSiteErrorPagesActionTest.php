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
use Capell\Frontend\Actions\RegenerateSiteErrorPagesAction;
use Capell\Frontend\Contracts\StaticErrorPageStore;
use Capell\Frontend\Exceptions\FrontendStylesNotBuiltException;
use Capell\Frontend\Support\Error\ErrorPageFallbackManifestStore;
use Capell\Frontend\Support\Error\ErrorPageManifestStore;
use Capell\Frontend\Support\Error\ErrorPageRegenerationFingerprint;
use Capell\Frontend\Tests\Support\RecordingStaticErrorPageStore;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

function recordingStaticErrorPageStore(): RecordingStaticErrorPageStore
{
    $store = new RecordingStaticErrorPageStore;

    app()->instance(StaticErrorPageStore::class, $store);

    return $store;
}

function bindRecordingRenderer(): void
{
    $renderer = new class implements ThemePreviewRendererInterface
    {
        public function render(
            Theme $theme,
            Site $site,
            Page $page,
            ?Language $language = null,
            ?SiteDomain $siteDomain = null,
        ): Response {
            return new Response('<h1>' . ($page->translation?->title ?? '') . '</h1>');
        }
    };

    app()->instance(ThemePreviewRendererInterface::class, $renderer);
}

function bindThrowingRenderer(Throwable $failure = new RuntimeException('boom')): void
{
    $renderer = new readonly class($failure) implements ThemePreviewRendererInterface
    {
        public function __construct(private Throwable $failure) {}

        public function render(
            Theme $theme,
            Site $site,
            Page $page,
            ?Language $language = null,
            ?SiteDomain $siteDomain = null,
        ): Response {
            throw $this->failure;
        }
    };

    app()->instance(ThemePreviewRendererInterface::class, $renderer);
}

beforeEach(function (): void {
    File::delete(resolve(ErrorPageManifestStore::class)->path());
    File::delete(resolve(ErrorPageFallbackManifestStore::class)->path());
});

afterEach(function (): void {
    File::delete(resolve(ErrorPageManifestStore::class)->path());
    File::delete(resolve(ErrorPageFallbackManifestStore::class)->path());
});

it('regenerates error pages for an enabled site when the store is bound', function (): void {
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['language_id' => $language->id])
        ->create();

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id);

    expect($store->files)->not->toBeEmpty();

    $manifest = resolve(ErrorPageManifestStore::class)->read();
    expect(data_get($manifest, 'sites.' . $siteDomain->site_id . '.entries.0'))->not->toBeNull();
});

it('does not recursively regenerate generated error pages but still reacts to external changes', function (): void {
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();

    $language = Language::factory()->english()->create();

    // Site creation dispatches regeneration before its domain exists. The
    // generated page writes through the normal Eloquent lifecycle, so this
    // must return without recursively re-entering the same site action.
    $site = Site::factory()->for($language, 'language')->create();

    $siteDomain = SiteDomain::factory()
        ->for($site)
        ->state(['language_id' => $language->id])
        ->create();

    $writesAfterCreation = $store->writes;
    expect($writesAfterCreation)->toBeGreaterThan(0);

    $site->name = 'Externally renamed site';
    $site->save();

    $writesAfterSiteChange = $store->writes;
    expect($writesAfterSiteChange)->toBeGreaterThan($writesAfterCreation);

    $errorPage = Page::query()
        ->where('site_id', $siteDomain->site_id)
        ->whereHas('blueprint', fn ($query) => $query->where('key', 'error'))
        ->firstOrFail();
    $errorPage->name = 'Externally changed error page';
    $errorPage->save();

    expect($store->writes)->toBeGreaterThan($writesAfterSiteChange);
});

it('is a no-op when the static error page store is not bound', function (): void {
    app()->forgetInstance(StaticErrorPageStore::class);

    expect(app()->bound(StaticErrorPageStore::class))->toBeFalse();

    $site = Site::factory()->create();

    RegenerateSiteErrorPagesAction::run($site->id);

    expect(File::exists(resolve(ErrorPageManifestStore::class)->path()))->toBeFalse();
});

it('is a no-op for an unknown site', function (): void {
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();

    RegenerateSiteErrorPagesAction::run(999999);

    expect($store->files)->toBeEmpty();
});

it('is a no-op for a disabled site', function (): void {
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();

    $site = Site::factory()->state(['status' => false])->create();

    RegenerateSiteErrorPagesAction::run($site->id);

    expect($store->files)->toBeEmpty();
});

it('swallows a renderer throwable and logs a warning once', function (): void {
    $store = recordingStaticErrorPageStore();
    bindThrowingRenderer();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['language_id' => $language->id])
        ->create();

    Log::shouldReceive('warning')->once();

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id);

    expect($store->files)->toBeEmpty();
});

it('says so when the styles are still missing once they should be there, and is quiet before that', function (): void {
    recordingStaticErrorPageStore();
    bindThrowingRenderer(new FrontendStylesNotBuiltException('No build yet.'));
    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()->state(['language_id' => $language->id])->create();
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$warnings): void {
        if ($entry->level === 'warning') {
            $warnings[] = $entry->context['exception'] ?? $entry->message;
        }
    });

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);
    expect($warnings)->toBe([]);

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id);
    expect($warnings)->toBe(['No build yet.']);
});

it('renders once for repeated change-driven triggers while the inputs are unchanged', function (): void {
    // A public 404 flood dispatches change-driven regeneration per
    // hit. Only the first may render; the rest must cost a fingerprint check.
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['language_id' => $language->id])
        ->create();

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);

    $writesAfterFirst = $store->writes;
    expect($writesAfterFirst)->toBeGreaterThan(0);

    foreach (range(1, 9) as $_) {
        RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);
    }

    expect($store->writes)->toBe($writesAfterFirst);

    // A genuine content change must still regenerate.
    $site = Site::query()->whereKey($siteDomain->site_id)->firstOrFail();
    $site->name = 'Renamed site';
    $site->save();

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);

    expect($store->writes)->toBeGreaterThan($writesAfterFirst);
});

it('always renders for an explicit forced run', function (): void {
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['language_id' => $language->id])
        ->create();

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id);

    $files = $store->files;
    $store->files = [];

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id);

    expect(array_keys($store->files))->toBe(array_keys($files));
});

it('regenerates when the published artefacts are gone even though nothing changed', function (): void {
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['language_id' => $language->id])
        ->create();

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);
    expect($store->files)->not->toBeEmpty();

    File::delete(resolve(ErrorPageManifestStore::class)->path());
    $store->files = [];

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);

    expect($store->files)->not->toBeEmpty();
});

it('regenerates once for a flood of observed writes that do not change rendered output', function (): void {
    // The production shape of the same issue: public traffic repeatedly writes a
    // row the observer accepts, but nothing the error pages render from
    // changes. Before the fingerprint gate every one of these paid for a full
    // re-render of every status page for every domain.
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['language_id' => $language->id])
        ->create();

    $media = Media::factory()
        ->state([
            'model_type' => resolve(Site::class)->getMorphClass(),
            'model_id' => $siteDomain->site_id,
            'collection_name' => MediaCollectionEnum::Logo->value,
        ])
        ->create();

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);
    $writesAfterFirst = $store->writes;
    expect($writesAfterFirst)->toBeGreaterThan(0);

    foreach (range(1, 10) as $hit) {
        $media->order_column = $hit;
        $media->save();
    }

    expect($store->writes)->toBe($writesAfterFirst);

    $media->file_name = 'replaced-logo.svg';
    $media->save();

    expect($store->writes)->toBeGreaterThan($writesAfterFirst);
});

it('computes a stable fingerprint once the error page has rendered content', function (): void {
    // Regression guard: the fingerprint used to be read through Eloquent with a
    // partial column list, so `DynamicContentCast` resolved a translation's
    // `translatable` morph with no type column. SQLite tolerated the resulting
    // `where '' = 1`; MySQL raised a QueryException, the gate fell back to
    // "always render", and every trigger paid for a full regeneration again.
    recordingStaticErrorPageStore();
    bindRecordingRenderer();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['language_id' => $language->id])
        ->create();

    $site = Site::query()->whereKey($siteDomain->site_id)->firstOrFail();
    $fingerprint = resolve(ErrorPageRegenerationFingerprint::class);

    $before = $fingerprint->current($site);

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);

    $after = $fingerprint->current($site);

    expect($after)->toBe($before)
        ->and($fingerprint->stored($siteDomain->site_id))->toBe($after);
});

it('keeps the fingerprint beside the artefacts so a cache flush cannot disable the gate', function (): void {
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['language_id' => $language->id])
        ->create();

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);
    $writesAfterFirst = $store->writes;

    expect(data_get(resolve(ErrorPageManifestStore::class)->read(), 'sites.' . $siteDomain->site_id . '.fingerprint'))
        ->toBeString();

    // Nothing about the published output changed, so nothing may re-render —
    // including in an environment whose cache keeps nothing between calls.
    Cache::flush();

    RegenerateSiteErrorPagesAction::run($siteDomain->site_id, false);

    expect($store->writes)->toBe($writesAfterFirst);
});

it('regenerates when only the domain port changes', function (): void {
    $store = recordingStaticErrorPageStore();
    bindRecordingRenderer();
    $language = Language::factory()->english()->create();
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'port' => null, 'language_id' => $language->id]);
    RegenerateSiteErrorPagesAction::run($domain->site_id, false);
    $writesBefore = $store->writes;
    $fingerprint = resolve(ErrorPageRegenerationFingerprint::class);
    $before = $fingerprint->current($domain->site);

    $domain->updateQuietly(['port' => 8443]);

    expect($fingerprint->current($domain->site))->not->toBe($before);
    RegenerateSiteErrorPagesAction::run($domain->site_id, false);
    expect($store->writes)->toBeGreaterThan($writesBefore)
        ->and(data_get(resolve(ErrorPageManifestStore::class)->read(), 'sites.' . $domain->site_id . '.entries.0.port'))->toBe(8443);
});
