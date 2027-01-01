<?php

declare(strict_types=1);

use Capell\Admin\Actions\MutateContentPresenterAction;
use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Actions\Page\ReplicatePageAction as HeaderReplicatePageAction;
use Capell\Admin\Filament\Actions\Table\ReplicatePageAction as RowReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\Actions\BulkPublishPagesBulkAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

const COPIED_ENGLISH = '<h2 class="mine">Fresh fish</h2><p>Every <strong>day</strong>. <a href="https://example.com/fish">Our boats</a></p><p><img src="https://example.com/fish.jpg" alt="Fish"></p>';
const COPIED_GERMAN = '<h2>Frischer Fisch</h2><p>Jeden <strong>Tag</strong> für Sie.</p>';

beforeEach(function (): void {
    $this->actingAsAdmin();
    $this->english = Language::factory()->english()->createOne(['default' => true]);
    $this->german = Language::factory()->createOne(['name' => 'German', 'code' => 'de', 'default' => false]);
    $this->site = Site::factory()->language($this->english)->withTranslations([$this->english, $this->german])->createOne();
});

/**
 * @param  array<string, string>  $contents
 * @param  array<string, mixed>  $attributes
 */
function pageToCopy(array $contents, array $attributes = []): Page
{
    $page = Page::factory()->createOne(['site_id' => test()->site->id, 'name' => 'Fish', ...$attributes]);

    foreach ($contents as $language => $content) {
        $page->translations()->create([
            'language_id' => test()->{$language}->id,
            'title' => 'Fish ' . $language,
            'content' => $content,
            'meta' => ['slug' => 'fish', 'description' => 'About fish', 'formatted_title' => 'Our <em>fish</em>', 'some_package_setting' => 'kept'],
        ]);
    }

    return $page->refresh();
}

function copyFrom(Page $page, bool $header): Page
{
    $component = $header
        ? Livewire::test(EditPage::class, ['record' => $page->id])
        : Livewire::test(ListPages::class);
    $action = $header ? HeaderReplicatePageAction::class : TestAction::make(RowReplicatePageAction::class)->table($page);
    $component->mountAction($action)->callMountedAction()->assertHasNoActionErrors();

    return Page::query()->whereKeyNot($page->id)->latest('id')->firstOrFail();
}

function storedContent(Page $page, Language $language): ?string
{
    $content = DB::table((new Translation)->getTable())
        ->where('translatable_type', $page->getMorphClass())
        ->where('translatable_id', $page->id)
        ->where('language_id', $language->id)
        ->value('content');

    return is_string($content) ? $content : null;
}

it('copies the text of every language exactly, and the copy is a draft', function (bool $header): void {
    $page = pageToCopy(['english' => COPIED_ENGLISH, 'german' => COPIED_GERMAN]);

    $copy = copyFrom($page, $header);

    expect(storedContent($copy, $this->english))->toBe(COPIED_ENGLISH)
        ->and(storedContent($copy, $this->german))->toBe(COPIED_GERMAN)
        ->and(PagePublishSentinel::isDraftValue($copy->visible_from))->toBeTrue()
        ->and($copy->visible_until)->toBeNull()
        ->and(PagePublishSentinel::isDraftValue($page->fresh()?->visible_from))->toBeFalse();

    foreach ($copy->translations as $translation) {
        expect($translation->meta['description'] ?? null)->toBe('About fish')
            ->and($translation->meta['formatted_title'] ?? null)->toBe('Our <em>fish</em>')
            ->and($translation->meta['some_package_setting'] ?? null)->toBe('kept');
    }
})->with(['edit screen' => true, 'list' => false]);

