<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Support\KeptPageForms;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

function takeOverPage(): Page
{
    return Page::factory()->withTranslations()->createOne([
        'name' => 'First name',
        'visible_from' => now()->subDay(),
        'visible_until' => null,
    ]);
}

function takeOverEditor(Page $page): Testable
{
    return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful();
}

/** Sam takes the page over from whoever holds it, and saves it under a new name when one is given. */
function samTakesOver(Page $page, ?string $name = null): User
{
    $first = Auth::user();
    assert($first instanceof User);
    $sam = test()->createUserWithRole('super_admin', ['name' => 'Sam']);

    test()->actingAs($sam);
    takeOverEditor($page)->callAction('take-over-content-lock')->assertHasNoActionErrors();

    if ($name !== null) {
        takeOverEditor($page)->fillForm(['name' => $name])->call('save')->assertHasNoFormErrors();
    }

    test()->actingAs($first);

    return $sam;
}

function samLeaves(): void
{
    ContentLock::query()->delete();
}

it('reloads the page after a take-over, so the form starts from the latest saved version', function (): void {
    $page = takeOverPage();
    takeOverEditor($page);

    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Sam']));

    takeOverEditor($page)
        ->callAction('take-over-content-lock')
        ->assertDispatched('content-lock-taken-over', pageId: $page->getKey())
        ->assertDispatched('content-lock-reloading', pageId: $page->getKey())
        ->assertNotified(__('capell-admin::message.content_lock_taken_over'))
        ->assertRedirect(PageResource::getUrl('edit', ['record' => $page]));

    expect(PageDraft::query()->count() + EditorScratchDraft::query()->count())->toBe(0);
});

it('says who is editing when an autosave is refused, and keeps the words in the form', function (): void {
    $page = takeOverPage();
    $editor = takeOverEditor($page);
    samTakesOver($page);

    $editor->fillForm(['name' => 'Late words'])
        ->call('autosave')
        ->assertSet('notSavedBecauseOf', 'Sam')
        ->assertSet('autosavedAt', null)
        ->assertSchemaStateSet(['name' => 'Late words']);

    expect(PageDraft::query()->count() + EditorScratchDraft::query()->count())->toBe(0);

    samLeaves();

    $editor->call('autosave')->assertSet('notSavedBecauseOf', null);

    expect(KeptPageForms::sole()['name'])->toBe('Late words');
});

it('says a refused save was not saved and who is editing', function (): void {
    $page = takeOverPage();
    $editor = takeOverEditor($page);
    samTakesOver($page);

    $editor->fillForm(['name' => 'Late words'])
        ->call('save')
        ->assertNotified(__('capell-admin::message.content_lock_not_saved', ['name' => 'Sam']))
        ->assertSet('notSavedBecauseOf', 'Sam');

    expect($page->refresh()->name)->toBe('First name');
});

it('never puts late words over what the new editor saved, even after they leave', function (string $method): void {
    $page = takeOverPage();
    $editor = takeOverEditor($page);
    samTakesOver($page, 'Saved by Sam');
    samLeaves();

    $editor->fillForm(['name' => 'Late words'])
        ->call($method)
        ->assertNotified(__('capell-admin::message.newer_save_blocked', ['name' => 'Sam']))
        ->assertSchemaStateSet(['name' => 'Late words']);

    expect($page->refresh()->name)->toBe('Saved by Sam')
        ->and(KeptPageForms::sole()['name'])->toBe('Late words');

    KeptPageForms::reopen(EditPage::class, $page)->assertNotified(__('capell-admin::scratch_drafts.restored_older'))->assertSet('data.name', 'Late words');
})->with(['save', 'saveAndPublish', 'saveFormOnly', 'saveAsDraft']);

it('refuses Publish, and offers the late words to copy, after the new editor published and left', function (): void {
    $page = takeOverPage();
    $editor = takeOverEditor($page);
    samTakesOver($page, 'Saved by Sam');
    samLeaves();

    $editor->fillForm(['name' => 'Late words'])
        ->callAction('save')
        ->assertSet('newerSaveBy', 'Sam')
        ->assertSeeHtml('data-capell-copy-my-text')
        ->assertSchemaStateSet(['name' => 'Late words']);

    expect($page->refresh()->name)->toBe('Saved by Sam');
});

