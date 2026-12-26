<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    $this->german = Language::factory()->createOne(['name' => 'Deutsch', 'code' => 'de', 'default' => false, 'order' => 1]);
    $this->english = Language::factory()->english()->createOne(['name' => 'English', 'order' => 2]);
    // The site is written in German first, whatever the installation's default language is.
    $this->site = Site::factory()->language($this->german)->withTranslations([$this->german, $this->english])->createOne();
});

/** A German page and, unless null, its English title. */
function languageStatePage(?string $englishTitle, ?Site $site = null): Page
{
    $page = Page::factory()->site($site ?? test()->site)->type(Blueprint::factory()->page()->createOne())->createOne();
    $page->translations()->forceDelete();

    foreach ([[test()->german, 'Speisekarte ' . $page->getKey()], [test()->english, $englishTitle]] as [$language, $title]) {
        if ($title !== null) {
            Translation::factory()->translatable($page)->language($language)->createOne(['title' => $title, 'content' => null, 'meta' => null]);
        }
    }

    return $page;
}

function changeGermanTitle(Page $page, string $title): void
{
    $page->translations()->where('language_id', test()->german->getKey())->firstOrFail()->update(['title' => $title]);
}

/** @return list<string> the states of the flags in the Pages list, page by page in the order of the list */
function listedLanguageStates(): array
{
    $html = Livewire::test(ListPages::class)->toggleAllTableColumns()
        ->loadTable()
        ->html();
    preg_match_all('~data-translation-status="([^"]*)"~', (string) $html, $states);

    return $states[1];
}

it('shows the state of each language in the Pages list', function (?string $englishTitle, bool $germanChanges, string $state): void {
    $page = languageStatePage($englishTitle);

    if ($germanChanges) {
        changeGermanTitle($page, 'Unsere Speisekarte');
    }

    expect(listedLanguageStates())->toBe(['done', $state]);
})->with([
    'missing' => [null, false, 'missing'],
    'incomplete' => ['', false, 'incomplete'],
    'a title of one space is incomplete' => [' ', false, 'incomplete'],
    'done' => ['Menu', false, 'done'],
    'needs another look' => ['Menu', true, 'needs_update'],
]);

it('shows the state of each language on the edit page', function (?string $englishTitle, bool $germanChanges, string $seen, ?string $notSeen): void {
    $page = languageStatePage($englishTitle);

    if ($germanChanges) {
        changeGermanTitle($page, 'Unsere Speisekarte');
    }

    $test = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $test->assertSeeHtml($seen);

    foreach (array_filter(explode('|', (string) $notSeen)) as $other) {
        $test->assertDontSeeHtml($other);
    }
})->with([
    'missing' => [null, false, 'data-missing-languages', 'Needs another look|% filled in'],
    'incomplete' => ['', false, '0% filled in', 'data-missing-languages|Needs another look'],
    'done' => ['Menu', false, 'English', 'data-missing-languages|Needs another look|% filled in'],
    'needs another look' => ['Menu', true, 'Needs another look', 'data-missing-languages|% filled in'],
]);

it("names only the languages of the page's own site as missing", function (): void {
    $welsh = Language::factory()->createOne(['name' => 'Cymraeg', 'code' => 'cy', 'default' => false]);
    $other = Site::factory()->language($this->german)->withTranslations([$this->german, $welsh])->createOne();
    languageStatePage('Menu');
    languageStatePage(null, $other);

    $html = Livewire::test(ListPages::class)->toggleAllTableColumns()->loadTable()->html();
    preg_match_all('~x-tooltip\.raw="([^"]*: Missing)"~', (string) $html, $missing);

    expect($missing[1])->toBe(['Cymraeg: Missing']);
});

it('asks the database no more for a longer list', function (): void {
    $queries = static function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        listedLanguageStates();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    languageStatePage(null);
    languageStatePage('Menu');
    $queries();
    $short = $queries();

    foreach (range(1, 6) as $number) {
        languageStatePage($number % 2 === 0 ? null : 'Menu number ' . $number);
    }

    expect($queries())->toBe($short);
});

it('closes a language with "I have checked it" and opens it again on the next change', function (): void {
    $page = languageStatePage('Menu');
    changeGermanTitle($page, 'Unsere Speisekarte');
    $english = $page->translations()->where('language_id', $this->english->getKey())->firstOrFail();
    $checked = TestAction::make('markChecked')->schemaComponent('translations')->arguments(['item' => 'record-' . $english->getKey()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction($checked)
        ->assertMountedActionModalSee('Unsere Speisekarte')
        ->callMountedAction()
        ->assertNotified(__('capell-admin::translation_review.checked', ['language' => 'English']));

    expect(listedLanguageStates())->toBe(['done', 'done'])
        ->and($english->refresh()->title)->toBe('Menu');

    changeGermanTitle($page, 'Speisekarte im Sommer');
    expect(listedLanguageStates())->toBe(['done', 'needs_update']);
});

it('keeps a language open when the source changes while the person looks at it', function (): void {
    $page = languageStatePage('Menu');
    changeGermanTitle($page, 'Unsere Speisekarte');
    $english = $page->translations()->where('language_id', $this->english->getKey())->firstOrFail();

    $test = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(TestAction::make('markChecked')->schemaComponent('translations')->arguments(['item' => 'record-' . $english->getKey()]));

    changeGermanTitle($page, 'Speisekarte im Sommer');

    $test->callMountedAction()
        ->assertNotified(__('capell-admin::translation_review.changed_meanwhile', ['source' => 'Deutsch']));

    expect(listedLanguageStates())->toBe(['done', 'needs_update']);
});
