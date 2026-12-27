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
use Capell\Admin\Enums\PageOpeningChoice;
use Capell\Admin\Filament\Components\Forms\RepeaterTabs;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\ChildrenRelationManager;
use Capell\Admin\Support\HeaderNavigation\HeaderNavigationAccessResolver;
use Capell\Admin\Support\Pages\NarrowScreen;
use Capell\Admin\Support\Pages\PageOpeningPreference;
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

it('opens a page in the editor that holds its words, and a plain text page in the form', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $parts = pageThatOpens(fromParts: true);
    $text = pageThatOpens(fromParts: false, content: '<p>Open on Sundays</p>');

    expect(listedPageUrl($parts))->toBe(partsUrl($parts))
        ->and(listedPageUrl($text))->toBe(EditPage::getUrl(['record' => $text]))
        ->and(PageResource::getGlobalSearchResultUrl($parts))->toBe(partsUrl($parts))
        ->and(PageResource::getGlobalSearchResultUrl($text))->toBe(EditPage::getUrl(['record' => $text]));
});

it('opens it there from the dashboard and the site menu too', function (): void {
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

    expect($drafts->all())->toEqualCanonicalizing([$draft->id => partsUrl($draft), $text->id => EditPage::getUrl(['record' => $text])])
        ->and($updated->all())->toContain(partsUrl($draft), partsUrl($scheduled), EditPage::getUrl(['record' => $text]))
        ->and($publishing->all())->toBe([$scheduled->id => partsUrl($scheduled)])
        ->and($activity[$draft->id])->toBe(partsUrl($draft))
        ->and($activity[$text->id])->toBe(EditPage::getUrl(['record' => $text]))
        ->and($menu[$draft->id])->toBe(partsUrl($draft))
        ->and($menu[$text->id])->toBe(EditPage::getUrl(['record' => $text]));
});

it('opens the form when nobody offers another editor, the person may not use it, the page is in the bin or the window is narrow', function (Closure $given): void {
    $this->actingAsAdmin();
    $page = pageThatOpens(fromParts: true);
    $given($page);

    expect(ResolvePageEditorProviderAction::run($page)['url'])->toBe(EditPage::getUrl(['record' => $page]));
})->with([
    'no package has an editor' => [fn (): Closure => static function (): void {}],
    'the person may not use it' => [fn (): Closure => static fn () => wordsEditorForPages(offered: false)],
    'the page is in the bin' => [fn (): Closure => static function (Page $page): void {
        wordsEditorForPages();
        $page->delete();
    }],
    'the window is as narrow as a phone' => [fn (): Closure => static function (): void {
        wordsEditorForPages();
        request()->cookies->set(NarrowScreen::COOKIE, '1');
    }],
]);

it('opens every page where the person chose, for that person only', function (): void {
    wordsEditorForPages();
    $parts = pageThatOpens(fromParts: true);
    $text = pageThatOpens(fromParts: false, content: '<p>Open on Sundays</p>');
    $other = test()->createUserWithRole('super_admin');
    $this->actingAsAdmin();
    $preference = resolve(PageOpeningPreference::class);
    $open = static fn (Page $page): array => array_values(array_unique([
        listedPageUrl($page),
        PageResource::getGlobalSearchResultUrl($page),
        resolve(HeaderNavigationAccessResolver::class)->openUrlFor($page),
    ]));
    $form = static fn (Page $page): string => EditPage::getUrl(['record' => $page]);

    $preference->choose(auth()->user(), PageOpeningChoice::Editor);
    expect($open($parts))->toBe([partsUrl($parts)])
        ->and($open($text))->toBe([partsUrl($text)]);
    // The address of the form itself still opens the form.
    Livewire::test(EditPage::class, ['record' => $text->getRouteKey()])->assertSuccessful()->assertNoRedirect();

    $preference->choose(auth()->user(), PageOpeningChoice::Form);
    expect($open($parts))->toBe([$form($parts)]);

    $preference->choose(auth()->user(), null);
    expect($open($parts))->toBe([partsUrl($parts)])
        ->and($open($text))->toBe([$form($text)]);

    $preference->choose(auth()->user(), PageOpeningChoice::Editor);
    $this->actingAs($other);
    expect($open($text))->toBe([$form($text)]);
});

