<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Actions\Translations\ResolveChangedSourceFieldsAction;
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

/** @return list<array<array-key, mixed>> what the buttons of an action on the edit page send when somebody clicks them */
function sentByButtons(Page $page, string $action): array
{
    $html = (string) Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html();
    preg_match_all(sprintf('~wire:click="mountAction\\(\'%s\', (.+?), JSON\\.parse\\(\'[^\']*form\\.translations[^\']*\'\\)\\)"~', $action), $html, $clicks);

    return array_map(static function (string $sent): array {
        $json = str(html_entity_decode($sent))->after("JSON.parse('")->beforeLast("')")->replace('\\u0022', '"')->toString();

        return (array) json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }, $clicks[1]);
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

it('says with each button which language it is for', function (): void {
    $french = Language::factory()->createOne(['name' => 'Français', 'code' => 'fr', 'default' => false, 'order' => 3]);
    $this->site->translations()->save(Translation::factory()->language($french)->make(['title' => 'Site']));
    $wanted = array_map(static fn (Language $language): array => ['language_id' => $language->getKey()], [$this->english, $french]);

    // Once in the menu of the tabs and once under them.
    expect(sentByButtons(languageStatePage(null), 'add'))->toEqualCanonicalizing([...$wanted, ...$wanted]);

    $page = languageStatePage('Menu');
    changeGermanTitle($page, 'Unsere Speisekarte');
    $english = $page->translations()->where('language_id', $this->english->getKey())->firstOrFail();

    expect(sentByButtons($page, 'markChecked'))->toBe([['item' => 'record-' . $english->getKey()]]);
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

it('does not call a switched-off language missing, and lists a page with words in a deleted one', function (): void {
    $welsh = Language::factory()->createOne(['name' => 'Cymraeg', 'code' => 'cy', 'default' => false]);
    $french = Language::factory()->createOne(['name' => 'Français', 'code' => 'fr', 'default' => false, 'status' => false]);
    $this->site->translations()->save(Translation::factory()->language($french)->make(['title' => 'Site']));
    $page = languageStatePage('Menu');
    Translation::factory()->translatable($page)->language($welsh)->createOne(['title' => 'Bwydlen', 'content' => null, 'meta' => null]);
    $welsh->delete();

    expect(listedLanguageStates())->toBe(['done', 'done']);
});

it('counts languages written in one save as written together, whichever tab is saved first', function (): void {
    // The installation's default language has the first tab, and is saved before the German text it is measured against.
    $page = languageStatePage('Menu');
    $page->translations()->get()->each(
        static fn (Translation $translation): bool => $translation->update(['meta' => ['slug' => 'menu-' . $translation->language_id]]),
    );
    $keys = $page->translations()->get()->mapWithKeys(
        static fn (Translation $translation): array => [$translation->language_id => 'record-' . $translation->getKey()],
    );

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.translations.' . $keys[$this->german->getKey()] . '.title', 'Unsere Speisekarte')
        ->set('data.translations.' . $keys[$this->english->getKey()] . '.title', 'Our menu')
        ->call('save')
        ->assertHasNoFormErrors();

    $english = $page->translations()->where('language_id', $this->english->getKey())->firstOrFail();
    $german = $page->translations()->where('language_id', $this->german->getKey())->firstOrFail();

    expect($english->title)->toBe('Our menu')
        ->and($german->title)->toBe('Unsere Speisekarte')
        ->and(ResolveChangedSourceFieldsAction::run($english, $german))->toBe([]);
});
