<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Tables\Columns\LanguagesColumn;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;

function languagesColumnHtmlForTest(string $welshTitle): string
{
    $english = Language::factory()->english()->createOne();
    $welsh = Language::factory()->forCountry('Welsh', 'cy', 'cy', 'gb-wls', order: 2)->createOne();
    $site = Site::factory()->language($english)->createOne();
    $page = Page::factory()->site($site)->type(Blueprint::factory()->page()->createOne())->createOne();

    $page->translations()->delete();

    foreach ([[$english, 'Welcome'], [$welsh, $welshTitle]] as [$language, $title]) {
        $page->translations()->save(Translation::factory()->language($language)->make(['title' => $title, 'content' => null, 'meta' => null]));
    }

    $page = Page::query()->with(['site', 'translations.language'])->whereKey($page->getKey())->firstOrFail();

    return LanguagesColumn::make('translations.language')->record($page)->render()->render();
}

it('marks a language that has no title or content as incomplete on the Pages list', function (): void {
    expect(languagesColumnHtmlForTest(''))->toContain('data-translation-status="incomplete"');
});

it('marks a translated language as done on the Pages list', function (): void {
    expect(languagesColumnHtmlForTest('Croeso'))->toContain('data-translation-status="done"')
        ->not->toContain('data-translation-status="incomplete"');
});
