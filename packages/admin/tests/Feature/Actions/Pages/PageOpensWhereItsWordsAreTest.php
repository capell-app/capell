<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildPersonalDraftsAction;
use Capell\Admin\Actions\Dashboard\BuildRecentlyUpdatedAction;
use Capell\Admin\Actions\Dashboard\BuildWorkFirstActivityAction;
use Capell\Admin\Actions\Dashboard\BuildWorkFirstPublishingAction;
use Capell\Admin\Actions\HeaderNavigation\LoadHeaderNavigationChildrenAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Contracts\Pages\PageEditorProvider;
use Capell\Admin\Contracts\Pages\PageWordsEditor;
use Capell\Admin\Filament\Components\Forms\RepeaterTabs;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\ChildrenRelationManager;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

/** A package's editor that holds the words of every page whose layout says so, for whoever may use it. */
function wordsEditorForPages(bool $offered = true): void
{
    app()->instance('tests.words-editor', new readonly class($offered) implements PageWordsEditor
    {
        public function __construct(private bool $offered) {}

        public function urlFor(Page $page): ?string
        {
            return $this->offered ? 'https://example.test/parts/' . $page->getKey() : null;
        }

        public function editedByPerson(Page $page): bool
        {
            return false;
        }

        public function holdsWordsOf(Page $page): bool
        {
            // Reads what a real one reads, so a relation that was not loaded for the list costs a query here.
            return $page->layout?->key === 'built-from-parts' && $page->translations->isNotEmpty();
        }

        public function wordsNotice(): string
        {
            return 'The words of this page are in its parts.';
        }

        public function buttonLabel(): string
        {
            return 'Open the parts';
        }
    });
    app()->tag(['tests.words-editor'], PageEditorProvider::TAG);
}

/** @param  array<string, mixed>  $attributes */
function pageThatOpens(bool $fromParts, ?string $content = null, array $attributes = []): Page
{
    $language = Language::query()->first() ?? Language::factory()->english()->createOne();
    $site = Site::query()->first() ?? Site::factory()->language($language)->withTranslations($language)->createOne();
    $layout = Layout::query()->firstWhere('key', $fromParts ? 'built-from-parts' : 'plain-text')
        ?? Layout::factory()->createOne(['key' => $fromParts ? 'built-from-parts' : 'plain-text', 'site_id' => null]);

    return Page::factory()->site($site)->for($layout, 'layout')
        ->withTranslations($language, ['title' => 'Our vans', 'content' => $content])
        ->createOne($attributes)
        ->refresh();
}

function partsUrl(Page $page): string
{
    return 'https://example.test/parts/' . $page->getKey();
}

function listedPageUrl(Page $page): ?string
{
    $list = Livewire::test(ListPages::class)->instance();
    throw_unless($list instanceof ListPages, RuntimeException::class, 'Expected the Pages list.');
    $record = $list->getTableRecord((string) $page->getKey());
    throw_unless($record instanceof Page, RuntimeException::class, 'The page is not in the list.');
    $url = $list->getTable()->getRecordUrl($record);

    return is_string($url) ? Str::before($url, '?') : null;
}

function textBoxes(Testable $form): ?Section
{
    $instance = $form->instance();
    throw_unless($instance instanceof EditPage, RuntimeException::class, 'Expected the page form.');
    $section = collect($instance->getSchema('form')?->getFlatComponents(withHidden: false) ?? [])
        ->first(fn (mixed $component): bool => $component instanceof Section && $component->getHeading() === 'The words of this page are in its parts.');

    return $section instanceof Section ? $section : null;
}

it('opens the details of every page, with the editor that holds its words beside it', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $parts = pageThatOpens(fromParts: true);
    $text = pageThatOpens(fromParts: false, content: '<p>Open on Sundays</p>');

    foreach ([$parts, $text] as $page) {
        expect(listedPageUrl($page))->toBe(EditPage::getUrl(['record' => $page]))
            ->and(PageResource::getGlobalSearchResultUrl($page))->toBe(EditPage::getUrl(['record' => $page]));
    }

    Livewire::test(ListPages::class)
        ->assertTableActionHasLabel('visual-editor', 'Visual editor', $parts)
        ->assertTableActionHasUrl('visual-editor', partsUrl($parts), $parts)
        ->assertTableActionHasUrl('visual-editor', partsUrl($text), $text)
        // A phone shows the menu of the row only, and the styles that keep it in sight hang on this class.
        ->assertTableActionHasUrl('visual-editor-in-menu', partsUrl($text), $text)
        ->assertSeeHtml('capell-pages-table');
});

