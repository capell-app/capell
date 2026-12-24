<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\Pages\BulkCancelScheduleAction;
use Capell\Admin\Actions\Pages\BulkMovePagesAction;
use Capell\Admin\Actions\Pages\BulkPublishPagesAction;
use Capell\Admin\Actions\Pages\BulkRevertPagesToDraftAction;
use Capell\Admin\Actions\Pages\CancelScheduledPageUnpublishAction;
use Capell\Admin\Actions\Pages\UnpublishPageAction;
use Capell\Admin\Actions\Publishing\CancelScheduledRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\PublishRecordAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordPublishAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\UnpublishRecordAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Actions\ContentLocks\FindConflictingContentLockAction;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('page');

/*
 * An Author never changes what visitors see. With a review package their change waits in a copy; without one
 * the page opens for reading. These use the roles Capell creates, not hand-picked permissions.
 */

beforeEach(function (): void {
    config(['permission.teams' => true, 'auth.providers.users.model' => Person::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    $this->site = Site::factory()->withTranslations()->createOne();
    $this->author = colleagueOn($this->site, 'Ada Author', RolePreset::Author->roleName());
    $this->editor = colleagueOn($this->site, 'Ed Editor', RolePreset::Editor->roleName());
    $this->parent = pageOn($this->site, ['name' => 'Another section']);
    // Preview is offered once something can draw the page.
    app()->instance(ThemePreviewRendererInterface::class, Mockery::mock(ThemePreviewRendererInterface::class));
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    app()->forgetInstance(PageReviewGuard::HANDLER);
});

function colleagueOn(Site $site, string $name, ?string $role): Person
{
    $person = new Person;
    $person->forceFill(['name' => $name, 'email' => fake()->unique()->safeEmail(), 'password' => 'password'])->save();

    if ($role !== null) {
        $person->assignRoleForSite($site, Role::query()->where('name', $role)->firstOrFail());
    }

    return $person->refresh();
}

/** @param  array<string, mixed>  $attributes */
function pageOn(Site $site, array $attributes = []): Page
{
    return Page::factory()->site($site)->withTranslations(expectPresent($site->siteDomains->first())->language)
        ->createOne(['name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null, ...$attributes])
        ->refresh();
}

function signInColleague(Person $person): void
{
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(test()->site->getKey());
    test()->actingAs($person->refresh());
}

function installReviewPackage(): void
{
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });
}

/** @return array<string, mixed> What visitors get from the page. */
function whatVisitorsSee(Page $page): array
{
    $stored = Page::query()->withTrashed()->whereKey($page->getKey())->firstOrFail();

    return [
        ...collect($stored->getAttributes())->only(['name', 'meta', 'parent_id', 'visible_from', 'visible_until', 'deleted_at', 'layout_id'])->all(),
        'addresses' => PageUrl::query()->where('pageable_id', $page->getKey())->orderBy('id')->pluck('url')->all(),
        'words' => $stored->translations()->orderBy('id')->toBase()->get(['title', 'content', 'meta'])->map(static fn (object $row): array => (array) $row)->all(),
    ];
}

function attemptChange(Closure $change): void
{
    try {
        $change();
    } catch (AuthorizationException) {
        // Refused outright, as a route that skips the screens should be.
    }
}

/** @return array<string, array{array<string, mixed>, Closure(Page, User): mixed}> */
function changesVisitorsWouldNotice(): array
{
    $live = [];
    $scheduled = ['visible_from' => now()->addWeek()];
    $ending = ['visible_until' => now()->addWeek()];
    $only = fn (Page $page) => Page::query()->whereKey($page->getKey())->get();

    return [
        'save a live page' => [$live, fn (Page $page): mixed => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Changed')->call('save')],
        'save a scheduled page' => [$scheduled, fn (Page $page): mixed => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Changed')->call('save')],
        'save the form only' => [$live, fn (Page $page): mixed => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Changed')->call('saveFormOnly')],
        'save and publish' => [$live, fn (Page $page): mixed => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Changed')->call('saveAndPublish')],
        'convert the content' => [$live, fn (Page $page): mixed => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->dispatch('page-type-content-structure-updated', contentStructure: 'html')],
        'move back to draft' => [$live, RevertRecordToDraftAction::run(...)],
        'unpublish' => [$live, UnpublishRecordAction::run(...)],
        'unpublish by the older action' => [$live, UnpublishPageAction::run(...)],
        'schedule an end' => [$live, fn (Page $page, User $actor): mixed => ScheduleRecordUnpublishAction::run($page, $actor, CarbonImmutable::now()->addDay())],
        'cancel an end' => [$ending, CancelScheduledRecordUnpublishAction::run(...)],
        'cancel an end by the older action' => [$ending, CancelScheduledPageUnpublishAction::run(...)],
        'publish a scheduled page now' => [$scheduled, PublishRecordAction::run(...)],
        'reschedule' => [$scheduled, fn (Page $page, User $actor): mixed => ScheduleRecordPublishAction::run($page, $actor, CarbonImmutable::now()->addDay())],
        'cancel a schedule' => [$scheduled, RevertRecordToDraftAction::run(...)],
        'cancel schedules in bulk' => [$ending, fn (Page $page, User $actor): mixed => BulkCancelScheduleAction::run($only($page), $actor)],
        'move back to draft in bulk' => [$live, fn (Page $page, User $actor): mixed => BulkRevertPagesToDraftAction::run($only($page), $actor)],
        'publish in bulk' => [$scheduled, fn (Page $page, User $actor): mixed => BulkPublishPagesAction::run($only($page), $actor)],
        'move in bulk' => [$live, fn (Page $page, User $actor): mixed => BulkMovePagesAction::run($only($page), test()->parent, $actor)],
        'move' => [$live, fn (Page $page): mixed => $page->update(['parent_id' => test()->parent->getKey()])],
        'change the address' => [$live, function (Page $page): void {
            $translation = $page->translations()->firstOrFail();
            $translation->update(['meta' => [...(array) $translation->meta, 'slug' => 'somewhere-else']]);
        }],
        'write the publish date' => [$scheduled, fn (Page $page): mixed => $page->update(['visible_from' => now()->subMinute()])],
        'write the end date' => [$live, fn (Page $page): mixed => $page->update(['visible_until' => now()->subMinute()])],
        'write a draft date' => [$live, fn (Page $page): mixed => $page->update(['visible_from' => PagePublishSentinel::draftValue()])],
        'delete' => [$live, fn (Page $page): mixed => $page->delete()],
    ];
}

it('refuses every way an author could change what visitors see', function (string $change, bool $reviewPackage): void {
    if ($reviewPackage) {
        installReviewPackage();
    }

    [$attributes, $attempt] = changesVisitorsWouldNotice()[$change];
    $page = pageOn($this->site, $attributes);
    $before = whatVisitorsSee($page);
    signInColleague($this->author);

    attemptChange(fn (): mixed => $attempt($page, $this->author));

    expect(whatVisitorsSee($page))->toBe($before);
})->with(array_keys(changesVisitorsWouldNotice()))->with(['nothing to hold changes' => false, 'a review package' => true]);

it('lets an editor make each of those changes', function (string $change): void {
    [$attributes, $attempt] = changesVisitorsWouldNotice()[$change];
    $page = pageOn($this->site, $attributes);
    $before = whatVisitorsSee($page);
    signInColleague($this->editor);

    $attempt($page, $this->editor);

    expect(whatVisitorsSee($page))->not->toBe($before);
})->with([
    'save a live page', 'move back to draft', 'unpublish', 'unpublish by the older action', 'cancel an end', 'cancel a schedule',
    'move', 'change the address', 'write the publish date', 'write the end date', 'delete',
]);

it('opens a live page for reading, with the people to ask, before the author types anything', function (array $attributes): void {
    $page = pageOn($this->site, $attributes);
    colleagueOn(Site::factory()->createOne(), 'Eve Elsewhere', RolePreset::Editor->roleName());
    signInColleague($this->author);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSee('You can read this page but not change it')
        ->assertSee('Ask Ed Editor.')
        ->assertDontSee('Eve Elsewhere')
        ->assertFormFieldDisabled('name')
        ->assertActionHidden('save')
        ->assertActionHidden('saveDraft')
        ->assertActionHidden('sendForReview')
        ->assertActionHidden('schedulePublish')
        ->assertActionHidden('unpublishPage')
        ->assertActionHidden('delete')
        ->assertActionVisible('previewDraftPage')
        ->set('data.name', 'Typed anyway')
        ->call('autosave');

    expect(EditorScratchDraft::query()->count())->toBe(0)
        // Reading a page keeps nobody else out of it.
        ->and(FindConflictingContentLockAction::run($page, $this->editor))->toBeNull();

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertActionHidden('revertToDraft')
        ->assertActionHidden('unpublish');
})->with([
    'live' => [[]],
    'scheduled' => [['visible_from' => now()->addWeek()]],
]);

it('offers no way into the address or the blocks on a page that opens for reading', function (): void {
    $live = pageOn($this->site);
    $draft = pageOn($this->site, ['name' => 'Summer fair', 'visible_from' => PagePublishSentinel::draftValue()]);
    signInColleague($this->author);

    Livewire::test(EditPage::class, ['record' => $draft->getRouteKey()])
        ->assertSeeHtml('page-title-with-slug-edit-slug')
        ->assertSee('Edit with blocks');

    Livewire::test(EditPage::class, ['record' => $live->getRouteKey()])
        ->assertDontSeeHtml('page-title-with-slug-edit-slug')
        ->assertDontSee('Edit with blocks');
});

it('says someone who can publish has to change it when nobody can be named', function (): void {
    $this->editor->delete();
    $page = pageOn($this->site);
    signInColleague($this->author);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSee('only someone who can publish it can change it.')
        ->assertDontSee('Ask ');
});

it('keeps the form open for an author whose changes a review package can hold', function (): void {
    installReviewPackage();
    $page = pageOn($this->site);
    signInColleague($this->author);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSee('You can read this page but not change it')
        ->assertFormFieldEnabled('name')
        ->assertActionVisible('saveDraft');
});

it('leaves a live page as it was for an editor, an administrator and an author who was given the publish right', function (string $who): void {
    $person = match ($who) {
        'editor' => $this->editor,
        'administrator' => colleagueOn($this->site, 'Ann Admin', RolePreset::Administrator->roleName()),
        default => $this->author,
    };

    if ($who === 'author who may publish') {
        Role::query()->where('name', RolePreset::Author->roleName())->firstOrFail()->givePermissionTo(CapellPermission::PublishPage->name());
    }

    $page = pageOn($this->site);
    signInColleague($person);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSee('You can read this page but not change it')
        ->assertActionVisible('save')
        ->fillForm(['name' => 'Changed at once'])
        ->callAction('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe('Changed at once');
})->with(['editor', 'administrator', 'author who may publish']);

it('refuses somebody with no role, and an author of another site', function (string $who): void {
    $page = pageOn($this->site);
    $before = whatVisitorsSee($page);
    $person = $who === 'no role'
        ? colleagueOn($this->site, 'Nobody', null)
        : colleagueOn(Site::factory()->createOne(), 'Other Author', RolePreset::Author->roleName());
    signInColleague($person);

    foreach ([
        fn (): mixed => $page->update(['visible_until' => now()->subMinute()]),
        $page->delete(...),
        fn (): mixed => RevertRecordToDraftAction::run($page->fresh(), $person),
        fn (): mixed => UnpublishPageAction::run($page->fresh(), $person),
    ] as $change) {
        attemptChange($change);
        $page->refresh();
    }

    expect(whatVisitorsSee($page))->toBe($before);
})->with(['no role', 'another site']);

it('still lets an author write, save and send a page visitors cannot see', function (array $attributes, PublishVisibilityStateEnum $state): void {
    $page = pageOn($this->site, $attributes);
    signInColleague($this->author);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSee('You can read this page but not change it')
        ->fillForm(['name' => 'Written by Ada'])
        ->callAction('sendForReview')
        ->assertHasNoFormErrors()
        ->assertNotified('Sent for review');

    expect($page->refresh()->name)->toBe('Written by Ada')
        ->and($page->publishVisibilityState())->toBe($state);

    // Putting it on the site is still for somebody who can publish.
    attemptChange(fn (): mixed => $page->update(['visible_from' => now()->subMinute(), 'visible_until' => null]));

    expect($page->refresh()->publishVisibilityState())->toBe($state);
})->with([
    'never published' => [['visible_from' => PagePublishSentinel::draftValue()], PublishVisibilityStateEnum::draft],
    'taken off the site' => [['visible_until' => now()->subHour()], PublishVisibilityStateEnum::expired],
]);

it("goes by the roles held on the page's own site, whichever site is selected", function (): void {
    $elsewhere = Site::factory()->withTranslations()->createOne();
    $page = pageOn($this->site);
    $theirs = pageOn($elsewhere);
    $person = colleagueOn($this->site, 'Bo Both', RolePreset::Editor->roleName());
    $person->assignRoleForSite($elsewhere, Role::query()->where('name', RolePreset::Author->roleName())->firstOrFail());

    foreach ([$this->site, $elsewhere] as $selected) {
        test()->actingAs($person->refresh());
        resolve(PermissionRegistrar::class)->setPermissionsTeamId($selected->getKey());

        expect(PageReviewGuard::requiresReview($person, $page))->toBeFalse()
            ->and(PageReviewGuard::requiresReview($person, $theirs))->toBeTrue()
            ->and(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($selected->getKey());
    }
});

it('refuses new addresses where they are written, when words were saved without telling the page', function (): void {
    $page = pageOn($this->site);
    $address = $page->pageUrls()->value('url');
    $translation = $page->translations()->firstOrFail();
    Translation::withoutEvents(static fn (): bool => $translation->update(['meta' => [...(array) $translation->meta, 'slug' => 'somewhere-else']]));
    signInColleague($this->author);

    expect(static fn (): mixed => SetupPageUrlsAction::run($page->fresh()))->toThrow(AuthorizationException::class)
        ->and($page->pageUrls()->value('url'))->toBe($address);

    signInColleague($this->editor);
    SetupPageUrlsAction::run($page->fresh());
    expect($page->pageUrls()->value('url'))->toContain('somewhere-else');
});

it('gives an author back the words they typed after sending, once somebody has published the page', function (): void {
    $page = pageOn($this->site, ['visible_from' => PagePublishSentinel::draftValue()]);
    signInColleague($this->author);
    $title = sprintf('data.translations.record-%d.title', $page->translations()->value('id'));
    $tab = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('sendForReview')
        ->set($title, 'Open on Sundays too')->call('autosave');

    signInColleague($this->editor);
    PublishRecordAction::run($page->fresh(), $this->editor);
    $live = whatVisitorsSee($page);

    signInColleague($this->author);
    // A tab left open: what is typed next is kept, then the form shows the page with the words above it.
    $tab->set('data.name', 'Typed while it went live')->call('save')
        ->assertSet('data.name', 'Opening hours')
        ->assertSee(__('capell-admin::scratch_drafts.kept_title'))
        ->assertSee('Typed while it went live');

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSee(__('capell-admin::message.page_opens_for_reading'))
        ->assertSee('Typed while it went live')
        ->assertSee('Open on Sundays too')
        ->assertSee('Ed Editor')
        ->assertSet('data.name', 'Opening hours');

    // Looking at the page again does not replace the words with it.
    $reopened->call('autosave');
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSee('Typed while it went live');

    signInColleague($this->editor);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertDontSee('Typed while it went live');

    signInColleague($this->author);
    $reopened->callAction('deleteKeptWords')->assertDontSee('Typed while it went live');
    expect(EditorScratchDraft::query()->count())->toBe(0)
        ->and(whatVisitorsSee($page))->toBe($live);
});

it('shows no kept words when everything the author typed is on the page', function (): void {
    $page = pageOn($this->site, ['visible_from' => PagePublishSentinel::draftValue()]);
    signInColleague($this->author);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'New hours')->call('autosave')->callAction('sendForReview');

    signInColleague($this->editor);
    PublishRecordAction::run($page->fresh(), $this->editor);

    signInColleague($this->author);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSee(__('capell-admin::message.page_opens_for_reading'))
        ->assertDontSee(__('capell-admin::scratch_drafts.kept_title'));
});