it('copies a page made of blocks as a list of blocks that hold HTML', function (bool $header): void {
    $blueprint = Blueprint::factory()->page()->createOne(['meta' => ['content_structure' => ContentStructure::Blocks]]);
    $blocks = json_encode([['type' => 'content', 'data' => ['content' => COPIED_GERMAN]]], JSON_THROW_ON_ERROR);
    $page = pageToCopy(['english' => $blocks], ['blueprint_id' => $blueprint->id]);

    $copy = copyFrom($page, $header);
    $stored = json_decode((string) storedContent($copy, $this->english), true, flags: JSON_THROW_ON_ERROR);

    expect(array_is_list($stored))->toBeTrue()
        ->and($stored)->toHaveCount(1)
        ->and($stored[0]['type'])->toBe('content')
        ->and($stored[0]['data']['content'])->toBe(COPIED_GERMAN);
})->with(['edit screen' => true, 'list' => false]);

it('copies the text of a page type that shows no text editor', function (): void {
    $blueprint = Blueprint::factory()->page()->createOne(['meta' => [PageEditingMode::META_KEY => PageEditingMode::LayoutFirst->value]]);
    $page = pageToCopy(['english' => COPIED_ENGLISH], ['blueprint_id' => $blueprint->id]);

    expect(storedContent(copyFrom($page, true), $this->english))->toBe(COPIED_ENGLISH);
});

it('asks for no publish date on the copy form', function (): void {
    $page = pageToCopy(['english' => COPIED_ENGLISH]);

    Livewire::test(EditPage::class, ['record' => $page->id])
        ->mountAction(HeaderReplicatePageAction::class)
        ->assertFormFieldIsHidden('visible_from');
});

it('says the copy is a draft and links to it from the list', function (): void {
    $copy = copyFrom(pageToCopy(['english' => COPIED_ENGLISH]), false);
    $message = FilamentNotificationSnapshots::pull()->firstOrFail(fn (Notification $message): bool => $message->getActions() !== []);
    $link = collect($message->getActions())->whereInstanceOf(Action::class)->sole();

    expect($message->getTitle())->toBe(__('capell-admin::message.replicate_success_draft_unpublished'))
        ->and($link->getLabel())->toBe(__('capell-admin::button.open_copy'))
        ->and($link->getUrl())->toBe(PageResource::getUrl('edit', ['record' => $copy]));
});

it('keeps the dates of a copy that an open workspace stages', function (): void {
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stagesNewRecords(): bool
        {
            return true;
        }

        public function stageForReview(): bool
        {
            return true;
        }
    });
    $page = pageToCopy(['english' => COPIED_ENGLISH]);

    $copy = copyFrom($page, false);

    expect(PagePublishSentinel::isDraftValue($copy->visible_from))->toBeFalse();
});

it('reads a stored editor document as its text, so opening and saving keeps it', function (): void {
    $document = json_encode(['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Every day.']]],
    ]], JSON_THROW_ON_ERROR);
    $page = pageToCopy(['english' => $document]);

    Livewire::test(EditPage::class, ['record' => $page->id])->call('save')->assertHasNoErrors();

    expect(storedContent($page, $this->english))->toBe('<p>Every day.</p>')
        ->and(MutateContentPresenterAction::run($document, ContentStructure::Blocks))->toBe([['type' => 'content', 'data' => ['content' => '<p>Every day.</p>']]])
        ->and(MutateContentPresenterAction::run('{"type":"doc"}'))->not->toBe('<p></p>');
});

/** A package's text editors in a page's settings: one the copy window shows, and two it does not. */
function extenderWithTextEditors(): PageSchemaExtender
{
    return new class implements PageSchemaExtender
    {
        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $schema, array $tabs): array
        {
            return $tabs;
        }

        public function extendTranslationComponentsForHook(Schema $schema, PageTranslationSchemaHookEnum $hook): array
        {
            return $hook !== PageTranslationSchemaHookEnum::AfterTitle ? [] : [
                RichEditor::make('meta.shown_text'),
                RichEditor::make('meta.hero')->hiddenOn('replicate'),
                Group::make([RichEditor::make('no_results')])->statePath('meta')->hiddenOn('replicate'),
            ];
        }

        public function extendSidebarComponents(Schema $schema): array
        {
            return [];
        }
    };
}