it('leads from the form of a page to its visual editor, for who may use it', function (): void {
    $this->actingAsAdmin();
    $page = pageThatOpens(fromParts: false);
    $form = static fn (): Testable => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    wordsEditorForPages(offered: false);
    $form()->assertActionHidden('visualEditor');

    wordsEditorForPages();
    $form()->assertActionVisible('visualEditor')
        ->assertActionHasLabel('visualEditor', 'Visual editor')
        ->assertActionHasUrl('visualEditor', partsUrl($page))
        ->assertSeeHtml('href="' . partsUrl($page) . '"');
});

it('opens the details from the dashboard and the site menu too', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $draft = pageThatOpens(fromParts: true, attributes: ['visible_from' => PublishSentinel::draftValue(), 'created_by' => auth()->id()]);
    $scheduled = pageThatOpens(fromParts: true, attributes: ['visible_from' => now()->addDays(2)]);
    $text = pageThatOpens(fromParts: false, attributes: ['visible_from' => PublishSentinel::draftValue(), 'created_by' => auth()->id()]);
    $user = auth()->user();
    throw_unless($user instanceof User, RuntimeException::class, 'Expected the signed-in person.');

    $drafts = collect(resolve(BuildPersonalDraftsAction::class)->handle($user, null, 10)->items)->pluck('editUrl', 'pageId');
    $updated = collect(resolve(BuildRecentlyUpdatedAction::class)->handle($user, null, null, 10)->items)->pluck('editUrl');
    $publishing = collect(BuildWorkFirstPublishingAction::run($user, null, null))->pluck('url', 'pageId');
    $activity = collect(BuildWorkFirstActivityAction::run($user, null, null, 10))->pluck('url', 'pageId');
    $menu = collect(LoadHeaderNavigationChildrenAction::run($user, LoadHeaderNavigationChildrenAction::MODE_SITE_ROOT, (int) $draft->site_id)->nodes)->pluck('editUrl', 'id');

    expect($drafts->all())->toEqualCanonicalizing([$draft->id => EditPage::getUrl(['record' => $draft]), $text->id => EditPage::getUrl(['record' => $text])])
        ->and($updated->all())->toContain(EditPage::getUrl(['record' => $draft]), EditPage::getUrl(['record' => $scheduled]), EditPage::getUrl(['record' => $text]))
        ->and($publishing->all())->toBe([$scheduled->id => EditPage::getUrl(['record' => $scheduled])])
        ->and($activity[$draft->id])->toBe(EditPage::getUrl(['record' => $draft]))
        ->and($activity[$text->id])->toBe(EditPage::getUrl(['record' => $text]))
        ->and($menu[$draft->id])->toBe(EditPage::getUrl(['record' => $draft]))
        ->and($menu[$text->id])->toBe(EditPage::getUrl(['record' => $text]));
});

it('offers no editor when no package has one, the person may not use it or the page is in the bin', function (Closure $given): void {
    $this->actingAsAdmin();
    $page = pageThatOpens(fromParts: true);
    $given($page);

    expect(resolve(ResolvePageEditorProviderAction::class)->editorUrl($page))->toBeNull();
})->with([
    'no package has an editor' => [fn (): Closure => static function (): void {}],
    'the person may not use it' => [fn (): Closure => static fn () => wordsEditorForPages(offered: false)],
    'the page is in the bin' => [fn (): Closure => static function (Page $page): void {
        wordsEditorForPages();
        $page->delete();
    }],
]);

it('asks no more of the database for more pages below a page', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $parent = pageThatOpens(fromParts: false);
    $addTwo = static function () use ($parent): void {
        pageThatOpens(fromParts: true, attributes: ['parent_id' => $parent->getKey()]);
        pageThatOpens(fromParts: false, attributes: ['parent_id' => $parent->getKey()]);
    };
    $queries = static function () use ($parent): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ChildrenRelationManager::class, ['ownerRecord' => $parent->refresh(), 'pageClass' => EditPage::class])->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $addTwo();
    $queries();
    $short = $queries();
    $addTwo();
    $addTwo();

    expect($queries())->toBe($short);
});

