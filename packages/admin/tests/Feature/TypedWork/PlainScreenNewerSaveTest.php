<?php

declare(strict_types=1);

use Capell\Admin\Tests\Fixtures\KeepsTypedWorkPlainEditUser;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Language::factory()->createOne();
    Site::factory()->withTranslations()->createOne();
    $this->person = test()->createUserWithRole('super_admin', ['name' => 'Before']);
});

function plainScreen(int $key): Testable
{
    return Livewire::test(KeepsTypedWorkPlainEditUser::class, ['record' => $key]);
}

function continuedPlainScreen(int $key): Testable
{
    $work = EditorScratchDraft::query()->sole();

    return plainScreen($key)->call('continueTypedWork', $work->id, $work->revision)->assertSet('data.name', 'Mine');
}

it('asks before continued words replace what a colleague saved, and saves them on a yes', function (): void {
    $key = $this->person->getKey();
    plainScreen($key)->set('data.name', 'Mine')->call('keepTypedWork');
    $this->travel(5)->minutes();
    plainScreen($key)->set('data.name', 'Theirs')->call('save')->assertHasNoErrors();

    $screen = continuedPlainScreen($key)->call('save');

    // Closing the question does nothing more, so theirs is what is stored, and the words are still there.
    Notification::assertNotified();
    expect($this->person->refresh()->getAttribute('name'))->toBe('Theirs')
        ->and(EditorScratchDraft::query()->count())->toBe(1);

    $screen->assertSet('data.name', 'Mine')->dispatch('capell-save-over-newer-kept', form: $screen->instance()->getId());

    expect($this->person->refresh()->getAttribute('name'))->toBe('Mine')
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('asks nothing when the record is as it was when the words were typed', function (): void {
    $key = $this->person->getKey();
    plainScreen($key)->set('data.name', 'Mine')->call('keepTypedWork');
    $this->travel(5)->minutes();

    continuedPlainScreen($key)->call('save')->assertHasNoErrors();

    expect($this->person->refresh()->getAttribute('name'))->toBe('Mine');
});

it('asks nothing of somebody who continued no earlier words', function (): void {
    $key = $this->person->getKey();
    $screen = plainScreen($key)->set('data.name', 'Mine');
    $this->person->update(['name' => 'Theirs']);

    $screen->call('save')->assertHasNoErrors();

    expect($this->person->refresh()->getAttribute('name'))->toBe('Mine');
});