it('stores what every text editor of the page form would save, also one the copy window does not show', function (bool $header): void {
    app()->bind('test.text-editors', extenderWithTextEditors(...));
    app()->tag(['test.text-editors'], PageSchemaExtender::TAG);

    $page = pageToCopy(['english' => COPIED_ENGLISH, 'german' => COPIED_GERMAN]);
    $texts = ['shown_text' => COPIED_GERMAN, 'hero' => COPIED_ENGLISH, 'no_results' => '<p>Nothing <em>yet</em></p>'];

    foreach ($page->translations as $translation) {
        $translation->update(['meta' => [...(array) $translation->meta, ...$texts]]);
    }

    $copy = copyFrom($page, $header);

    Livewire::test(ListPages::class)
        ->selectTableRecords([$copy->id])
        ->callAction(TestAction::make(BulkPublishPagesBulkAction::class)->table()->bulk())
        ->assertHasNoActionErrors();

    expect(PagePublishSentinel::isDraftValue($copy->fresh()?->visible_from))->toBeFalse()
        ->and($copy->translations()->get())->toHaveCount(2);

    foreach ($copy->translations()->get() as $translation) {
        expect(array_intersect_key((array) $translation->meta, $texts))->toEqual($texts)
            ->and($translation->meta['some_package_setting'] ?? null)->toBe('kept');
    }
})->with(['edit screen' => true, 'list' => false]);

/** An SEO package shows the description a second time on the edit screen only, under the same state path. */
function extenderWithHiddenTwinOfTheDescription(): PageSchemaExtender
{
    return new class implements PageSchemaExtender
    {
        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $schema, array $tabs): array
        {
            return $tabs;
        }

        public function extendTranslationComponentsForHook(Schema $schema, PageTranslationSchemaHookEnum $hook): array
        {
            return $hook !== PageTranslationSchemaHookEnum::BeforeSearchMeta ? [] : [
                Section::make()
                    ->schema([Textarea::make('description')])
                    ->statePath('meta')
                    ->visibleOn(['edit', 'editOption']),
            ];
        }

        public function extendSidebarComponents(Schema $schema): array
        {
            return [];
        }
    };
}

it('keeps the description when a package holds a hidden twin of its field', function (bool $header): void {
    app()->bind('test.hidden-twin', extenderWithHiddenTwinOfTheDescription(...));
    app()->tag(['test.hidden-twin'], PageSchemaExtender::TAG);

    $copy = copyFrom(pageToCopy(['english' => COPIED_ENGLISH, 'german' => COPIED_GERMAN]), $header);

    expect($copy->translations->map(fn (Translation $translation): mixed => $translation->meta['description'] ?? null)->all())
        ->toBe(['About fish', 'About fish']);
})->with(['edit screen' => true, 'list' => false]);

it('leaves the description empty when the person empties it beside a hidden twin', function (bool $header): void {
    app()->bind('test.hidden-twin', extenderWithHiddenTwinOfTheDescription(...));
    app()->tag(['test.hidden-twin'], PageSchemaExtender::TAG);

    $page = pageToCopy(['english' => COPIED_ENGLISH]);
    $component = $header
        ? Livewire::test(EditPage::class, ['record' => $page->id])
        : Livewire::test(ListPages::class);
    $action = $header ? HeaderReplicatePageAction::class : TestAction::make(RowReplicatePageAction::class)->table($page);
    $component->mountAction($action);
    $key = array_key_first($component->get('mountedActions.0.data.translations'));

    $component->set('mountedActions.0.data.translations.' . $key . '.meta.description', '')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $copy = Page::query()->whereKeyNot($page->id)->sole();

    expect($copy->translations->sole()->meta['description'] ?? null)->toBeEmpty();
})->with(['edit screen' => true, 'list' => false]);
