<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\Page\ReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Component;
use Livewire\Exceptions\MaxNestingDepthExceededException;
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

// Livewire checks the depth of a property update only, so each case sends one. The paths are the deepest rich-text
// shapes ContentEditor produces: a table cell, a nested list, a list inside a blockquote and a link mark in a list.
dataset('deep rich text paths', [
    'first paragraph text' => ['content.content.0.content.0.text'],
    'table cell text' => ['content.content.0.content.0.content.0.content.0.content.0.text'],
    'nested list text' => ['content.content.0.content.0.content.1.content.0.content.0.content.0.content.0.text'],
    'list in blockquote' => ['content.content.0.content.0.content.0.content.0.content.0.content.0.content.0.text'],
    'link mark in list' => ['content.content.0.content.0.content.0.content.0.content.0.marks.0.attrs.href'],
]);

it('accepts a deep rich-text update on edit for an empty translation', function (string $path): void {
    $this->page->translations()->create([
        'language_id' => Language::query()->firstOrFail()->id,
        'title' => 'Empty',
        'content' => null,
        'meta' => ['slug' => 'empty'],
    ]);

    Livewire::test(EditPage::class, ['record' => $this->page->id])
        ->set('data.translations.record-2.' . $path, 'x')
        ->assertHasNoErrors();
})->with('deep rich text paths');

it('accepts a deep rich-text update on replicate for an empty translation', function (string $path): void {
    $this->page->translations()->create([
        'language_id' => Language::query()->firstOrFail()->id,
        'title' => 'Empty',
        'content' => null,
        'meta' => ['slug' => 'empty'],
    ]);

    Livewire::test(EditPage::class, ['record' => $this->page->id])
        ->mountAction(ReplicatePageAction::class)
        ->set('mountedActions.0.data.translations.record-2.' . $path, 'x')
        ->assertHasNoErrors();
})->with('deep rich text paths');

it('reads the host nesting limit from a numeric string and raises it for admin components only', function (): void {
    $host = AdminServiceProvider::hostNestingDepth('10');

    expect($host)->toBe(10)
        ->and(AdminServiceProvider::hostNestingDepth(null))->toBeNull()
        ->and(AdminServiceProvider::nestingDepthFor($host, true))->toBe(AdminServiceProvider::MIN_LIVEWIRE_NESTING_DEPTH)
        ->and(AdminServiceProvider::nestingDepthFor($host, false))->toBe(10)
        ->and(AdminServiceProvider::nestingDepthFor(64, true))->toBe(64)
        ->and(AdminServiceProvider::nestingDepthFor(null, true))->toBeNull();
});

it('keeps the host nesting limit for a public component', function (): void {
    $component = new class extends Component
    {
        /** @var array<string, mixed> */
        public array $a = [];

        public function render(): string
        {
            return '<div></div>';
        }
    };
    Livewire::component('capell-test-public-deep', $component::class);

    expect(fn () => Livewire::test('capell-test-public-deep')
        ->set('a.b.c.d.e.f.g.h.i.j.k', 'x'))
        ->toThrow(MaxNestingDepthExceededException::class);
});
