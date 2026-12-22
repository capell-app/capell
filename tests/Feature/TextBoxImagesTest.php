<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    Storage::fake('public');
    config()->set('files.max_upload_mb', 1);
    test()->actingAsAdmin();
});

/** @param  array<string, mixed>  $sent */
function sendImageBox(array $sent): Testable
{
    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)
        ->type(Blueprint::factory()->page()->create(['meta' => ['content_structure' => 'html']]))
        ->create(['visible_from' => now()->subDay()]);
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => '<p>Our shop</p>'])->create();

    return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction(
        TestAction::make('attachFiles')
            ->schemaComponent('translations.record-' . $translation->getKey() . '.content', schema: 'form')
            ->arguments(['editorSelection' => ['type' => 'text', 'anchor' => 1, 'head' => 1]]),
        $sent,
    );
}

it('puts a photo and its description in the text', function (): void {
    $editor = sendImageBox(['file' => UploadedFile::fake()->image('shop.jpg', 20, 20), 'alt' => 'The shop front']);

    $editor->assertHasNoFormErrors()
        ->assertDispatched('run-rich-editor-commands', static function (string $event, array $sent): bool {
            $image = $sent['commands'][0]['arguments'][0] ?? [];

            return ($image['type'] ?? null) === 'image'
                && $image['attrs']['alt'] === 'The shop front'
                && filled($image['attrs']['src']);
        });
});

it('names the limit when no photo that fits was chosen', function (): void {
    $editor = sendImageBox(['alt' => 'The shop front']);

    expect(implode(' ', $editor->errors()->all()))->toContain('Choose a photo of up to 1 MB.');
    $editor->assertNotDispatched('run-rich-editor-commands');
});
