<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\Bin\BinClock;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Date;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

function pagesInTheBin(): Testable
{
    return Livewire::test(ListPages::class)->filterTable('trashed', false);
}

/** @param  list<string>  $permissions */
function workOnPagesOf(Site $site, array $permissions): User
{
    $actor = User::factory()->createOne();
    $actor->assignedSiteIds = collect([(int) $site->getKey()]);
    $actor->givePermissionTo(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, $permissions));
    // Lets somebody into the panel and nothing more.
    $actor->assignRole(Role::findOrCreate('panel_user', 'web'));

    test()->actingAs($actor);

    return $actor;
}

/** @return array<string, string> the address of each button under the message, by its name */
function buttonsOfTheLastMessage(): array
{
    $message = FilamentNotificationSnapshots::pull()->firstOrFail(fn (Notification $message): bool => $message->getActions() !== []);

    expect((string) $message->getBody())->toContain('In the bin for 30 days.');

    return collect($message->getActions())->whereInstanceOf(Action::class)
        ->mapWithKeys(static fn (Action $action): array => [(string) $action->getName() => (string) $action->getUrl()])->all();
}

function binPageAt(Site $site, Language $language, string $slug, ?Page $parent = null): Page
{
    $page = $parent instanceof Page ? Page::factory()->parent($parent)->createOne(['site_id' => $site->id, 'name' => $slug]) : Page::factory()->site($site)->createOne(['name' => $slug]);
    Translation::factory()->createOne(['translatable_type' => $page->getMorphClass(), 'translatable_id' => $page->id, 'language_id' => $language->id, 'title' => $slug, 'meta' => ['slug' => $slug]]);
    PageUrl::query()->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->id)->forceDelete();
    $above = $parent instanceof Page ? (string) $parent->pageUrls()->value('url') : '';
    PageUrl::factory()->page($page)->site($site)->language($language)->createOne(['url' => $above . '/' . $slug]);

    return $page->refresh();
}

it('says how long a deleted page is kept, and brings it back with Undo', function (Closure $delete): void {
    $page = Page::factory()->withTranslations()->createOne();

    $delete($page);
    $buttons = buttonsOfTheLastMessage();

    expect($page->fresh()->trashed())->toBeTrue()
        ->and(array_keys($buttons))->toBe(['undo', 'show-deleted'])
        ->and($buttons['show-deleted'])->toBe(PageResource::getUrl('index', ['filters' => ['trashed' => ['value' => '0']]]));

    from(PageResource::getUrl())->post($buttons['undo'])->assertRedirect(PageResource::getUrl());

    expect($page->fresh()->trashed())->toBeFalse()
        ->and($page->fresh()->translations)->not->toBeEmpty();
})->with([
    'in the list' => [fn (Page $page) => Livewire::test(ListPages::class)->callAction(TestAction::make('delete')->table($page))],
    'as a selection' => [fn (Page $page) => Livewire::test(ListPages::class)->selectTableRecords([$page->id])->callAction(TestAction::make('delete')->table()->bulk())],
    'in its editor' => [fn (Page $page) => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('delete')],
]);

it('undoes nothing for somebody else, after the right is gone, or a second time', function (): void {
    $site = Site::factory()->createOne();
    $page = Page::factory()->site($site)->createOne();
    $actor = workOnPagesOf($site, ['View:Page', 'Update:Page', 'Publish:Page', 'Delete:Page', 'Restore:Page']);
    Livewire::test(ListPages::class)->callAction(TestAction::make('delete')->table($page));
    $undo = buttonsOfTheLastMessage()['undo'];

    $actor->revokePermissionTo('Restore:Page');
    post($undo)->assertRedirect();
    expect($page->fresh()->trashed())->toBeTrue();

    $actor->givePermissionTo('Restore:Page');
    get($undo)->assertMethodNotAllowed();
    post($undo)->assertRedirect();
    expect($page->fresh()->trashed())->toBeFalse();

    Date::setTestNow(Date::now()->addMinute());
    $page->fresh()->delete();
    post($undo)->assertRedirect();
    expect($page->fresh()->trashed())->toBeTrue();

    $page->fresh()->restore();
    Livewire::test(ListPages::class)->callAction(TestAction::make('delete')->table($page->fresh()));
    $undo = buttonsOfTheLastMessage()['undo'];
    workOnPagesOf($site, ['View:Page', 'Update:Page', 'Publish:Page', 'Restore:Page']);
    post($undo)->assertRedirect();
    expect($page->fresh()->trashed())->toBeTrue();
});

