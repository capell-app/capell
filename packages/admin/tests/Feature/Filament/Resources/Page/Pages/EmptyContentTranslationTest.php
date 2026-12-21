<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\Page\ReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    $this->actingAsAdmin();
    $english = Language::factory()->english()->createOne(['default' => true]);
    $site = Site::factory()->language($english)->withTranslations([$english])->createOne();
    $this->page = Page::factory()->createOne(['site_id' => $site->id, 'name' => 'Empty page']);
});

it('opens edit and replicate for a translation with empty content', function (mixed $content): void {
    $this->page->translations()->create([
        'language_id' => Language::query()->firstOrFail()->id,
        'title' => 'Empty',
        'content' => $content,
        'meta' => ['slug' => 'empty'],
    ]);

    $component = Livewire::test(EditPage::class, ['record' => $this->page->id])->assertOk();
    $component->mountAction(ReplicatePageAction::class)->assertOk();
})->with([
    'null' => [null],
    'empty string' => [''],
    'empty array json' => ['[]'],
    'empty object json' => ['{}'],
    'empty doc' => ['{"type":"doc","content":[]}'],
    'empty paragraph doc' => ['{"type":"doc","content":[{"type":"paragraph"}]}'],
    'empty html paragraph' => ['<p></p>'],
]);

it('accepts a nested content update on edit and replicate for an empty translation', function (): void {
    $this->page->translations()->create([
        'language_id' => Language::query()->firstOrFail()->id,
        'title' => 'Empty',
        'content' => null,
        'meta' => ['slug' => 'empty'],
    ]);

    $component = Livewire::test(EditPage::class, ['record' => $this->page->id]);
    $component->set('data.translations.record-2.content.content.0.attrs.textAlign', 'start')->assertHasNoErrors();
    $component->set('data.translations.record-2.content.content.0.content.0.text', 'x')->assertHasNoErrors();

    $component->mountAction(ReplicatePageAction::class);
    $component->set('mountedActions.0.data.translations.record-2.content.content.0.attrs.textAlign', 'start')->assertHasNoErrors();
    $component->set('mountedActions.0.data.translations.record-2.content.content.0.content.0.text', 'x')->assertHasNoErrors();
});

it('raises the Livewire nesting limit to fit the admin forms', function (): void {
    expect(config('livewire.payload.max_nesting_depth'))->toBeGreaterThanOrEqual(16);
});
