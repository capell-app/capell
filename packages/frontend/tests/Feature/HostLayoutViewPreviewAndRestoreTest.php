<?php

declare(strict_types=1);

use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\Themes\LayoutViewRegistry;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\Tests\Support\ScriptFixture;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;

/*
 * A frontend the host application writes itself (its own views, registered
 * through LayoutViewRegistry from the app rather than from a theme package)
 * must get the same draft preview and page history as a Capell theme. The
 * "Choose your frontend" docs page states this; these tests pin it.
 */

beforeEach(function (): void {
    config()->set('capell-frontend.write_html_cache', false);
    Cache::flush();

    $this->hostViews = new ScriptFixture;
    $this->hostViews->write('page.blade.php', '<article class="host-page"><x-capell::layout class="page-default" /></article>');
    $this->hostViews->write('shell.blade.php', '<!DOCTYPE html><html lang="en"><head><title>Host shell</title></head><body><div class="host-shell">{{ $slot }}</div></body></html>');
    View::addNamespace('host-frontend', $this->hostViews->root);

    $views = resolve(LayoutViewRegistry::class);
    $views->registerMaster('host-frontend::page', 'Host page');
    $views->registerLayout('host-frontend::shell', 'Host shell');

    $this->language = Language::factory()->createOne(['code' => 'en']);
    $this->theme = Theme::factory()->defaultMeta()->createOne();
    $this->site = Site::factory()
        ->language($this->language)
        ->theme($this->theme)
        ->withTranslations(languages: $this->language, siteDomainData: [
            'default' => true,
            'domain' => 'host-frontend.test',
            'scheme' => 'http',
            'path' => null,
        ])
        ->create();
    $this->hostLayout = Layout::factory()->site($this->site)->createOne([
        'meta' => ['master_file' => 'host-frontend::page', 'layout_file' => 'host-frontend::shell'],
    ]);
});

afterEach(function (): void {
    $this->hostViews->close();
});

function hostFrontendPage(Site $site, Language $language, Layout $layout, string $content): Page
{
    $page = Page::factory()
        ->site($site)
        ->type(Blueprint::factory()->page()->create(['meta' => ['content_structure' => 'html']]))
        ->layout($layout)
        ->withTranslations(
            languages: $language,
            data: ['title' => 'Harbour opening times', 'content' => $content],
            slug: '/opening-times',
        )
        ->create();
    defer()->invoke();

    return $page;
}

it('previews a draft through views the host app registered, while the public URL stays hidden', function (): void {
    $page = hostFrontendPage($this->site, $this->language, $this->hostLayout, '<p>Draft: open daily from nine.</p>');
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->save();
    defer()->invoke();

    $page->refresh();

    expect($page->isPending())->toBeTrue();
    $this->get('http://host-frontend.test/opening-times')->assertNotFound();

    $preview = resolve(ThemePreviewRendererInterface::class)->render($this->theme, $this->site, $page);
    $html = (string) $preview->getContent();

    expect($preview->getStatusCode())->toBe(200)
        ->and($html)->toContain('class="host-shell"')
        ->toContain('class="host-page"')
        ->toContain('Draft: open daily from nine.');
});

it('serves the restored version through views the host app registered', function (): void {
    $page = hostFrontendPage($this->site, $this->language, $this->hostLayout, '<p>Open daily from nine.</p>');
    $page->load(['translations', 'pageUrls']);
    $page->save();

    $restorable = resolve(RollbackService::class)->currentVersion($page->uuid);

    $page->translations()->firstOrFail()->forceFill(['content' => '<p>Closed until spring.</p>'])->save();
    $page->load(['translations', 'pageUrls']);
    $page->save();

    defer()->invoke();

    expect((string) $this->get('http://host-frontend.test/opening-times')->assertOk()->getContent())
        ->toContain('class="host-shell"')
        ->toContain('Closed until spring.');

    ApplyRollbackAction::run($page->fresh(), $restorable);
    defer()->invoke();

    $content = (string) $this->get('http://host-frontend.test/opening-times')->assertOk()->getContent();

    expect($content)->toContain('class="host-shell"')
        ->toContain('class="host-page"')
        ->toContain('Open daily from nine.')
        ->not->toContain('Closed until spring.')
        ->not->toContain($page->uuid)
        ->and(resolve(PublicHtmlSafetyInspector::class)->containsAuthoringSurface($content))->toBeFalse();
});