it('opens the form for somebody who chose the editor where it cannot open', function (Closure $given): void {
    $this->actingAsAdmin();
    $page = pageThatOpens(fromParts: true);
    resolve(PageOpeningPreference::class)->choose(auth()->user(), PageOpeningChoice::Editor);
    $given($page);

    expect(ResolvePageEditorProviderAction::run($page)['url'])->toBe(EditPage::getUrl(['record' => $page]))
        ->and(resolve(ResolvePageEditorProviderAction::class)->urlAfterCreating($page))->toBe(EditPage::getUrl(['record' => $page]));
})->with([
    'the package is gone' => [fn (): Closure => static function (): void {}],
    'the person has no right, or the page no layout' => [fn (): Closure => static fn () => wordsEditorForPages(offered: false)],
]);

it('opens a new page in the form, unless the person chose the editor', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $page = pageThatOpens(fromParts: true);
    $after = static fn (): ?string => resolve(ResolvePageEditorProviderAction::class)->urlAfterCreating($page);

    expect($after())->toBe(EditPage::getUrl(['record' => $page]));

    resolve(PageOpeningPreference::class)->choose(auth()->user(), PageOpeningChoice::Editor);
    expect($after())->toBe(partsUrl($page));
});

it('sends whoever chose the editor there from the list of pages below a page', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $parent = pageThatOpens(fromParts: false);
    $child = pageThatOpens(fromParts: false, attributes: ['parent_id' => $parent->getKey()]);
    $leadsTo = static function () use ($parent, $child): array {
        $list = Livewire::test(ChildrenRelationManager::class, ['ownerRecord' => $parent->refresh(), 'pageClass' => EditPage::class])
            ->assertCanSeeTableRecords([$child])
            ->instance();
        throw_unless($list instanceof ChildrenRelationManager, RuntimeException::class, 'Expected the list of children.');
        $record = $list->getTableRecord((string) $child->getKey());
        throw_unless($record instanceof Page, RuntimeException::class, 'The child is not in the list.');

        return [$list->getTable()->getRecordUrl($record), $list->getTable()->getAction('edit')?->record($record)->getUrl()];
    };
    $form = EditPage::getUrl(['record' => $child]);

    expect($leadsTo())->toBe([$form, $form]);

    resolve(PageOpeningPreference::class)->choose(auth()->user(), PageOpeningChoice::Editor);
    expect($leadsTo())->toBe([partsUrl($child), partsUrl($child)]);
});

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

it('goes on from the create screen to the form, or to the editor for whoever chose it', function (?PageOpeningChoice $choice): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $beside = pageThatOpens(fromParts: true);
    $language = Language::query()->firstOrFail();
    $type = Blueprint::factory()->page()->admin('configurator', DefaultPageConfigurator::getKey())->createOne();
    resolve(PageOpeningPreference::class)->choose(auth()->user(), $choice);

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

    $create->assertRedirect($choice === PageOpeningChoice::Editor ? partsUrl($page) : EditPage::getUrl(['record' => $page]));
})->with(['no choice' => [null], 'the form' => [PageOpeningChoice::Form], 'the editor' => [PageOpeningChoice::Editor]]);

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
        DatabaseSchema::table('pages', static function (TableBlueprint $table): void {
            $table->unsignedBigInteger('workspace_id')->default(0);
        });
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

it('tells the server how wide the window is, in a cookie Laravel can read', function (): void {
    $this->actingAsAdmin();
    wordsEditorForPages();
    $page = pageThatOpens(fromParts: true);

    $this->get(ListPages::getUrl())->assertOk()
        ->assertSee(NarrowScreen::COOKIE . '=', escape: false)
        // A phone drops a cookie without an end when the browser is put away, while the person stays signed in.
        ->assertSee('Max-Age=31536000', escape: false)
        ->assertSee(partsUrl($page), escape: false);
    $this->withUnencryptedCookie(NarrowScreen::COOKIE, '1')->get(ListPages::getUrl())->assertOk()
        ->assertDontSee(partsUrl($page), escape: false);
});
