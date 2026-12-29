<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Frontend\Actions\WarmCriticalFrontendPagesAction;
use Capell\Frontend\Data\PublicPageResultsContentData;
use Capell\Frontend\Http\Middleware\ServeStaticMaintenancePage;
use Capell\Frontend\Support\Error\ErrorPageFallbackManifestStore;
use Capell\Frontend\Support\Error\ErrorPageLanguage;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Capell\Frontend\Support\Maintenance\MaintenanceManifestStore;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\View\ComponentAttributeBag;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

const VISITOR_TEXTS = [
    'frontend/resources/views',
    'core/resources/views',
];

/** @return list<string> every line that differs between English and German, in English */
function englishVisitorLines(): array
{
    $root = dirname(__DIR__, 2) . '/resources/lang';
    $lines = [];

    foreach (['generic', 'errors', 'languages', 'messages'] as $group) {
        $german = Arr::dot(require $root . '/de/' . $group . '.php');

        foreach (Arr::dot(require $root . '/en/' . $group . '.php') as $key => $line) {
            if ($line !== $german[$key] && ! str_contains((string) $line, ':') && strlen((string) $line) > 3) {
                $lines[] = $line;
            }
        }
    }

    return [...$lines, 'Previous', 'Next', 'Your browser does not support the video tag.', 'Page not found', 'This page does not exist'];
}

/** What a visitor sees, or has read out. */
function visitorWords(string $html): string
{
    $html = (string) preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $html);
    preg_match_all('/\s(?:aria-label|title|alt|placeholder|data-[a-z-]+-label|content)="([^"]*)"/i', $html, $attributes);

    return html_entity_decode(strip_tags(str_replace('<', ' <', $html)) . ' | ' . implode(' | ', $attributes[1]), ENT_QUOTES | ENT_HTML5);
}

/** @return list<string> */
function englishLeftIn(string $html): array
{
    $words = visitorWords($html);

    return array_values(array_filter(
        englishVisitorLines(),
        static fn (string $line): bool => preg_match('/(?<!\pL)' . preg_quote($line, '/') . '(?!\pL)/u', $words) === 1,
    ));
}

/** A language as the installer makes it: the code is short and the locale has a region. */
function siteInLanguage(string $code, string $locale, string $domain): Site
{
    config()->set('capell-frontend.html_cache', false);
    config()->set('capell-frontend.write_html_cache', false);
    Cache::flush();
    $language = Language::factory()->forCountry($code, $locale, $code, $code)->create();
    $site = Site::factory()
        ->withTranslations($language, siteDomainData: ['domain' => $domain, 'scheme' => 'http', 'path' => null, 'default' => true])
        ->create(['language_id' => $language->id]);
    Page::factory()->site($site)->home()->withTranslations($language, data: ['title' => 'Werkstatt', 'content' => '<p>Wir bauen Möbel.</p>'], slug: '/')->create();

    return $site->refresh();
}

it('has every text of the Frontend in German, with the same blanks to fill', function (string $file): void {
    $root = dirname(__DIR__, 2) . '/resources/lang';
    $english = Arr::dot(require $root . '/en/' . $file);
    $german = is_file($root . '/de/' . $file) ? Arr::dot(require $root . '/de/' . $file) : [];

    expect(array_keys($german))->toBe(array_keys($english));

    foreach ($english as $key => $line) {
        preg_match_all('/:[a-z]+/', (string) $line, $asked);
        preg_match_all('/:[a-z]+/', (string) $german[$key], $kept);

        expect($german[$key])->not->toBe('', $key)
            ->and(collect($kept[0])->sort()->values()->all())->toBe(collect($asked[0])->sort()->values()->all(), $key);
    }
})->with(fn (): array => array_map(basename(...), glob(dirname(__DIR__, 2) . '/resources/lang/en/*.php') ?: []));

