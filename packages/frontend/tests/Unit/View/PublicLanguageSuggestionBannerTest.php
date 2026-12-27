<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\FrontendSettingsReaderInterface;
use Capell\Frontend\Enums\VisitorLanguageDetection;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 5) . '/tests/Support/FrontendViewFixture.php';

it('renders one banner variant per active hydrated language without queries', function (): void {
    $english = new Language(['name' => 'English', 'code' => 'en', 'locale' => 'en_GB']);
    $english->id = 1;

    $arabic = new Language(['name' => 'Arabic', 'code' => 'ar']);
    $arabic->id = 2;

    $domains = new Collection([
        new SiteDomain(['status' => true])->setRelation('language', $english),
        new SiteDomain(['status' => true])->setRelation('language', $arabic),
        new SiteDomain(['status' => true])->setRelation('language', $english),
        new SiteDomain(['status' => false])->setRelation('language', new Language(['code' => 'de'])),
        new SiteDomain(['status' => true]),
    ]);
    $site = new Site;
    $site->setRelation('siteDomains', $domains);
    resolve(FrontendState::class)->withSite($site)->withLanguage($english);
    $this->mock(FrontendSettingsReaderInterface::class)
        ->shouldReceive('visitorLanguageDetection')->andReturn(VisitorLanguageDetection::Banner);

    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $html = Blade::render('<x-capell::language-suggestion-banner />');
        $dom = frontendRenderedDom($html);
        expect(domCount($dom, '//*[@data-capell-language-variant]'))->toBe(2)
            ->and(domCount($dom, '//*[@data-capell-language-variant="ar" and @dir="rtl"]'))->toBe(1)
            ->and(domCount($dom, '//*[@data-capell-language-variant="en-gb"]//*[@data-capell-language-suggest="ar"]'))->toBe(1)
            ->and(domCount($dom, '//*[@data-capell-language-reverted]'))->toBe(4);
        $site->unsetRelation('siteDomains');
        expect(trim(Blade::render('<x-capell::language-suggestion-banner />')))->toBe('')
            ->and($connection->getQueryLog())->toBe([]);
    } finally {
        $connection->disableQueryLog();
    }
});

it('only lets a same-origin url become the revert link from the origin cookie', function (): void {
    $english = new Language(['name' => 'English', 'code' => 'en', 'locale' => 'en_GB']);
    $english->id = 1;

    $arabic = new Language(['name' => 'Arabic', 'code' => 'ar']);
    $arabic->id = 2;

    $site = new Site;
    $site->setRelation('siteDomains', new Collection([
        new SiteDomain(['status' => true])->setRelation('language', $english),
        new SiteDomain(['status' => true])->setRelation('language', $arabic),
    ]));
    resolve(FrontendState::class)->withSite($site)->withLanguage($english);
    $this->mock(FrontendSettingsReaderInterface::class)
        ->shouldReceive('visitorLanguageDetection')->andReturn(VisitorLanguageDetection::Redirect);

    $html = Blade::render('<x-capell::language-suggestion-banner />');

    expect($html)
        ->toContain('function sameOriginUrl(')
        ->toContain('reveal(variant, revert, sameOriginUrl(originUrl))')
        ->not->toContain('reveal(variant, revert, originUrl)');
});

it('names a language in the words of the sentence, and keeps a name that somebody chose', function (): void {
    $german = new Language(['name' => 'German', 'code' => 'de', 'locale' => 'de_DE']);
    $german->id = 1;

    $english = new Language(['name' => 'English', 'code' => 'en', 'locale' => 'en_GB']);
    $english->id = 2;

    $french = new Language(['name' => 'Français', 'code' => 'fr', 'locale' => 'fr_FR']);
    $french->id = 3;

    $site = new Site;
    $site->setRelation('siteDomains', new Collection(array_map(
        static fn (Language $language): SiteDomain => new SiteDomain(['status' => true])->setRelation('language', $language),
        [$german, $english, $french],
    )));
    resolve(FrontendState::class)->withSite($site)->withLanguage($german);
    $this->mock(FrontendSettingsReaderInterface::class)
        ->shouldReceive('visitorLanguageDetection')->andReturn(VisitorLanguageDetection::Banner);

    $words = preg_replace('/\s+/', ' ', strip_tags(Blade::render('<x-capell::language-suggestion-banner />')));

    expect($words)->toContain('Diese Seite gibt es auch auf Englisch.')
        ->toContain('Auf Englisch ansehen')
        ->toContain('Sie sehen diese Seite jetzt auf Deutsch.')
        ->toContain('Diese Seite gibt es auch auf Français.')
        ->toContain('This page is also available in German.')
        // Nobody wrote the French sentence, so it is the English one, with the English name in it.
        ->not->toContain('anglais')
        ->not->toContain('auf English')
        ->not->toContain('auf German');
});
