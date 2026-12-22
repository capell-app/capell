<?php

declare(strict_types=1);

use Capell\Core\Actions\PublicRead\ResolvePublicPageTextAction;
use Capell\Core\Actions\ResolvePublicPageByUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Illuminate\Support\Facades\Exceptions;

function publicPageTextRule(bool|Throwable $answer): HidesPublicPageText
{
    return new readonly class($answer) implements HidesPublicPageText
    {
        public function __construct(private bool|Throwable $answer) {}

        public function key(): string
        {
            return 'test';
        }

        public function hidesPublicPageText(Pageable $page): bool
        {
            throw_if($this->answer instanceof Throwable, $this->answer);

            return $this->answer;
        }
    };
}

/**
 * @param  array<string, mixed>  $meta
 * @return array{0: Page, 1: Translation, 2: Site, 3: Language}
 */
function publicPageTextFixture(array $meta = []): array
{
    $language = Language::factory()->createOne();
    $site = Site::factory()->language($language)->withTranslations($language)->createOne();
    $page = Page::factory()->site($site)->published()->withTranslations($language, [
        'title' => 'Opening soon',
        'content' => '<p>Wording that is still being checked.</p>',
        'meta' => $meta,
    ], slug: 'opening-soon')->createOne();

    return [$page, $page->translations()->firstOrFail(), $site, $language];
}

it('publishes a page text that nothing hides', function (): void {
    [$page, $translation] = publicPageTextFixture();
    resolve(PublicPageTextRegistry::class)->register(publicPageTextRule(false));

    $text = ResolvePublicPageTextAction::run($page, $translation);

    expect($text->content)->toBe('<p>Wording that is still being checked.</p>')
        ->and($text->summary)->toBe('Wording that is still being checked.')
        ->and($text->description)->toBe('Wording that is still being checked.');
});

it('withholds a hidden body and what would be made from it, and leaves the stored text alone', function (): void {
    [$page, $translation] = publicPageTextFixture();
    resolve(PublicPageTextRegistry::class)->register(publicPageTextRule(true));

    $text = ResolvePublicPageTextAction::run($page, $translation);

    expect($text->toArray())->toBe(['content' => null, 'summary' => null, 'description' => null])
        ->and($translation->content)->toBe('<p>Wording that is still being checked.</p>')
        ->and($translation->isDirty())->toBeFalse();
});

it('keeps a summary and description somebody typed when the body is hidden', function (): void {
    [$page, $translation] = publicPageTextFixture(['summary' => 'Doors open in May.', 'description' => 'Our new shop.']);
    resolve(PublicPageTextRegistry::class)->register(publicPageTextRule(true));

    expect(ResolvePublicPageTextAction::run($page, $translation)->toArray())
        ->toBe(['content' => null, 'summary' => 'Doors open in May.', 'description' => 'Our new shop.']);
});

it('withholds the text and reports the error when a package cannot answer', function (): void {
    Exceptions::fake();
    [$page, $translation] = publicPageTextFixture();
    resolve(PublicPageTextRegistry::class)->register(publicPageTextRule(new RuntimeException('Unreadable layout.')));

    expect(ResolvePublicPageTextAction::run($page, $translation)->content)->toBeNull();
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'Unreadable layout.');
});

it('gives a resolved page address no hidden text while the page itself still resolves', function (bool $hidden): void {
    [$page, $translation, $site, $language] = publicPageTextFixture();
    resolve(PublicPageTextRegistry::class)->register(publicPageTextRule($hidden));

    $resolution = ResolvePublicPageByUrlAction::run($site, $language, (string) $page->pageUrls()->firstOrFail()->url);

    expect($resolution->found())->toBeTrue()
        ->and($resolution->fields->title)->toBe('Opening soon')
        ->and($resolution->fields->content)->toBe($hidden ? null : $translation->content);
})->with(['hidden' => true, 'shown' => false]);