it('refuses Save draft on a page somebody else has saved since', function (): void {
    $page = takeOverPage();
    $page->update(['visible_from' => now()->addCentury()]);

    $editor = takeOverEditor($page);
    samTakesOver($page, 'Saved by Sam');
    samLeaves();

    $editor->fillForm(['name' => 'Late words'])
        ->callAction('saveDraft')
        ->assertNotified(__('capell-admin::message.newer_save_blocked', ['name' => 'Sam']));

    expect($page->refresh()->name)->toBe('Saved by Sam');
});

it('goes by who saved it last for content that records no versions, such as an article', function (): void {
    $page = takeOverPage();
    StoredEvent::query()->toBase()->delete();
    $editor = takeOverEditor($page);

    Date::setTestNow(now()->addMinute());
    samTakesOver($page, 'Saved by Sam');
    samLeaves();
    StoredEvent::query()->toBase()->delete();

    $editor->fillForm(['name' => 'Late words'])
        ->call('save')
        ->assertNotified(__('capell-admin::message.newer_save_blocked', ['name' => 'Sam']));

    expect($page->refresh()->name)->toBe('Saved by Sam');

    Date::setTestNow();
});

it('does not let a request claim the form is newer than it is', function (string $property): void {
    $page = takeOverPage();
    $editor = takeOverEditor($page);

    expect(fn (): mixed => $editor->set($property, 999))->toThrow(CannotUpdateLockedPropertyException::class);
})->with(['pageVersionOpen', 'recordSavedAtOpen', 'newerSaveBy', 'notSavedBecauseOf']);

it('lets one person save twice in a row, and again after their lock ran out with nobody else saving', function (): void {
    $page = takeOverPage();
    $editor = takeOverEditor($page);

    foreach (['Once', 'Twice'] as $name) {
        $editor->fillForm(['name' => $name])->call('save')->assertHasNoFormErrors();
        expect($page->refresh()->name)->toBe($name);
    }

    samTakesOver($page);
    samLeaves();

    $editor->fillForm(['name' => 'Back again'])->call('save')->assertHasNoFormErrors()->assertSet('newerSaveBy', null);

    expect($page->refresh()->name)->toBe('Back again');
});

it('still refuses late words after their author unpublishes the page the new editor saved', function (): void {
    $page = takeOverPage();
    $editor = takeOverEditor($page);
    samTakesOver($page, 'Saved by Sam');
    samLeaves();

    $editor->fillForm(['name' => 'Late words'])->callAction('unpublishPage')->assertHasNoActionErrors();
    $editor->call('save')->assertNotified(__('capell-admin::message.newer_save_blocked', ['name' => 'Sam']));

    expect($page->refresh()->name)->toBe('Saved by Sam');
});

it('keeps refused words when their author takes the page back', function (): void {
    $page = takeOverPage();
    $editor = takeOverEditor($page);
    samTakesOver($page);

    $editor->fillForm(['name' => 'Late words'])
        ->call('autosave')
        ->callAction('take-over-content-lock')
        ->assertHasNoActionErrors();

    KeptPageForms::reopen(EditPage::class, $page)->assertSet('data.name', 'Late words');
});

it('saves over a save nobody was signed in for, but not over one the same person made elsewhere', function (bool $signedIn): void {
    $page = takeOverPage();
    $editor = takeOverEditor($page);
    $first = Auth::user();
    assert($first instanceof User);

    if (! $signedIn) {
        Auth::logout();
    }

    Page::query()->whereKey($page->getKey())->sole()->update(['name' => 'Saved elsewhere']);
    test()->actingAs($first);

    $editor->fillForm(['name' => 'Latest words'])->call('save')->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe($signedIn ? 'Saved elsewhere' : 'Latest words')
        ->and($editor->get('newerOwnSaveAt') !== null)->toBe($signedIn);
})->with(['the same person' => true, 'nobody signed in' => false]);
