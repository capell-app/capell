<?php

declare(strict_types=1);

use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Frontend\Actions\BuildPublicLayoutShellDataAction;
use Capell\Frontend\Actions\BuildPublicMainLayoutDataAction;
use Capell\Frontend\Support\Render\PublicViewQueryGuard;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Support\Facades\Cache;
use Pest\Expectation;

require_once dirname(__DIR__, 4) . '/tests/Support/FrontendViewFixture.php';

function hiddenPageBodyRule(bool $hidden): HidesPublicPageText
{
    return new class($hidden) implements HidesPublicPageText
    {
        /** @var list<bool> whether the page was rendering at each call */
        public array $askedWhileRendering = [];

        public function __construct(private readonly bool $hidden) {}

        public function key(): string
        {
            return 'test';
        }

        public function hidesPublicPageText(array $pages): array
        {
            $this->askedWhileRendering[] = resolve(PublicViewQueryGuard::class)->isActive();

            return array_fill(0, count($pages), $this->hidden);
        }
    };
}

it('asks the shared rule before the page body prints the text', function (bool $hidden): void {
    ['page' => $page] = frontendViewFixture();
    resolve(PublicPageTextRegistry::class)->register(hiddenPageBodyRule($hidden));

    $html = BuildPublicMainLayoutDataAction::run(null, $page, null, [], null, null, null)->contentHtml;

    expect($html)->toContain('Public title')
        ->when($hidden, static fn (Expectation $body): Expectation => $body->not->toContain('Public body'))
        ->unless($hidden, static fn (Expectation $body): Expectation => $body->toContain('Public body'));
})->with(['hidden' => true, 'shown' => false]);

it('asks the shared rule before a system page layout prints the text', function (bool $hidden): void {
    ['page' => $page] = frontendViewFixture(system: true);
    resolve(PublicPageTextRegistry::class)->register(hiddenPageBodyRule($hidden));
    $state = resolve(FrontendState::class);

    $shell = BuildPublicLayoutShellDataAction::run($state->theme(), $page, $state->layout(), $state->site());

    expect($shell->pageTitle)->toBe('Public title')
        ->and($shell->pageContent)->toBe($hidden ? '' : '<p>Public body</p>');
})->with(['hidden' => true, 'shown' => false]);

it('asks before a page renders, when a package may still query', function (string $path, int $status): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();
    $site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    Page::factory()->site($site)->home()->published()->withTranslations(slug: '/')->create(['meta' => null]);
    $rule = hiddenPageBodyRule(false);
    resolve(PublicPageTextRegistry::class)->register($rule);

    // A full address: a relative one takes the port of the test application's own address, and a redirect renders nothing.
    $this->get('http://localhost' . $path)->assertStatus($status);

    expect($rule->askedWhileRendering)->toContain(true)
        ->and($rule->askedWhileRendering[0])->toBeFalse();
})->with(['a page' => ['/', 200], 'an error page' => ['/a-missing-page', 404]]);
