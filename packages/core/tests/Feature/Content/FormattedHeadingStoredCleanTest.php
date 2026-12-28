<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Content\PageHeading;
use Illuminate\Validation\ValidationException;

function pageWithHeading(array $meta): Translation
{
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->createOne();
    $page = Page::factory()->recycle($language)->site($site)->withTranslations($language, ['title' => 'Plain title', 'meta' => $meta])->createOne();

    return $page->translations()->sole();
}

it('stores a formatted heading clean, whoever saves the page', function (string $key): void {
    $translation = pageWithHeading([$key => '<em onclick="alert(1)">Plain</em> title<script>alert(1)</script>', 'summary' => '<b>kept as it was</b>']);

    expect($translation->getMeta($key))->toBe('<em>Plain</em> title')
        ->and($translation->getMeta('summary'))->toBe('<b>kept as it was</b>')
        ->and($translation->title)->toBe('Plain title');

    $translation->update(['meta' => [...(array) $translation->meta, $key => '<span class="accent" style="color:red">Plain</span> title']]);

    expect($translation->fresh()?->getMeta($key))->toBe('<span class="accent">Plain</span> title');
})->with(['title_html', 'hero_title_html']);

it('stores nothing for a formatted heading without words', function (mixed $value): void {
    expect(pageWithHeading(['title_html' => $value, 'summary' => 'Kept'])->meta)
        ->not->toHaveKey('title_html')
        ->toHaveKey('summary', 'Kept');
})->with([null, '', '<script>alert(1)</script>', [['a list']]]);

it('leaves the words of a page without a formatted heading as they are', function (): void {
    $translation = pageWithHeading(['summary' => 'Kept']);

    $translation->title = 'New title';
    $translation->save();

    expect($translation->fresh()?->meta)->not->toHaveKeys(['title_html', 'hero_title_html'])->toHaveKey('summary', 'Kept');
});

it('refuses a formatted heading longer than the page form takes, whoever saves it, and keeps what was stored', function (string $key): void {
    $translation = pageWithHeading([$key => '<em>Plain</em> title']);
    $tooLong = '<em>' . str_repeat('a', PageHeading::MAX_LENGTH) . '</em>';

    expect(fn (): bool => $translation->update(['meta' => [...(array) $translation->meta, $key => $tooLong]]))
        ->toThrow(ValidationException::class)
        ->and(Translation::query()->whereKey($translation->getKey())->sole()->getMeta($key))->toBe('<em>Plain</em> title')
        ->and(fn (): Translation => pageWithHeading([$key => $tooLong]))->toThrow(ValidationException::class);
})->with(['title_html', 'hero_title_html']);

it('takes a formatted heading that is exactly as long as allowed', function (): void {
    $longest = '<em>' . str_repeat('ä', PageHeading::MAX_LENGTH - strlen('<em></em>')) . '</em>';

    expect(pageWithHeading(['title_html' => $longest])->getMeta('title_html'))->toBe($longest);
});

it('still saves the other words of a page whose heading was stored longer before there was a limit', function (): void {
    $translation = pageWithHeading(['summary' => 'Old']);
    $long = '<em>' . str_repeat('a', PageHeading::MAX_LENGTH) . '</em>';
    Translation::query()->whereKey($translation->getKey())->toBase()->update(['meta' => json_encode(['title_html' => $long, 'summary' => 'Old'])]);

    $stored = Translation::query()->whereKey($translation->getKey())->sole();
    $stored->update(['meta' => [...(array) $stored->meta, 'summary' => 'New']]);

    expect($stored->fresh()?->meta)->toHaveKey('summary', 'New')->toHaveKey('title_html', $long);
});