it('has one way to the bin, which says who deleted a page and how many days are left', function (): void {
    Date::setTestNow('2026-01-01 12:00:00');
    BinClock::start();
    Date::setTestNow('2026-05-01 12:00:00');
    $page = Page::factory()->withTranslations()->createOne();
    $page->delete();

    $who = (string) auth()->user()?->getAttribute('name');
    Date::setTestNow('2026-05-11 12:00:00');

    Livewire::test(ListPages::class)
        ->assertActionVisible(TestAction::make('bin')->table())
        ->assertActionHasUrl(TestAction::make('bin')->table(), PageResource::getUrl('index', ['filters' => ['trashed' => ['value' => '0']]]))
        ->assertActionHidden(TestAction::make('leave-bin')->table());

    pagesInTheBin()
        ->assertSee('20 days left')
        ->assertSee('Deleted by ' . $who)
        ->assertSee('Bring back')
        ->assertActionHidden(TestAction::make('bin')->table())
        ->assertActionVisible(TestAction::make('leave-bin')->table());

    pagesInTheBin()
        ->mountAction(TestAction::make('restore')->table($page))
        ->assertMountedActionModalSee(['Bring back “', $page->name]);

    config()->set('capell-admin.bin.days', 0);
    pagesInTheBin()->assertDontSee('days left');
});

it('shows neither the page of another site in the bin nor lets anybody undo it', function (): void {
    $own = Site::factory()->createOne();
    $foreign = Page::factory()->site(Site::factory()->createOne())->createOne();
    $foreign->delete();
    workOnPagesOf($own, ['View:Page', 'Update:Page', 'Publish:Page', 'Restore:Page']);

    pagesInTheBin()->assertCanNotSeeTableRecords([$foreign]);
});

it('does not offer an address that another page in the bin has', function (): void {
    Date::setTestNow('2026-05-01 12:00:00');
    $site = Site::factory()->createOne();
    $language = Language::factory()->english()->createOne();
    $about = binPageAt($site, $language, 'about');
    $second = binPageAt($site, $language, 'about-2');
    $about->delete();
    $second->delete();
    binPageAt($site, $language, 'about');

    pagesInTheBin()
        ->mountAction(TestAction::make('restore')->table($about))
        ->assertMountedActionModalSee('/about-3')
        ->callMountedAction();

    expect($about->refresh()->trashed())->toBeFalse()
        ->and($about->pageUrls()->pluck('url')->all())->toBe(['/about-3']);
});

it('offers another address when a page has taken the old one, and overwrites nothing', function (): void {
    $site = Site::factory()->createOne();
    $language = Language::factory()->english()->createOne();
    $about = binPageAt($site, $language, 'about');
    $team = binPageAt($site, $language, 'team', $about);
    $about->delete();
    $newAbout = binPageAt($site, $language, 'about');
    $second = binPageAt($site, $language, 'about-2');

    pagesInTheBin()
        ->mountAction(TestAction::make('restore')->table($about))
        ->assertMountedActionModalSee('/about-3')
        ->callMountedAction();
    $message = FilamentNotificationSnapshots::pull()->firstOrFail();

    expect((string) $message->getTitle())->toContain('/about-3')
        ->and((string) $message->getBody())->toContain('/about-3')
        ->and($about->refresh()->trashed())->toBeFalse()
        ->and($team->refresh()->trashed())->toBeFalse()
        ->and($about->refresh()->pageUrls()->pluck('url')->all())->toBe(['/about-3'])
        ->and($team->refresh()->pageUrls()->pluck('url')->all())->toBe(['/about-3/team'])
        ->and($about->refresh()->translations()->firstOrFail()->slug)->toBe('about-3')
        ->and($newAbout->refresh()->pageUrls()->pluck('url')->all())->toBe(['/about'])
        ->and($second->refresh()->pageUrls()->pluck('url')->all())->toBe(['/about-2']);
});

it('says before it brings back a page that visitors see it at once, and only then', function (?string $from, ?string $until, bool $isSeen): void {
    Date::setTestNow('2026-05-01 12:00:00');
    $page = Page::factory()->createOne(['visible_from' => $from, 'visible_until' => $until]);
    $page->delete();

    $bin = pagesInTheBin()->mountAction(TestAction::make('restore')->table($page));

    $isSeen ? $bin->assertMountedActionModalSee('Visitors') : $bin->assertMountedActionModalDontSee('Visitors');
})->with([
    'live' => ['2026-01-01 12:00:00', null, true],
    'planned' => ['2026-06-01 12:00:00', null, false],
    'over' => ['2026-01-01 12:00:00', '2026-04-01 12:00:00', false],
]);

it('shows the bin as cards on a phone, so its buttons are in reach, and the list as it was', function (): void {
    expect(pagesInTheBin()->instance()->getTable()->isStackedOnMobile())->toBeTrue()
        ->and(Livewire::test(ListPages::class)->instance()->getTable()->isStackedOnMobile())->toBeFalse();
});

it('keeps Bring back in the card of a deleted page on a phone, and deleting for good in its menu', function (): void {
    $page = Page::factory()->createOne();
    $page->delete();

    $bin = pagesInTheBin()
        ->assertActionVisible(TestAction::make('restore')->table($page))
        ->assertActionVisible(TestAction::make('forceDelete')->table($page))
        ->assertActionHidden(TestAction::make('delete')->table($page));
    $classes = static fn (string $name): string => (string) ($bin->instance()->getTable()->getAction($name)?->getExtraAttributes()['class'] ?? '');

    // A phone hides what has this class.
    expect($classes('edit'))->toContain('capell-row-action-wide')
        ->and($classes('restore'))->not->toContain('capell-row-action-wide');
});
