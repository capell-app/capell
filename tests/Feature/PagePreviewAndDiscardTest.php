<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ApplyPagePreviewDraftAction;
use Capell\Admin\Actions\Pages\IssuePagePreviewTokenAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\PagePreviewDrafts;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\Themes\LayoutViewRegistry;
use Capell\Frontend\Facades\Frontend;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\ScriptFixture;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('page', 'preview');

beforeEach(function (): void {
    Cache::flush();
    $this->views = new ScriptFixture;
    // A theme that keeps the page's words in a fragment and in a list of its languages, as real ones do.
    $this->views->write('page.blade.php', '<article><x-capell::layout class="page-default" />@cache("words", 3600)<b>{{ ' . Frontend::class . '::page()->translation->title }}</b>@endcache<i>{{ ' . Frontend::class . '::page()->translations->pluck("title")->join(",") }}</i></article>');
    $this->views->write('other.blade.php', '<article class="other-layout"><x-capell::layout class="page-default" /></article>');
    $this->views->write('shell.blade.php', '<!DOCTYPE html><html lang="en"><head><title>Shell</title></head><body>{{ $slot }}</body></html>');
    View::addNamespace('preview-theme', $this->views->root);
    $registry = resolve(LayoutViewRegistry::class);
    $registry->registerMaster('preview-theme::page', 'Page');
    $registry->registerMaster('preview-theme::other', 'Other');
    $registry->registerLayout('preview-theme::shell', 'Shell');

    $language = Language::factory()->createOne(['code' => 'en']);
    $this->site = Site::factory()->language($language)->theme(Theme::factory()->defaultMeta()->createOne())
        ->withTranslations(languages: $language, siteDomainData: ['default' => true, 'domain' => 'preview.test', 'scheme' => 'http', 'path' => null])
        ->createOne();
    $layout = fn (string $master): Layout => Layout::factory()->site($this->site)->createOne(['meta' => ['master_file' => 'preview-theme::' . $master, 'layout_file' => 'preview-theme::shell']]);
    $this->otherLayout = $layout('other');
    $this->page = Page::factory()->site($this->site)->layout($layout('page'))
        ->type(Blueprint::factory()->page()->createOne(['meta' => ['content_structure' => 'html']]))
        ->withTranslations(languages: $language, data: ['title' => 'Live title', 'content' => '<p>Live words.</p>'], slug: '/times')
        ->createOne(['name' => 'Times', 'visible_from' => now()->subDay()]);
    defer()->invoke();
    test()->actingAsAdmin();
    Filament::bootCurrentPanel();
});

afterEach(fn () => $this->views->close());

function editingWith(Page $page, string $title, string $content): Testable
{
    $row = sprintf('data.translations.record-%d', $page->translations()->firstOrFail()->getKey());

    return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set($row . '.title', $title)
        ->set($row . '.content', $content);
}

function previewAddress(Testable $editor): string
{
    $editor->call('previewPage');
    $address = $editor->effects['returns'][0] ?? null;
    throw_unless(is_string($address), RuntimeException::class, 'The editor gave no preview address.');

    return $address;
}

function visitorSees(): string
{
    auth()->logout();
    session()->flush();
    defer()->invoke();

    return (string) test()->get('http://preview.test/times')->assertOk()->getContent();
}

it("previews a person's own changes to a live page while visitors keep seeing the live words", function (bool $storedPages): void {
    config(['capell-frontend.write_html_cache' => $storedPages, 'capell-frontend.public_render_data_cache' => true]);
    $owner = test()->authenticatedUser();
    $url = previewAddress(editingWith($this->page, 'Draft title', '<p>Draft words.</p>'));

    test()->get($url)->assertOk()
        ->assertSee('Draft words.')->assertSee('<b>Draft title</b>', false)->assertSee('<i>Draft title</i>', false)
        ->assertDontSee('Live words.')->assertDontSee('Live title')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    // Twice: once to store the page, once to read it back.
    foreach ([visitorSees(), visitorSees()] as $html) {
        expect($html)->toContain('Live words.', '<b>Live title</b>', '<i>Live title</i>')
            ->not->toContain('Draft');
    }

    // And the preview does not take the visitors' stored words either.
    test()->actingAs($owner)->get($url)->assertOk()->assertSee('<b>Draft title</b>', false)->assertDontSee('Live');

    expect($this->page->translations()->firstOrFail()->title)->toBe('Live title')
        ->and($this->page->refresh()->name)->toBe('Times');
})->with(['without stored pages' => [false], 'with stored pages' => [true]]);

