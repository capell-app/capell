<?php

declare(strict_types=1);

use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Filament\PlainLabel;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Livewire\GlobalSearch;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    test()->actingAsAdmin();
    // An install creates the default roles, and drawing a screen does not.
    SeedRolePresetRolesAction::run();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();
});

/** @return array<string, string> every text in the questions language file, by its key, such as pages.add_page.question */
function questionTexts(string $locale): array
{
    return Arr::dot(require dirname(__DIR__, 3) . '/resources/lang/' . $locale . '/search_questions.php');
}

/** @return array<string, string> question => the address it opens, as the search box lists them */
function questionsFoundFor(string $search): array
{
    $results = expectPresent(Filament::getGlobalSearchProvider())->getResults($search)?->getCategories()->get(__('capell-admin::search_questions.group')) ?? [];

    return collect($results)->mapWithKeys(fn (GlobalSearchResult $result): array => [PlainLabel::from($result->title) => $result->url])->all();
}

it('answers each everyday question in English', function (string $search, string $question, string $screen): void {
    expect(questionsFoundFor($search))->toHaveKey(questionTexts('en')[$question . '.question'], $screen::getUrl());
})->with([
    ['how do I add a page?', 'pages.add_page', PageResource::class],
    ['create new page', 'pages.add_page', PageResource::class],
    ['find a page', 'pages.find_page', PageResource::class],
    ['put a page under another page', 'pages.move_page', PageResource::class],
    ['delete a page', 'pages.remove_page', PageResource::class],
    ['change the text on my page', 'pages.change_content', PageResource::class],
    ['schedule', 'pages.publish', PageResource::class],
    ['go live', 'pages.publish', PageResource::class],
    ['change url', 'pages.change_address', PageResource::class],
    ['undo', 'pages.restore_version', PageResource::class],
    ['upload a photo', 'media.upload', MediaResource::class],
    ['put a picture on a page', 'media.upload', MediaResource::class],
    ['alt text', 'media.describe_image', MediaResource::class],
    ['where is this photo used', 'media.find_usage', MediaResource::class],
    ['how do I delete a photo?', 'media.delete_used_file', MediaResource::class],
    ['add a colleague', 'users.invite', UserResource::class],
    ['did not get the invitation email', 'users.invitation_missing', UserResource::class],
    ['change permissions', 'users.change_role', UserResource::class],
    ['remove a user', 'users.remove_access', UserResource::class],
    ['what are the settings for', 'settings.what_changes', SettingsPage::class],
    ['do settings affect my live site', 'settings.visitor_impact', SettingsPage::class],
    ['reset a setting', 'settings.undo_change', SettingsPage::class],
    ['missing settings', 'settings.hidden_settings', SettingsPage::class],
]);

it('answers each everyday question in German', function (string $search, string $question, string $screen): void {
    app()->setLocale('de');

    expect(questionsFoundFor($search))->toHaveKey(questionTexts('de')[$question . '.question'], $screen::getUrl());
})->with([
    ['Wie kann ich eine neue Seite anlegen?', 'pages.add_page', PageResource::class],
    ['Seite suchen', 'pages.find_page', PageResource::class],
    ['Seite verschieben', 'pages.move_page', PageResource::class],
    ['Seite löschen', 'pages.remove_page', PageResource::class],
    ['Text ändern', 'pages.change_content', PageResource::class],
    ['Seite veröffentlichen', 'pages.publish', PageResource::class],
    ['Link ändern', 'pages.change_address', PageResource::class],
    ['rückgängig', 'pages.restore_version', PageResource::class],
    ['Foto hochladen', 'media.upload', MediaResource::class],
    ['Alternativtext', 'media.describe_image', MediaResource::class],
    ['Wo wird das Foto verwendet?', 'media.find_usage', MediaResource::class],
    ['Foto löschen', 'media.delete_used_file', MediaResource::class],
    ['Benutzer einladen', 'users.invite', UserResource::class],
    ['Einladung erneut senden', 'users.invitation_missing', UserResource::class],
    ['Rechte ändern', 'users.change_role', UserResource::class],
    ['Benutzer sperren', 'users.remove_access', UserResource::class],
    ['Was ist in den Einstellungen', 'settings.what_changes', SettingsPage::class],
    ['Einstellungen live Website', 'settings.visitor_impact', SettingsPage::class],
    ['Einstellung zurücksetzen', 'settings.undo_change', SettingsPage::class],
    ['Einstellung fehlt', 'settings.hidden_settings', SettingsPage::class],
]);

it('has the same questions in every language, and each is found by its own words', function (string $locale): void {
    // Catches: a question added in one language only, a missing text, and a question nobody could find.
    app()->setLocale($locale);

    expect(array_keys(questionTexts($locale)))->toEqualCanonicalizing(array_keys(questionTexts('en')))
        ->and(array_filter(questionTexts($locale), blank(...)))->toBe([]);

    foreach (questionTexts($locale) as $key => $text) {
        if (str_ends_with((string) $key, '.question')) {
            expect(questionsFoundFor($text))->toHaveKey($text);
        }
    }
})->with(['en', 'de']);

it('shows the answer under the question, with the names the buttons have', function (string $locale): void {
    app()->setLocale($locale);
    $answers = [];

    foreach (questionTexts($locale) as $key => $question) {
        if (str_ends_with($key, '.question')) {
            $results = expectPresent(expectPresent(Filament::getGlobalSearchProvider())->getResults($question))->getCategories()->get(__('capell-admin::search_questions.group'));
            $answers[$key] = expectPresent(collect($results)->firstWhere('title', $question))->details[0];
        }
    }

    expect($answers)->not->toContain('')
        ->and(implode(' ', $answers))->not->toMatch('/:[a-z_]+/')
        ->and($answers['pages.add_page.question'])->toContain((string) __('capell-admin::button.new_page'));
})->with(['en', 'de']);

it('leaves out questions about a screen the person cannot open', function (): void {
    Permission::findOrCreate('ViewAny:Page', 'web');
    test()->actingAs(test()->createUserWithPermission(['ViewAny:Page']));

    expect(questionsFoundFor('page'))->not->toBe([])
        ->and(questionsFoundFor('photo used'))->toBe([])
        ->and(questionsFoundFor('colleague'))->toBe([])
        ->and(questionsFoundFor('settings'))->toBe([]);

    auth()->logout();

    expect(questionsFoundFor('page'))->toBe([]);
});

it('shows the answers in the search box, after everything else', function (): void {
    Livewire::test(GlobalSearch::class)
        ->set('search', 'invite')
        ->assertOk()
        ->assertSeeInOrder(['Actions', 'Invite someone', 'Questions', 'How do I give someone access?', 'We email them a link to choose their own password.']);
});
