<?php

declare(strict_types=1);

use Capell\Admin\Support\TypedWork\SecretFields;
use Capell\Admin\Tests\Fixtures\KeepsTypedWorkCreateSite;
use Capell\Admin\Tests\Fixtures\KeepsTypedWorkEditUser;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    Filament::bootCurrentPanel();
    Language::factory()->createOne();
    Site::factory()->withTranslations()->createOne();
    $this->travelTo(now()->setTime(10, 42));
    $this->person = test()->createUserWithRole('super_admin', ['name' => 'Before']);
});

it('keeps what is typed on any edit screen for its author, and offers it to them alone', function (): void {
    $author = test()->authenticatedUser();
    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $this->person->getKey()])
        ->call('keepTypedWork')->assertDontSee('Kept for you at')
        ->set('data.name', 'Half a name')->call('keepTypedWork')->call('keepTypedWork')
        ->assertSee('Kept for you at 10:42. Visitors do not see this yet.')
        ->assertDontSee('You have unsaved work from');

    $work = EditorScratchDraft::query()->sole();
    expect($this->person->refresh()->getAttribute('name'))->toBe('Before');

    $this->actingAs(test()->createUserWithRole('super_admin'));
    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $this->person->getKey()])
        ->assertDontSee('You have unsaved work from')
        ->call('continueTypedWork', $work->id, $work->revision)->assertSet('data.name', 'Before')
        ->call('discardTypedWork', $work->id, $work->revision);
    expect($work->fresh())->not->toBeNull();

    $this->actingAs($author);
    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $this->person->getKey()])
        ->assertSee('You have unsaved work from today 10:42')
        ->call('continueTypedWork', $work->id, $work->revision)
        ->assertSet('data.name', 'Half a name')
        ->assertDontSee('You have unsaved work from')
        ->call('save')->assertHasNoErrors()
        ->assertDontSee('Kept for you at');

    expect(EditorScratchDraft::query()->count())->toBe(0)->and($this->person->refresh()->getAttribute('name'))->toBe('Half a name');
});

it('never stores a password, and leaves the one in the form when work is continued', function (): void {
    $typed = 'typed-' . str()->random(12);
    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $this->person->getKey()])
        ->set('data.name', 'Half a name')->set('data.password', $typed)->call('keepTypedWork');

    $work = EditorScratchDraft::query()->sole();
    expect($work->getRawOriginal('payload'))->not->toContain($typed)->and($work->payload)->not->toHaveKey('password');

    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $this->person->getKey()])
        ->set('data.password', 'in-the-form')
        ->call('continueTypedWork', $work->id, $work->revision)
        ->assertSet('data.name', 'Half a name')->assertSet('data.password', 'in-the-form');
});

it('leaves out fields whose name says they are secret, at any depth', function (): void {
    $form = ['name' => 'Kept', 'meta' => ['apiKey' => 'x', 'webhook_secret' => 'y', 'tokens' => 3, 'blocks' => [['access_token' => 'z', 'text' => 'Kept']]]];

    $kept = SecretFields::leftOut($form, null);

    expect($kept)->toBe(['name' => 'Kept', 'meta' => ['tokens' => 3, 'blocks' => [['text' => 'Kept']]]])
        ->and(SecretFields::putBack($kept, $form, null))->toEqual($form)
        ->and(SecretFields::putBack(['meta' => ['blocks' => []]], $form, null)['meta']['blocks'])->toBe([]);
});

it('says that somebody saved the record since, and discards on request', function (): void {
    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $this->person->getKey()])->set('data.name', 'Mine')->call('keepTypedWork');
    $this->travel(5)->minutes();
    $this->person->update(['name' => 'Theirs']);
    $work = EditorScratchDraft::query()->sole();

    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $this->person->getKey()])
        ->assertSee('has saved this since.')
        ->assertSet('data.name', 'Theirs')
        ->call('discardTypedWork', $work->id, $work->revision)
        ->assertDontSee('You have unsaved work from');

    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('shows and keeps nothing for somebody who may not change the record any more', function (): void {
    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $this->person->getKey()])->set('data.name', 'Mine')->call('keepTypedWork');
    $work = EditorScratchDraft::query()->sole();
    $editor = Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $this->person->getKey()])->assertSee('You have unsaved work from');

    $author = test()->authenticatedUser();
    $author->syncRoles([]);
    $this->actingAs($author->refresh());
    $screen = $editor->instance();
    // Each request looks it up again.
    unset($screen->typedWorkLeftBehind);

    expect($screen->typedWorkNotice()['work'])->toBeNull();

    $screen->data['name'] = 'More';
    $screen->keepTypedWork();
    $screen->continueTypedWork($work->id, (string) $work->revision);
    $screen->discardTypedWork($work->id, (string) $work->revision);

    expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Mine')->and($screen->data['name'])->toBe('More');
});

it('keeps a record that is not made yet, with every language, until it is made', function (): void {
    $first = Livewire::test(KeepsTypedWorkCreateSite::class)->set('data.name', 'A new site')->call('keepTypedWork')
        ->assertSee('Kept for you at 10:42. Visitors do not see this yet.');
    $work = EditorScratchDraft::query()->sole();

    expect($work->record_id)->toBe(0)->and($work->payload['translations'] ?? null)->toEqual($first->get('data.translations'));

    Livewire::test(KeepsTypedWorkCreateSite::class)
        ->assertSee('You have unsaved work from today 10:42')
        ->call('continueTypedWork', $work->id, $work->revision)
        ->assertSet('data.name', 'A new site')
        ->call('forgetTypedWork');

    expect(EditorScratchDraft::query()->count())->toBe(0);
});