it('goes on from the create screen to the details', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $beside = pageThatOpens(fromParts: true);
    $language = Language::query()->firstOrFail();
    $type = Blueprint::factory()->page()->admin('configurator', DefaultPageConfigurator::getKey())->createOne();

    $create = Livewire::test(CreatePage::class)
        ->set('data.translations', [])
        ->fillForm([
            'name' => 'Prices',
            'blueprint_id' => $type->getKey(),
            'layout_id' => $beside->layout_id,
            'translations' => [(string) Str::uuid() => ['language_id' => $language->getKey(), 'title' => 'Prices']],
        ])
        ->call('create')
        ->assertHasNoFormErrors();
    $page = Page::query()->where('name', 'Prices')->sole();

    $create->assertRedirect(EditPage::getUrl(['record' => $page]));
});

it('asks no more of the database for a longer list', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $queries = static function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListPages::class)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    pageThatOpens(fromParts: true);
    pageThatOpens(fromParts: false);
    $queries();
    $short = $queries();

    for ($more = 0; $more < 4; $more++) {
        pageThatOpens(fromParts: true);
        pageThatOpens(fromParts: false);
    }

    expect($queries())->toBe($short);
});

it('says on the form where the words are, and keeps the empty text boxes closed below it', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $page = pageThatOpens(fromParts: true, content: '<p></p>');

    // The form's own address stays the form's: nobody who chose it is sent on.
    $this->get(EditPage::getUrl(['record' => $page]))->assertOk()
        ->assertSee('The words of this page are in its parts.')
        ->assertSee('href="' . partsUrl($page) . '"', escape: false)
        ->assertSee('Open the parts');

    expect(textBoxes(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]))?->isCollapsed())->toBeTrue();
});

it('never closes a text box that holds words', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $page = pageThatOpens(fromParts: true, content: '<p>Open on Sundays</p>');
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(textBoxes($form)?->isCollapsed())->toBeFalse();
});

it('keeps the form as it was for a plain text page', function (bool $offered): void {
    $this->actingAsAdmin();
    wordsEditorForPages($offered);
    $form = Livewire::test(EditPage::class, ['record' => pageThatOpens(fromParts: false)->getRouteKey()]);

    expect(textBoxes($form))->toBeNull();
    $form->assertDontSee('The words of this page are in its parts.');
})->with(['with the other editor' => [true], 'where the other editor does not open' => [false]]);

it('keeps the form as it was for a page that offers its title and content only', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages(offered: false);
    $page = pageThatOpens(fromParts: true, content: '<p></p>', attributes: ['meta' => [PageEditingMode::META_KEY => PageEditingMode::Simple->value]]);
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(textBoxes($form))->toBeNull();
    $form->assertDontSee('The words of this page are in its parts.');
});

it('still says where the words are, without the button, where the other editor does not open', function (bool $isCopy): void {
    $this->actingAsAdmin();
    wordsEditorForPages(offered: false);
    $page = pageThatOpens(fromParts: true, content: '<p></p>');

    if ($isCopy) {
        // MySQL keeps the column when an earlier test added it.
        DatabaseSchema::hasColumn('pages', 'workspace_id')
            || DatabaseSchema::table('pages', static fn (TableBlueprint $table) => $table->unsignedBigInteger('workspace_id')->default(0));
        Page::query()->whereKey($page->getKey())->toBase()->update(['workspace_id' => 7]);
        expect(PageReviewGuard::isStagedCopy($page->refresh()))->toBeTrue();
    }

    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSee('The words of this page are in its parts.')
        ->assertDontSee('Open the parts');

    expect(textBoxes($form)?->isCollapsed())->toBeTrue();
})->with(['a copy that waits in a workspace' => [true], 'a person who may not use it' => [false]]);

it('builds the fields of a form that no page has opened', function (): void {
    $configurator = new class extends DefaultPageConfigurator
    {
        public function fields(): RepeaterTabs
        {
            return $this->getTranslationFormSchema(Schema::make());
        }
    };

    expect($configurator->fields())->toBeInstanceOf(RepeaterTabs::class);
});

it('saves words typed in a box that was closed, and leaves the form as it stands', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $page = pageThatOpens(fromParts: true);
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $row = array_key_first($form->get('data.translations'));

    $form->set('data.translations.' . $row . '.content', '<p>Open on Sundays</p>')->call('save')->assertHasNoFormErrors();
    // The page is a plain text page from now on, yet the form that is open keeps its shape.
    $plain = Layout::factory()->createOne(['key' => 'plain-text', 'site_id' => null]);
    Page::query()->whereKey($page->getKey())->update(['layout_id' => $plain->getKey()]);
    $form->call('$refresh');

    expect($page->translations()->sole()->content)->toContain('Open on Sundays')
        ->and(textBoxes($form))->not->toBeNull()
        ->and(textBoxes($form)?->isCollapsed())->toBeFalse();
});
