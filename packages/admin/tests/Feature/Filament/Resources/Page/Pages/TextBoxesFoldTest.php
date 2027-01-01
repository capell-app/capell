<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Pages\PageEditorProvider;
use Capell\Admin\Contracts\Pages\PageWordsEditor;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Section;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('opens the text boxes of a page without text while visitors have not seen it', function (bool $isPublished): void {
    app()->instance('test.words.editor', Mockery::mock(PageWordsEditor::class, [
        'urlFor' => null, 'holdsWordsOf' => true, 'wordsNotice' => 'Page text', 'buttonLabel' => '', 'editedByPerson' => false,
    ]));
    app()->tag('test.words.editor', PageEditorProvider::TAG);
    $this->actingAsAdmin();
    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $page = Page::factory()->site($site)->withTranslations($language, ['content' => null])->create([
        'visible_from' => $isPublished ? now()->subDay() : PublishSentinel::draftValue(),
    ]);

    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->instance();
    $boxes = collect($form->getSchema('form')?->getFlatComponents() ?? [])
        ->first(fn (mixed $component): bool => $component instanceof Section && $component->getHeading() === 'Page text');

    expect($boxes)->toBeInstanceOf(Section::class)->and($boxes->isCollapsed())->toBe($isPublished);
})->with(['a new page' => false, 'a live page built from sections' => true]);