it('has a German line for every text that a view for visitors asks for', function (): void {
    $missing = [];

    foreach (VISITOR_TEXTS as $folder) {
        foreach (File::allFiles(dirname(__DIR__, 3) . '/' . $folder) as $file) {
            preg_match_all('/(?:__|trans|trans_choice|@lang)\(\s*([\'"])((?:\\\\.|(?!\1).)+)\1/', $file->getContents(), $asked);

            foreach (array_unique($asked[2]) as $key) {
                $key = stripslashes($key);

                // The framework's own refusal is compared with, and never shown.
                if ($key !== 'This action is unauthorized.' && ! Lang::hasForLocale($key, 'de')) {
                    $missing[] = $file->getRelativePathname() . ': ' . $key;
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

it('draws a page of a German site without a word of ours in English', function (string $locale): void {
    siteInLanguage('de', $locale, 'localhost');

    $html = (string) $this->followingRedirects()->get('/', ['HTTP_HOST' => 'localhost'])->assertOk()->getContent();

    expect($html)->toContain('Wir bauen Möbel.')->toContain('lang="' . str_replace('_', '-', $locale) . '"')->toContain('Zum Hauptinhalt springen')
        ->and(englishLeftIn($html))->toBe([]);
})->with(['de_DE', 'de']);

it('draws the parts of a list and a video in German', function (): void {
    app()->setLocale('de_DE');
    $results = new LengthAwarePaginator(range(1, 10), 57, 10, 2, ['path' => '/']);

    $html = Blade::render(<<<'BLADE'
        <x-capell::pagination.summary :results="$results" />
        <x-capell::pagination.wire-simple-links :paginator="$results" />
        <x-capell::no-results />
        BLADE, ['results' => $results]);

    expect(preg_replace('/\s+/', ' ', visitorWords($html)))->toContain('Angezeigt: 11 bis 20 – insgesamt 57 Ergebnisse')->toContain('Zurück')->toContain('Weiter')->toContain('Keine Ergebnisse gefunden.')
        ->and(englishLeftIn($html))->toBe([])
        ->and(__('Your browser does not support the video tag.'))->toBe('Ihr Browser kann dieses Video nicht abspielen.');
});

it('answers a missing page and a closed site in German', function (int $status): void {
    app()->setLocale('de_DE');

    $request = Request::create('http://site.test/no-such-page');
    app()->instance('request', $request);

    // The handler makes the error views known; the file is asked for by its path, because an application may have its own.
    resolve(ExceptionHandler::class)->render($request, new HttpException($status));
    $html = view()->file(dirname(__DIR__, 2) . '/resources/views/errors/' . $status . '.blade.php', ['exception' => new HttpException($status)])->render();

    expect(englishLeftIn($html))->toBe([])->and($html)->toContain('lang="de-DE"');
})->with([401, 402, 403, 404, 410, 419, 429, 500, 503]);

it('answers an address that a German site does not have wholly in German, and the next site in its own language', function (string $path, string $visitor): void {
    app()->setLocale('en');
    siteInLanguage('de', 'de_DE', 'de.example.test');
    siteInLanguage('en', 'en_GB', 'en.example.test');
    $this->withHeader('User-Agent', $visitor);

    for ($round = 1; $round <= 2; $round++) {
        $german = (string) $this->get('http://de.example.test' . $path)->assertNotFound()->getContent();

        expect(englishLeftIn($german))->toBe([])
            ->and($german)->toContain('lang="de-DE"')->toContain('Zur Startseite')
            ->and(app()->getLocale())->toBe('en')
            ->and(Date::getLocale())->toBe('en');

        $english = (string) $this->get('http://en.example.test' . $path)->assertNotFound()->getContent();

        expect($english)->toContain('lang="en-GB"')->toContain('Back to homepage')->not->toContain('Zur Startseite');
    }
})->with([
    'the plain answer for a crawler' => ['/gibt-es-nicht', 'Googlebot/2.1'],
    'an old address that looks like a file' => ['/alte/seite.php', 'Mozilla/5.0'],
]);

it('takes the language of the plain error and maintenance pages from what is stored for the address, without the database', function (): void {
    app()->setLocale('en');
    $manifest = resolve(ErrorPageFallbackManifestStore::class);
    $before = File::exists($manifest->path()) ? File::get($manifest->path()) : null;
    $domain = ['scheme' => 'http', 'port' => null, 'domain' => 'shop.example.test', 'logo_url' => null, 'copy' => []];
    $manifest->replaceSite(987_001, [[...$domain, 'path' => '/', 'site_domain_id' => 987_001, 'locale' => 'en_GB'], [...$domain, 'path' => '/de', 'site_domain_id' => 987_002, 'locale' => 'de_DE']]);
    // The handler makes the error views known, as in the test above.
    resolve(ExceptionHandler::class)->render(Request::create('http://shop.example.test/'), new HttpException(503));
    DB::enableQueryLog();

    try {
        $draw = static function (string $path): string {
            app()->instance('request', Request::create('http://shop.example.test' . $path));

            return view()->file(dirname(__DIR__, 2) . '/resources/views/errors/503.blade.php', ['exception' => new HttpException(503)])->render();
        };

        expect($draw('/de/bild.png'))->toContain('lang="de-DE"')->toContain('Zur Startseite')
            ->and(englishLeftIn($draw('/de/bild.png')))->toBe([])
            ->and($draw('/picture.png'))->toContain('lang="en-GB"')->toContain('Back to homepage')
            ->and(app()->getLocale())->toBe('en')
            ->and(DB::getQueryLog())->toBe([]);

        // A site closed at once, with no page of its own stored for that.
        config()->set('capell.lockdown.file', storage_path('framework/testing/german-visitor-lockdown.json'));
        resolve(LockdownStore::class)->activateFor(new GenericUser(['id' => 1]));
        $request = Request::create('http://shop.example.test/de');
        app()->instance('request', $request);
        $closed = resolve(ServeStaticMaintenancePage::class)->handle($request, static fn (): Response => new Response('open'));

        expect($closed->getStatusCode())->toBe(503)
            ->and($closed->getContent())->toContain('lang="de-DE"')
            ->and(englishLeftIn((string) $closed->getContent()))->toBe([]);
    } finally {
        DB::disableQueryLog();
        File::delete(storage_path('framework/testing/german-visitor-lockdown.json'));
        $before === null ? File::delete($manifest->path()) : File::put($manifest->path(), $before);
    }
});

it("gives a new site's own pages their words in the language of the site, whoever creates it", function (): void {
    app()->setLocale('en');
    $german = siteInLanguage('de', 'de_DE', 'de.example.test');
    $english = siteInLanguage('en', 'en_GB', 'en.example.test');
    $creator = resolve(PageCreator::class);

    foreach (['createErrorPage', 'createMaintenancePage', 'createWelcomePage'] as $create) {
        $translation = $creator->{$create}($german, $german->languages)->translations()->sole();
        $stored = html_entity_decode(json_encode([$translation->title, $translation->content, Arr::except($translation->meta, 'slug')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        expect($stored)->not->toMatch('/\b(page|the|this|please|your|welcome|maintenance)\b/i');
    }

    expect($creator->createErrorPage($english, $english->languages)->translations()->sole()->title)->toBe('Page not found')
        ->and(data_get($creator->createErrorPage($german, $german->languages)->translations()->sole()->meta, 'error_status_copy.404.headline'))->toBe('Seite nicht gefunden');
});

it('keeps dates and the locale of a region while its words come from the language', function (): void {
    resolve(FrontendLocaleScope::class)->apply('de_AT');

    try {
        expect(app()->getLocale())->toBe('de_AT')
            ->and(__('capell-frontend::generic.next'))->toBe('Weiter')
            ->and(Date::parse('2026-01-05')->translatedFormat('j. F Y'))->toBe('5. Jänner 2026');
    } finally {
        resolve(FrontendLocaleScope::class)->restore();
    }
});

it("never lets one site's language reach the next in the same worker", function (): void {
    // The page cache and the static export draw pages one after the other in one process, through the application's kernel.
    app()->setLocale('en');
    siteInLanguage('de', 'de_DE', 'de.example.test');
    siteInLanguage('en', 'en_GB', 'en.example.test');
    $kernel = resolve(Kernel::class);
    $drawn = [];
    $recording = new class($kernel, $drawn) implements Kernel
    {
        /** @param  array<string, string>  $drawn */
        public function __construct(private readonly Kernel $kernel, private array &$drawn) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            $response = $this->kernel->handle($request);
            $this->drawn[$request->getHost()] = (string) $response->getContent();

            return $response;
        }

        public function terminate($request, $response): void
        {
            $this->kernel->terminate($request, $response);
        }

        public function getApplication()
        {
            return $this->kernel->getApplication();
        }
    };

    new WarmCriticalFrontendPagesAction($recording)->warm();
    new WarmCriticalFrontendPagesAction($recording)->warm();

    expect($drawn['de.example.test'])->toContain('Zum Hauptinhalt springen')
        ->and(englishLeftIn($drawn['de.example.test']))->toBe([])
        ->and($drawn['en.example.test'])->toContain('Skip to main content')->not->toContain('Zum Hauptinhalt springen')
        ->and(app()->getLocale())->toBe('en')
        ->and(__('capell-frontend::generic.skip_link'))->toBe('Skip to main content');
});

it('counts one result as one', function (string $locale, string $summary, string $announced): void {
    app()->setLocale($locale);

    $drawn = Blade::render('<x-capell::pagination.summary :results="$results" />', ['results' => new LengthAwarePaginator([1], 1, 10, 1, ['path' => '/'])]);
    $read = view('capell::public.page-results', [
        'attributes' => new ComponentAttributeBag,
        'renderData' => new PublicPageResultsContentData(resultCount: 1, empty: false, renderedItems: '', renderedNoResults: '', renderedPagination: ''),
    ])->render();

    expect(preg_replace('/\s+/', ' ', visitorWords($drawn)))->toContain($summary . ' |')
        ->and(trim((string) preg_replace('/\s+/', ' ', strip_tags($read))))->toBe($announced);
})->with([
    'German' => ['de_DE', 'Angezeigt: 1 Ergebnis', '1 Ergebnis'],
    'English' => ['en', 'Showing 1 result', '1 result'],
]);

it('finds the language of the plain pages without a Host header, and reads the stored list once for a request', function (): void {
    app()->setLocale('en');
    $manifest = resolve(ErrorPageFallbackManifestStore::class);
    $before = File::exists($manifest->path()) ? File::get($manifest->path()) : null;
    $maintenance = resolve(MaintenanceManifestStore::class);
    $maintenanceBefore = File::exists($maintenance->path()) ? File::get($maintenance->path()) : null;
    $manifest->replaceSite(987_003, [['scheme' => 'http', 'port' => null, 'domain' => 'probe.example.test', 'path' => '/', 'site_domain_id' => 987_003, 'locale' => 'de_DE', 'logo_url' => null, 'copy' => []]]);

    try {
        // What a health check over HTTP/1.0 sends: no Host, and the web server gives its port as text.
        $request = Request::create('http://probe.example.test/health');
        $request->headers->remove('Host');
        $request->server->set('SERVER_PORT', '80');
        app()->instance('request', $request);

        expect(ErrorPageLanguage::locale())->toBe('de_DE');

        File::delete($manifest->path());

        expect(ErrorPageLanguage::locale())->toBe('de_DE');

        // The same request is told that its site is closed for maintenance.
        $maintenance->write(['version' => 2, 'global_active' => false, 'sites' => ['987003' => ['active' => true, 'domains' => [['scheme' => 'http', 'port' => null, 'domain' => 'probe.example.test', 'path' => '/']]]]]);
        $closed = resolve(ServeStaticMaintenancePage::class)->handle($request, static fn (): Response => new Response('open'));

        expect($closed->getStatusCode())->toBe(503)->and($closed->getContent())->toContain('lang="de-DE"');
    } finally {
        $before === null ? File::delete($manifest->path()) : File::put($manifest->path(), $before);
        $maintenanceBefore === null ? File::delete($maintenance->path()) : File::put($maintenance->path(), $maintenanceBefore);
    }
});
