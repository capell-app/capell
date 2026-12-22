<?php

declare(strict_types=1);

use Capell\Core\Actions\PublicRead\ResolvePublicPageTextAction;
use Capell\Core\Actions\ResolvePublicPageByUrlAction;
use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Illuminate\Support\Facades\Exceptions;

/** @param  bool|list<bool>|Throwable  $answer  one answer for every page, the exact answers, or an error */
function publicPageTextRule(bool|array|Throwable $answer): HidesPublicPageText
{
    return new class($answer) implements HidesPublicPageText
    {
        public int $calls = 0;

        /** @param  bool|list<bool>|Throwable  $answer */
        public function __construct(private readonly bool|array|Throwable $answer) {}

        public function key(): string
        {
            return 'test';
        }

        public function hidesPublicPageText(array $pages): array
        {
            $this->calls++;
            throw_if($this->answer instanceof Throwable, $this->answer);

            return is_array($this->answer) ? $this->answer : array_fill(0, count($pages), $this->answer);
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

it('answers for a list of pages in one call to each package', function (): void {
    $pages = [publicPageTextFixture()[0], publicPageTextFixture()[0], publicPageTextFixture()[0]];
    $rule = publicPageTextRule([false, true, false]);
    $registry = resolve(PublicPageTextRegistry::class)->register($rule);

    expect($registry->areHidden($pages))->toBe([false, true, false])
        ->and($rule->calls)->toBe(1)
        ->and($registry->areHidden([]))->toBe([]);
});

it('hides the text of every page in a list when a package answers for too few of them', function (): void {
    Exceptions::fake();
    $registry = resolve(PublicPageTextRegistry::class)->register(publicPageTextRule([false]));

    expect($registry->areHidden([publicPageTextFixture()[0], publicPageTextFixture()[0]]))->toBe([true, true]);
    Exceptions::assertReported(UnexpectedValueException::class);
});

it('reports a package that cannot answer once for each run, however many pages it is asked about', function (): void {
    Exceptions::fake();
    $registry = resolve(PublicPageTextRegistry::class)->register(publicPageTextRule(new RuntimeException('Unreadable layout.')));
    [$page] = publicPageTextFixture();

    expect([$registry->isHidden($page), $registry->isHidden($page), $registry->areHidden([$page, $page])])->toBe([true, true, [true, true]]);
    Exceptions::assertReportedCount(1);

    app()->forgetScopedInstances();
    $registry->isHidden($page);
    Exceptions::assertReportedCount(2);
});

it('gives a resolved page address no hidden text while the page itself still resolves', function (bool $hidden): void {
    [$page, $translation, $site, $language] = publicPageTextFixture();
    resolve(PublicPageTextRegistry::class)->register(publicPageTextRule($hidden));

    $resolution = ResolvePublicPageByUrlAction::run($site, $language, (string) $page->pageUrls()->firstOrFail()->url);

    expect($resolution->found())->toBeTrue()
        ->and($resolution->fields->title)->toBe('Opening soon')
        ->and($resolution->fields->content)->toBe($hidden ? null : $translation->content);
})->with(['hidden' => true, 'shown' => false]);