it('previews a layout chosen but not published', function (): void {
    $editor = editingWith($this->page, 'Draft title', '<p>Draft words.</p>')->set('data.layout_id', $this->otherLayout->getKey());

    test()->get(previewAddress($editor))->assertOk()->assertSee('other-layout')->assertSee('Draft words.');
    expect($this->page->refresh()->layout_id)->not->toBe($this->otherLayout->getKey());
});

it("keeps the page's own layout when the one asked for belongs to a site the person may not use", function (): void {
    $foreign = Layout::factory()->site(Site::factory()->createOne())->createOne();
    $layoutId = $this->page->layout_id;
    Role::findOrCreate('page-editor', 'web');
    $person = test()->createUserWithRole('page-editor');
    $person->assignedSiteIds = collect([$this->site->getKey()]);

    test()->actingAs($person);

    foreach ([[$foreign->getKey(), $layoutId], [$this->otherLayout->getKey(), $this->otherLayout->getKey()]] as [$asked, $shown]) {
        PagePreviewDrafts::keep($this->page, $person, ['name' => 'Draft name', 'layout_id' => $asked], []);
        $page = $this->page->fresh();
        ApplyPagePreviewDraftAction::run($page, $person);

        expect($page->name)->toBe('Draft name')->and($page->layout_id)->toBe($shown)->and($page->layout->getKey())->toBe($shown);
    }
});

it("opens a preview only for somebody who may edit the page, and never shows them another person's changes", function (): void {
    $url = previewAddress(editingWith($this->page, 'Draft title', '<p>Draft words.</p>'));

    test()->actingAs(test()->createUserWithRole('super_admin'))->get($url)->assertOk()
        ->assertSee('Live words.')->assertDontSee('Draft words.');

    Role::findOrCreate('page-viewer', 'web');
    $viewer = test()->createUserWithRole('page-viewer');
    $viewer->assignedSiteIds = collect([$this->site->getKey()]);
    $viewer->givePermissionTo(Permission::findOrCreate('ViewAny:Page', 'web'), Permission::findOrCreate('View:Page', 'web'));

    session()->flush();
    test()->actingAs($viewer)->get($url)->assertForbidden()->assertDontSee('Draft words.');
    test()->get(IssuePagePreviewTokenAction::run($this->page))->assertForbidden();

    auth()->logout();
    session()->flush();
    test()->get($url)->assertRedirect();
});

it('says whether the words are live, and leaves an untouched page alone when it is previewed', function (): void {
    $editor = Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->assertActionVisible('previewDraftPage')
        ->assertActionHidden('discardMyChanges')
        ->assertSeeHtml('data-page-editor-saved-status')
        ->assertSee('Published');
    previewAddress($editor);

    $editor->assertSet('autosavedAt', null);

    editingWith($this->page, 'Draft title', '<p>Draft words.</p>')->call('autosave')
        ->assertSee('Draft saved, not live')
        ->callAction('save')
        ->assertNotified('Published');

    $this->page->forceFill(['visible_from' => PublishSentinel::draftValue()])->save();
    editingWith($this->page, 'Next title', '<p>Next words.</p>')->callAction('saveDraft')->assertNotified('Draft saved, not live');
});

it('brings the live words back when a person discards their changes, after asking', function (): void {
    $editor = editingWith($this->page, 'Draft title', '<p>Draft words.</p>')->call('autosave');
    $preview = previewAddress($editor);

    $editor->assertActionVisible('discardMyChanges')
        ->mountAction('discardMyChanges')
        ->assertMountedActionModalSee('the words visitors see now come back');
    expect(EditorScratchDraft::query()->count())->toBe(2);

    $editor->callMountedAction()->assertNotified('Your changes were discarded.')->assertRedirect();

    expect(EditorScratchDraft::query()->count())->toBe(0);
    $row = sprintf('data.translations.record-%d', $this->page->translations()->firstOrFail()->getKey());
    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->assertSet($row . '.title', 'Live title')
        ->assertActionHidden('discardMyChanges');

    // A preview left open in another tab goes back to the live words too.
    test()->get($preview)->assertOk()->assertSee('Live words.')->assertDontSee('Draft');
});

it('keeps no preview once the changes are published', function (): void {
    $editor = editingWith($this->page, 'New title', '<p>New words.</p>');
    previewAddress($editor);

    $editor->callAction('save')->assertHasNoFormErrors();

    expect(EditorScratchDraft::query()->count())->toBe(0);
});
