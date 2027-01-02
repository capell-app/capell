<?php

declare(strict_types=1);
use Capell\Admin\Actions\CanRestorePageCascadeAction;
use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Admin\Actions\RestorePageCascadeAction;
use Capell\Admin\Filament\Actions\RestorePageAction;
use Capell\Admin\Filament\Actions\RestoreRecordAction;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Policies\GlobalResourcePolicy;
use Capell\Admin\Policies\PagePolicy;
use Capell\Admin\Support\Notifications\DeletedRecordsMessage;
use Capell\Admin\Tests\Fixtures\EditFlatPage;
use Capell\Admin\Tests\Fixtures\Models\FlatPage;
use Capell\Core\Actions\CollectPageRestoreCascadeIdsAction;
use Capell\Core\Actions\DeleteSiteAction;
use Capell\Core\Actions\RestoreSiteAction;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Creator\BlueprintCreator;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\Action;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)
    ->group('page', 'media');

function deletedIn(string $list): Testable
{
    return Livewire::test($list)->filterTable('trashed', false);
}

/** @return class-string */
function listOf(Model $record): string
{
    return match (true) {
        $record instanceof Page => ListPages::class,
        $record instanceof Layout => ListLayouts::class,
        $record instanceof Site => ListSites::class,
        default => ListMedia::class,
    };
}

function restoreInList(Model $record): Testable
{
    return deletedIn(listOf($record))->callAction(TestAction::make('restore')->table($record));
}

/** @param  list<string>  $permissions */
function actOnSite(Site $site, array $permissions): User
{
    $actor = User::factory()->create();
    $actor->assignedSiteIds = collect([(int) $site->getKey()]);
    $actor->givePermissionTo(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, $permissions));

    test()->actingAs($actor);

    return $actor;
}

function deletedOn(Site $site, string $kind): Page|CapellMedia|Layout
{
    $record = match ($kind) {
        'page' => Page::factory()->site($site)->createOne(),
        'media' => CapellMedia::factory()->model(Page::factory()->site($site)->createOne())->createOne(),
        default => Layout::factory()->createOne(['site_id' => $site->id]),
    };
    $record->delete();

    return $record;
}

beforeEach(function (): void {
    test()->actingAsAdmin();

    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
});

it('opens the deleted pages from an old bookmark', function (): void {
    $panel = Filament::getCurrentOrDefaultPanel() ?? throw new LogicException('The admin panel is missing.');
    $address = $panel->getUrl() . '/recently-deleted';
    $deleted = PageResource::getUrl('index', ['filters' => ['trashed' => ['value' => '0']]]);

    test()->get($address)->assertRedirect($deleted);
    test()->get($deleted)->assertOk();

    auth()->logout();
    test()->get($address)->assertRedirect($panel->getLoginUrl());
});

it('restores a deleted record from its row, with everything it had', function (string $kind): void {
    $site = Site::factory()->createOne();
    $containers = [['key' => 'main', 'name' => 'Main', 'widgets' => []]];
    $record = $kind === 'layout' ? Layout::factory()->createOne(['site_id' => $site->id, 'containers' => $containers]) : deletedOn($site, $kind);
    $record->delete();

    restoreInList($record)->assertNotified();

    $restored = $record->fresh();
    expect($restored->trashed())->toBeFalse();
    if ($restored instanceof Layout) {
        expect($restored->containers)->toBe($containers);
    }
})->with(['page', 'media', 'layout']);

it('restores several deleted photos at once', function (): void {
    $site = Site::factory()->createOne();
    $photos = [deletedOn($site, 'media'), deletedOn($site, 'media')];

    deletedIn(ListMedia::class)->selectTableRecords($photos)->callAction(TestAction::make('restore')->table()->bulk());

    expect(CapellMedia::query()->whereKey([$photos[0]->id, $photos[1]->id])->count())->toBe(2);
});

it('does not offer to edit a deleted photo, whose page would not open', function (): void {
    $photo = deletedOn(Site::factory()->createOne(), 'media');

    deletedIn(ListMedia::class)
        ->assertActionHidden(TestAction::make('edit')->table($photo))
        ->assertDontSee(MediaResource::getUrl('edit', ['record' => $photo]), escape: false);
});

it('keeps deleted pages short, so Restore fits on a phone, and does not call their address missing', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $page->delete();

    deletedIn(ListPages::class)
        ->assertCanSeeTableRecords([$page])
        ->assertTableColumnHidden('publish_status')
        ->assertTableColumnHidden('updated_at')
        ->assertTableColumnVisible('deleted_at')
        ->assertDontSee('data-page-summary-health', escape: false);

    Livewire::test(ListPages::class)
        ->assertTableColumnVisible('publish_status')
        ->assertTableColumnVisible('updated_at');
});

it('permanently deletes a deleted record from its row', function (string $kind): void {
    $record = deletedOn(Site::factory()->createOne(), $kind);

    deletedIn(listOf($record))->callAction(TestAction::make('forceDelete')->table($record))->assertNotified();

    expect($record->newQueryWithoutScopes()->whereKey($record->getKey())->exists())->toBeFalse();
})->with(['page', 'media', 'layout']);

it('permanently deletes a protected page that is already deleted, and then its site', function (string $store): void {
    $type = Blueprint::factory()->page()->createOne([$store => ['deletable' => false]]);
    $site = Site::factory()->createOne();
    $page = Page::factory()->site($site)->type($type)->createOne();
    DeleteSiteAction::run($site);

    deletedIn(ListPages::class)->callAction(TestAction::make('forceDelete')->table($page));
    expect(Page::withTrashed()->find($page->getKey()))->toBeNull();

    // Permanently deleting a site asks for its layouts and domains to be gone too; only the page matters here.
    Layout::withTrashed()->where('site_id', $site->id)->get()->each->forceDelete();
    $site->siteDomains()->withTrashed()->get()->each->forceDelete();
    deletedIn(ListSites::class)->selectTableRecords([$site])->callAction(TestAction::make(ForceDeleteBulkAction::class)->table()->bulk());
    expect(Site::withTrashed()->find($site->getKey()))->toBeNull();
})->with(['meta', 'admin']);

it('shows only deleted records of the sites a person works on', function (string $kind, string $subject): void {
    $own = Site::factory()->createOne();
    $record = deletedOn($own, $kind);
    $foreign = deletedOn(Site::factory()->createOne(), $kind);
    actOnSite($own, ['View:' . $subject, 'Restore:' . $subject, 'ForceDelete:' . $subject, 'Update:Page', 'Publish:Page']);

    // The row actions only take a record the list shows, so another site's record is out of reach.
    deletedIn(listOf($record))->assertCanSeeTableRecords([$record])->assertCanNotSeeTableRecords([$foreign])
        ->callAction(TestAction::make('restore')->table($record));

    expect($record->refresh()->trashed())->toBeFalse()
        ->and($foreign->refresh()->trashed())->toBeTrue();
})->with([['page', 'Page'], ['media', 'Media'], ['layout', 'Layout']]);

it('offers restore and permanent delete only to people who may do each', /** @param  list<string>  $abilities */ function (string $kind, string $subject, array $abilities): void {
    $site = Site::factory()->createOne();
    $record = deletedOn($site, $kind);
    actOnSite($site, ['View:' . $subject, 'Update:Page', 'Publish:Page', ...array_values(array_map(static fn (string $ability): string => $ability . ':' . $subject, $abilities))]);

    $list = deletedIn(listOf($record))->assertCanSeeTableRecords([$record]);

    foreach (['restore' => 'Restore', 'forceDelete' => 'ForceDelete'] as $action => $ability) {
        in_array($ability, $abilities, true)
            ? $list->assertActionVisible(TestAction::make($action)->table($record))
            : $list->assertActionHidden(TestAction::make($action)->table($record));
    }
})->with([['page', 'Page'], ['media', 'Media'], ['layout', 'Layout']])->with(['neither' => [[]], 'restore' => [['Restore']], 'both' => [['Restore', 'ForceDelete']]]);

it('lets each default role restore exactly what it could before', function (RoleTemplate $role, bool $pages): void {
    $site = Site::factory()->createOne();
    $page = deletedOn($site, 'page');
    $photo = deletedOn($site, 'media');
    actOnSite($site, resolve(RoleTemplatePermissions::class)->permissionsFor($role));

    $list = deletedIn(ListPages::class);
    $pages ? $list->assertActionVisible(TestAction::make('restore')->table($page)) : $list->assertActionHidden(TestAction::make('restore')->table($page));
    $list->assertActionHidden(TestAction::make('forceDelete')->table($page));
    deletedIn(ListMedia::class)
        ->assertActionHidden(TestAction::make('restore')->table($photo))
        ->assertActionHidden(TestAction::make('forceDelete')->table($photo));
})->with([
    'Author' => [RoleTemplate::Author, false],
    'Editor' => [RoleTemplate::Editor, true],
    'Administrator' => [RoleTemplate::Administrator, true],
]);

it('restores nothing when access ends while the question is open', function (string $kind, string $subject): void {
    $site = Site::factory()->createOne();
    $record = deletedOn($site, $kind);
    $actor = actOnSite($site, ['View:' . $subject, 'Restore:' . $subject, 'Update:Page', 'Publish:Page']);
    $list = deletedIn(listOf($record))->mountAction(TestAction::make('restore')->table($record));

    $actor->revokePermissionTo('Restore:' . $subject);
    $list->callMountedAction();

    expect($record->refresh()->trashed())->toBeTrue();
})->with([['page', 'Page'], ['media', 'Media'], ['layout', 'Layout']]);

it('tells the second of two people that nothing was left to restore', function (string $kind): void {
    $record = deletedOn(Site::factory()->createOne(), $kind);
    $action = $record instanceof Page ? RestorePageAction::make() : RestoreRecordAction::make();
    $stale = $record->newQueryWithoutScopes()->whereKey($record->getKey())->firstOrFail();
    $record->restore();

    expect($action->record($stale)->process(null, ['record' => $stale]))->toBeFalse();
})->with(['page', 'media', 'layout']);

it('brings a page beneath back at another address when its own was taken', function (): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->parent($parent)->createOne();
    $language = Language::factory()->english()->createOne();
    PageUrl::factory()->page($child)->site($child->site)->language($language)->createOne(['url' => '/child-collision']);
    $parent->refresh()->delete();
    $replacement = Page::factory()->site($parent->site)->createOne();
    PageUrl::factory()->page($replacement)->site($replacement->site)->language($language)->createOne(['url' => '/child-collision']);

    restoreInList($parent);
    $message = FilamentNotificationSnapshots::pull()->firstOrFail();

    expect($message->getBody())->toContain('/child-collision-2')
        ->and($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->pageUrls()->pluck('url')->all())->toBe(['/child-collision-2'])
        ->and($replacement->fresh()->pageUrls()->pluck('url')->all())->toContain('/child-collision')
        ->and(Page::isBroken())->toBeFalse();
})->group('restore-review');

it('links to the deleted records in the message after a delete', function (string $kind, Closure $delete, string $resource): void {
    $record = match ($kind) {
        'page' => Page::factory()->withTranslations()->createOne(),
        'media' => CapellMedia::factory()->model(Site::factory()->createOne())->createOne(['collection_name' => 'uploads']),
        'layout' => Layout::factory()->createOne(),
        default => Site::factory()->withTranslations()->createOne(),
    };

    $delete($record);
    $message = FilamentNotificationSnapshots::pull()->firstOrFail(fn (Notification $message): bool => $message->getActions() !== []);
    $link = collect($message->getActions())->whereInstanceOf(Action::class)->sole(static fn (Action $action): bool => $action->getName() === 'show-deleted');

    expect($record->fresh()->trashed())->toBeTrue()
        ->and($message->getBody())->toContain($kind === 'page' ? 'In the bin for 30 days.' : 'You can bring it back.')
        ->and($link->getUrl())->toBe($resource::getUrl('index', ['filters' => ['trashed' => ['value' => '0']]]));
})->with([
    'a page, in the list' => ['page', fn (Page $page) => Livewire::test(ListPages::class)->callAction(TestAction::make('delete')->table($page)), PageResource::class],
    'pages, in the list' => ['page', fn (Page $page) => Livewire::test(ListPages::class)->selectTableRecords([$page->id])->callAction(TestAction::make('delete')->table()->bulk()), PageResource::class],
    'a page, in its editor' => ['page', fn (Page $page) => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('delete'), PageResource::class],
    'photos, in the list' => ['media', fn (CapellMedia $photo) => Livewire::test(ListMedia::class)->selectTableRecords([$photo->id])->callAction(TestAction::make('delete-unused-media')->table()->bulk()), MediaResource::class],
    'a layout, in the list' => ['layout', fn (Layout $layout) => Livewire::test(ListLayouts::class)->callAction(TestAction::make('delete')->table($layout)), LayoutResource::class],
    'layouts, in the list' => ['layout', fn (Layout $layout) => Livewire::test(ListLayouts::class)->selectTableRecords([$layout->id])->callAction(TestAction::make('delete')->table()->bulk()), LayoutResource::class],
    'a layout, in its editor' => ['layout', fn (Layout $layout) => Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])->callAction('delete'), LayoutResource::class],
    'a site, in the list' => ['site', fn (Site $site) => Livewire::test(ListSites::class)->callAction(TestAction::make('delete')->table($site)), SiteResource::class],
    'sites, in the list' => ['site', fn (Site $site) => Livewire::test(ListSites::class)->selectTableRecords([$site->id])->callAction(TestAction::make('delete')->table()->bulk()), SiteResource::class],
    'a site, in its editor' => ['site', fn (Site $site) => Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->callAction('delete'), SiteResource::class],
]);

it('finds a deleted system page through the message, and restores it', function (): void {
    resolve(BlueprintCreator::class)->defaultPageType();
    $system = resolve(BlueprintCreator::class)->systemPageType();
    $page = Page::factory()->withTranslations()->type($system)->createOne();

    Livewire::test(ListPages::class)->filterTable('system_pages', true)->callAction(TestAction::make('delete')->table($page));
    $message = FilamentNotificationSnapshots::pull()->firstOrFail(fn (Notification $message): bool => $message->getActions() !== []);
    $link = (string) collect($message->getActions())->whereInstanceOf(Action::class)->sole(static fn (Action $action): bool => $action->getName() === 'show-deleted')->getUrl();
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)->test(ListPages::class)
        ->assertCanSeeTableRecords([$page])
        ->callAction(TestAction::make('restore')->table($page));

    expect($page->fresh()->trashed())->toBeFalse();
    Livewire::test(ListPages::class)->assertCanNotSeeTableRecords([$page]);
});

it('does not delete a page the site needs, on a new or an existing site', function (string $type): void {
    resolve(BlueprintCreator::class)->defaultPageType();
    $blueprint = resolve(BlueprintCreator::class)->{$type}();
    $page = Page::factory()->withTranslations()->type($blueprint)->createOne();

    Livewire::test(ListPages::class)->filterTable('system_pages', true)->callAction(TestAction::make('delete')->table($page))
        ->assertNotified(__('capell-admin::message.page_not_deletable', ['name' => e($page->name)]));
    expect($page->fresh()->trashed())->toBeFalse();
})->with(['notFoundPageType', 'maintenancePageType']);

it('deletes a copy of a page the site needs, and still not the page itself', function (): void {
    resolve(BlueprintCreator::class)->defaultPageType();
    $page = Page::factory()->withTranslations()->type(resolve(BlueprintCreator::class)->notFoundPageType())->createOne();
    $copy = ReplicatePageAction::run($page);

    $list = Livewire::test(ListPages::class)->filterTable('system_pages', true);
    $list->selectTableRecords([$page, $copy])->callAction(TestAction::make('delete')->table()->bulk());
    expect($page->fresh()->trashed())->toBeFalse()->and($copy->refresh()->trashed())->toBeFalse();

    $list->callAction(TestAction::make('delete')->table($page));
    $list->callAction(TestAction::make('delete')->table($copy));
    expect($page->fresh()->trashed())->toBeFalse()->and($copy->refresh()->trashed())->toBeTrue();
});

it('does not delete a second system page that visitors need', function (string $reason): void {
    resolve(BlueprintCreator::class)->defaultPageType();
    $site = Site::factory()->createOne();
    $type = resolve(BlueprintCreator::class)->notFoundPageType();
    $first = Page::factory()->site($site)->type($type)->createOne($reason === 'the first is not published' ? ['visible_from' => now()->addYear()] : []);
    $second = Page::factory()->site($reason === 'another site' ? Site::factory()->createOne() : $site)->type($type)->createOne();
    $first->translations()->create(['language_id' => $site->language_id, 'title' => 'Not found']);
    $second->translations()->create([
        'language_id' => $reason === 'another language' ? Language::factory()->createOne()->id : $site->language_id,
        'title' => 'Not found',
        'meta' => ['slug' => 'second'],
    ]);

    Livewire::test(ListPages::class)->filterTable('system_pages', true)->callAction(TestAction::make('delete')->table($second));

    expect($second->fresh()->trashed())->toBeFalse();
})->with(['another language', 'another site', 'the first is not published']);

it('brings back a page type that was deleted after its page', function (): void {
    resolve(BlueprintCreator::class)->defaultPageType();
    $type = Blueprint::factory()->page()->createOne(['name' => 'Recipe']);
    $page = Page::factory()->withTranslations()->type($type)->createOne();
    $page->delete();

    $type->delete();

    test()->get(PageResource::getUrl('edit', ['record' => $page]))->assertNotFound();
    deletedIn(ListPages::class)
        ->assertCanSeeTableRecords([$page])
        ->assertActionHidden(TestAction::make('edit')->table($page))
        ->mountAction(TestAction::make('restore')->table($page))
        ->assertMountedActionModalSee('The page type "Recipe" was deleted too. It comes back with the page.')
        ->callMountedAction();

    expect($page->fresh()->trashed())->toBeFalse()
        ->and($type->fresh()->trashed())->toBeFalse()
        ->and(FilamentNotificationSnapshots::pull()->firstOrFail()->getBody())->toContain('is back too');
    test()->get(PageResource::getUrl('edit', ['record' => $page]))->assertOk();
});

it('restores neither page nor type for somebody who may not restore page types', function (bool $several): void {
    resolve(BlueprintCreator::class)->defaultPageType();
    $type = Blueprint::factory()->page()->createOne(['name' => 'Recipe']);
    $page = Page::factory()->type($type)->createOne();
    $page->delete();

    $type->delete();
    actOnSite($page->site, ['ViewAny:Page', 'View:Page', 'Update:Page', 'Publish:Page', 'Restore:Page', 'RestoreAny:Page']);

    $several
        ? deletedIn(ListPages::class)->selectTableRecords([$page])->callAction(TestAction::make('restore')->table()->bulk())
        : restoreInList($page);

    expect($page->fresh()->trashed())->toBeTrue()
        ->and($type->fresh()->trashed())->toBeTrue()
        ->and(FilamentNotificationSnapshots::pull()->firstOrFail()->getBody())->toContain('Ask somebody who manages page types');
})->with(['one page' => false, 'several' => true]);

it('keeps a page of a restricted type hidden after the type is deleted', function (): void {
    resolve(BlueprintCreator::class)->defaultPageType();
    $type = Blueprint::factory()->page()->createOne();
    $type->syncRoleRestrictions([(int) Role::findOrCreate('chefs', 'web')->getKey()]);

    $page = Page::factory()->type($type)->createOne();
    $page->delete();

    $type->delete();
    actOnSite($page->site, ['ViewAny:Page', 'View:Page', 'Update:Page', 'Publish:Page', 'Restore:Page']);

    deletedIn(ListPages::class)->assertCanNotSeeTableRecords([$page]);
    expect(Gate::allows('restore', $page->fresh()))->toBeFalse();
});

it('names a deleted page type only to somebody who may see its pages', function (bool $mayRestoreTypes): void {
    resolve(BlueprintCreator::class)->defaultPageType();
    $type = Blueprint::factory()->page()->createOne(['name' => 'Secret recipe']);
    $type->syncRoleRestrictions([(int) Role::findOrCreate('chefs', 'web')->getKey()]);

    $parent = Page::factory()->withTranslations()->createOne();
    $child = Page::factory()->site($parent->site)->type($type)->createOne();
    $child->appendToNode($parent)->save();
    $parent->refresh()->delete();
    $type->delete();

    deletedIn(ListPages::class)->mountAction(TestAction::make('restore')->table($parent))->assertMountedActionModalSee('Secret recipe');

    actOnSite($parent->site, ['ViewAny:Page', 'View:Page', 'Update:Page', 'Publish:Page', 'Restore:Page', ...($mayRestoreTypes ? ['Restore:Blueprint'] : [])]);
    deletedIn(ListPages::class)->mountAction(TestAction::make('restore')->table($parent))
        ->assertMountedActionModalDontSee('Secret recipe')
        ->assertMountedActionModalSee(__('capell-admin::message.page_restore_type_unnamed'))
        ->callMountedAction();

    $messages = FilamentNotificationSnapshots::pull();
    expect($parent->fresh()->trashed())->toBeTrue()
        ->and($child->fresh()->trashed())->toBeTrue()
        ->and($type->fresh()->trashed())->toBeTrue()
        ->and($messages)->not->toBeEmpty()
        ->and($messages->map(fn (Notification $message): string => $message->getTitle() . $message->getBody())->implode(' '))->not->toContain('Secret recipe');
})->with(['may restore page types' => true, 'may not' => false]);

it('brings back the page types a restored site needs', function (): void {
    $type = Blueprint::factory()->page()->createOne();
    $site = Site::factory()->withTranslations()->createOne();
    $page = Page::factory()->site($site)->type($type)->createOne();
    DeleteSiteAction::run($site);
    $type->delete();

    expect(RestoreSiteAction::run($site))->toBeTrue()
        ->and($page->fresh()->trashed())->toBeFalse()
        ->and($type->fresh()->trashed())->toBeFalse();
});

it('does not make a restored page type the default again when another one is', function (): void {
    $type = Blueprint::factory()->page()->createOne(['default' => true]);
    $page = Page::factory()->type($type)->createOne();
    $page->delete();

    $type->delete();
    $current = Blueprint::factory()->page()->createOne(['default' => true]);

    restoreInList($page);

    expect($page->fresh()->trashed())->toBeFalse()
        ->and($type->fresh()->default)->toBeFalse()
        ->and($current->fresh()->default)->toBeTrue();
});

it('restores a record that is not a page from its own editor, if its own policy allows', function (bool $allowed): void {
    resolve(BlueprintCreator::class)->defaultPageType();
    $page = Page::factory()->withTranslations()->createOne();
    $page->delete();

    $policy = new class extends GlobalResourcePolicy
    {
        public static bool $allowed = false;

        #[Override]
        protected function holds(Illuminate\Foundation\Auth\User $user, string $affix): bool
        {
            return $affix !== 'restore' || self::$allowed;
        }
    };
    $policy::$allowed = $allowed;
    Gate::policy(FlatPage::class, $policy::class);
    test()->actingAsUser();
    test()->authenticatedUser()->assignedSiteIds = collect([$page->site_id]);

    $editor = Livewire::test(EditFlatPage::class, ['record' => $page->id]);

    if ($allowed) {
        $editor->callAction('restore')->assertNotified();
    } else {
        $editor->assertActionHidden('restore');
        expect(fn (): bool => RestoreRecordAction::restore(FlatPage::withTrashed()->whereKey($page->id)->firstOrFail()))->toThrow(AuthorizationException::class);
    }

    expect($page->fresh()->trashed())->toBe(! $allowed);
})->with(['allowed' => true, 'refused' => false]);

it('promises a way back only when the list can show deleted records', function (bool $promised): void {
    Gate::policy(FlatPage::class, PagePolicy::class);
    $page = Page::factory()->createOne();
    $page->delete();

    $message = DeletedRecordsMessage::afterOne(Notification::make()->title('Deleted'), $promised ? new EditPage : new EditFlatPage, $page);

    expect($message->getActions() !== [])->toBe($promised)
        ->and(str_contains((string) $message->getBody(), 'In the bin'))->toBe($promised);
})->with(['pages' => true, 'a list without the filter' => false]);

it('does not send somebody to deleted records they may not bring back', function (): void {
    $site = Site::factory()->createOne();
    $page = Page::factory()->site($site)->createOne();
    actOnSite($site, ['View:Page', 'Update:Page', 'Publish:Page', 'Delete:Page']);

    Livewire::test(ListPages::class)->callAction(TestAction::make('delete')->table($page));

    $messages = FilamentNotificationSnapshots::pull();
    expect($page->fresh()->trashed())->toBeTrue()
        ->and($messages)->not->toBeEmpty()
        ->and($messages->flatMap(fn (Notification $message): array => $message->getActions())->all())->toBe([]);
});

it('says that nothing is deleted when the deleted records are empty', function (string $list, string $heading): void {
    deletedIn($list)->assertSee($heading)->assertDontSee(__('capell-admin::generic.empty_list_narrowed'))
        ->searchTable('zzz')->assertSee(__('capell-admin::generic.empty_list_narrowed'))->assertDontSee($heading);
})->with([
    [ListPages::class, 'No deleted pages'],
    [ListMedia::class, 'No deleted media'],
    [ListLayouts::class, 'No deleted layouts'],
    [ListSites::class, 'No deleted sites'],
]);

it('refuses the whole restore cascade when a related page is denied', function (string $deniedRelation): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $child->appendToNode($parent)->save();
    $sibling = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $sibling->appendToNode($parent)->save();
    $parent->delete();
    $selected = $deniedRelation === 'child' ? $parent : $child;
    $denied = match ($deniedRelation) {
        'child' => $child,
        'ancestor' => $parent,
        'sibling' => $sibling,
        default => throw new InvalidArgumentException('Unknown denied relation: ' . $deniedRelation),
    };

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$parent->site_id]);
    $actor->givePermissionTo(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, ['View:Page', 'Update:Page', 'Publish:Page']));
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'restore' ? ! $arguments[0]->is($denied) : null);
    expect(Gate::allows('restore', $selected))->toBeTrue();

    $component = restoreInList($selected);

    expect(Page::onlyTrashed()->whereKey([$parent->id, $child->id, $sibling->id])->count())->toBe(3);
    $component->assertNotified(__('capell-admin::outcome.restored.not', ['name' => e($selected->name)]));
})->with(['child', 'ancestor', 'sibling']);

it('restores an authorised cascade without requiring permission for independent trash in the same second', function (): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $child->appendToNode($parent)->save();
    $older = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $older->appendToNode($parent)->save();
    $this->freezeTime();
    $older->delete();
    $parent->delete();

    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, ['View:Page', 'Update:Page', 'Publish:Page']));
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$parent->site_id]);
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'restore' ? ! $arguments[0]->is($older) : null);

    restoreInList($child);
    expect($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeFalse()
        ->and($older->fresh()->trashed())->toBeTrue();
});

it('refuses a restore cascade check for a page that is no longer trashed', function (): void {
    $page = Page::factory()->createOne();
    expect(CanRestorePageCascadeAction::run($page))->toBeFalse()
        ->and($page->fresh()->trashed())->toBeFalse();
});

it('never restores a page of another site with the selected page', function (string $foreignRelation): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->createOne();
    $child->appendToNode($parent)->save();
    $parent->delete();
    expect($child->fresh()->trashed())->toBeFalse();
    $child->delete();
    $selected = $foreignRelation === 'child' ? $parent : $child;
    $foreign = $foreignRelation === 'child' ? $child : $parent;

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$selected->site_id]);
    $actor->givePermissionTo(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, ['View:Page', 'Update:Page', 'Publish:Page']));
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'restore'
        ? $user->assignedSiteIds->contains($arguments[0]->site_id)
        : null);
    expect(Gate::allows('restore', $selected))->toBeTrue()
        ->and(Gate::denies('restore', $foreign))->toBeTrue();

    restoreInList($selected);

    expect($selected->fresh()->trashed())->toBeFalse()
        ->and($foreign->fresh()->trashed())->toBeTrue();
})->with(['child', 'ancestor']);

it('refuses a recorded cascade member becoming trashed during the restore ability checks without restoring any page', function (): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $child->appendToNode($parent)->save();
    $parent->delete();
    // Simulate a recorded member becoming live before the candidate snapshot.
    Page::withTrashed()->whereKey($child->id)->update(['deleted_at' => null]);
    test()->actingAsUser();
    test()->authenticatedUser()->assignedSiteIds = collect([$parent->site_id]);
    $parentChecks = 0;
    $injected = false;
    $transactionLevels = [];
    Gate::before(function (User $user, string $ability, array $arguments) use ($parent, $child, &$parentChecks, &$injected, &$transactionLevels): ?bool {
        if ($ability !== 'restore') {
            return null;
        }

        $transactionLevels[] = $parent->getConnection()->transactionLevel();
        if ($arguments[0]->is($parent) && ++$parentChecks === 2) {
            Page::query()->whereKey($child->id)->update(['deleted_at' => now()]);
            $injected = true;
        }

        return ! $arguments[0]->is($child);
    });

    $initialTransactionLevel = $parent->getConnection()->transactionLevel();
    RestorePageCascadeAction::run($parent);

    expect($injected)->toBeTrue()
        ->and($parent->fresh()->trashed())->toBeTrue()
        ->and($child->fresh()->trashed())->toBeFalse()
        ->and($transactionLevels)->not->toBeEmpty()
        ->and(array_all($transactionLevels, fn (int $level): bool => $level > $initialTransactionLevel))->toBeTrue();
});

it('collects the exact restore cascade across independent ancestor deletion operations', function (): void {
    $ancestor = Page::factory()->createOne();
    $child = Page::factory()->createOne(['site_id' => $ancestor->site_id, 'blueprint_id' => $ancestor->blueprint_id, 'layout_id' => $ancestor->layout_id]);
    $child->appendToNode($ancestor)->save();
    $grandchild = Page::factory()->createOne(['site_id' => $ancestor->site_id, 'blueprint_id' => $ancestor->blueprint_id, 'layout_id' => $ancestor->layout_id]);
    $grandchild->appendToNode($child)->save();
    $sibling = Page::factory()->createOne(['site_id' => $ancestor->site_id, 'blueprint_id' => $ancestor->blueprint_id, 'layout_id' => $ancestor->layout_id]);
    $sibling->appendToNode($ancestor)->save();
    $this->travelTo(today()->setTime(11, 0));
    $child->delete();
    $this->travelTo(now()->setTime(12, 0));
    $ancestor->delete();
    $this->travelBack();
    $child->refresh();

    $collected = CollectPageRestoreCascadeIdsAction::run($child);
    $child->restore();
    $restored = Page::query()->whereKey([$ancestor->id, $child->id, $grandchild->id, $sibling->id])->pluck('id')->all();

    expect($collected)->toContain($ancestor->id, $child->id, $grandchild->id, $sibling->id)
        ->and($restored)->toEqualCanonicalizing([$ancestor->id, $child->id, $grandchild->id, $sibling->id])
        ->and(array_diff($restored, $collected))->toBe([])
        ->and($grandchild->fresh()->trashed())->toBeFalse();
});

it('collects a deep restore cascade in as many queries as a shallow one', function (): void {
    $queriesFor = function (int $levels): int {
        $root = Page::factory()->createOne();
        $selected = $root;
        $ids = [$root->id];
        for ($depth = 0; $depth < $levels; $depth++) {
            $child = Page::factory()->createOne(['site_id' => $root->site_id, 'blueprint_id' => $root->blueprint_id, 'layout_id' => $root->layout_id]);
            $child->appendToNode($selected)->save();
            $selected = $child;
            $ids[] = $child->id;
        }

        $root->refresh()->delete();
        $selected->refresh();
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $collected = CollectPageRestoreCascadeIdsAction::run($selected);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        expect($collected)->toEqualCanonicalizing($ids);

        return count($queries);
    };

    $shallow = $queriesFor(2);

    expect($shallow)->toBeGreaterThan(0)
        ->and($queriesFor(8))->toBe($shallow);
});

it('retries a deadlocked restore after rereading the selected page and propagates other query failures', function (bool $deadlock): void {
    // Migrate a separate in-memory connection independently of the suite's
    // database engine and outer transaction to exercise top-level retries.
    config()->set('database.connections.restore_retry', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]);
    $retry = DB::connection('restore_retry');
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('restore_retry');
    try {
        expect(Artisan::call('migrate', [
            '--database' => 'restore_retry',
            '--path' => $this->resolveMigrationPaths(),
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0);
        $page = Page::factory()->createOne();
        $page->delete();
        $attempts = 0;
        $previous = new PDOException($deadlock ? 'Deadlock found when trying to get lock' : 'Invalid query', $deadlock ? 40001 : 42000);
        $previous->errorInfo = [$deadlock ? '40001' : '42000', $deadlock ? 1213 : 1064, $previous->getMessage()];
        $failure = new QueryException('restore_retry', 'select * from pages for update', [], $previous);
        Gate::before(function (mixed $user, string $ability) use (&$attempts, $failure): ?bool {
            throw_if($ability === 'restore' && ++$attempts === 1, $failure);

            return null;
        });
        test()->actingAsUser();
        $actor = test()->authenticatedUser();
        $actor->assignedSiteIds = collect([$page->site_id]);
        $actor->givePermissionTo(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, ['Restore:Page', 'Update:Page', 'Publish:Page']));
        $retry->enableQueryLog();
        $retry->flushQueryLog();

        if ($deadlock) {
            RestorePageCascadeAction::run($page);
            expect($page->fresh()->trashed())->toBeFalse()
                // One failed root check, then Admin root/plan and Core plan/final checks on the retry.
                ->and($attempts)->toBe(5);
        } else {
            expect(fn (): mixed => RestorePageCascadeAction::run($page))->toThrow($failure);
            expect($page->fresh()->trashed())->toBeTrue()
                ->and($attempts)->toBe(1);
        }

        $grammar = $retry->getQueryGrammar();
        $selectedReads = array_filter($retry->getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'select * from ' . $grammar->wrapTable('pages')) && str_contains($query['query'], $grammar->wrap('pages.id') . ' = ?') && str_contains($query['query'], $grammar->wrap('pages.deleted_at') . ' is not null'));
        expect(count($selectedReads))->toBe($deadlock ? 2 : 1);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('restore_retry');
    }
})->with(['deadlock 1213' => true, 'other query error' => false]);

it('locks the subtree using only primary keys without hydrating descendant models', function (bool $lockForUpdate): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->site($parent->site)->createOne(['blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $child->appendToNode($parent)->save();
    $parent->delete();
    $hydrated = [];
    Page::retrieved(function (Page $page) use (&$hydrated): void {
        $hydrated[] = (int) $page->id;
    });
    DB::enableQueryLog();
    DB::flushQueryLog();
    $ids = DB::transaction(fn (): array => CollectPageRestoreCascadeIdsAction::run($parent, lockForUpdate: $lockForUpdate));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($ids)->toEqualCanonicalizing([$parent->id, $child->id])
        ->and($hydrated)->not->toContain((int) $child->id)
        ->and($queries)->toHaveCount($lockForUpdate ? 3 : 2);
    $grammar = DB::connection()->getQueryGrammar();
    expect($queries[1]['query'])->toStartWith('select ' . $grammar->wrap('id') . ' from ' . $grammar->wrapTable('pages'));
})->with(['locking collection' => true, 'ordinary collection' => false]);

it('eager loads site and blueprint once for restore cascade gates', function (): void {
    $parent = Page::factory()->createOne();
    $children = Page::factory()->site($parent->site)->count(5)->create(['blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    foreach ($children as $child) {
        $child->appendToNode($parent)->save();
    }

    $parent->delete();
    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$parent->site_id]);
    $actor->givePermissionTo(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, ['Restore:Page', 'Update:Page', 'Publish:Page']));

    $loaded = [];
    Gate::before(function (mixed $user, string $ability, array $arguments) use (&$loaded): ?bool {
        if ($ability === 'restore') {
            $loaded[] = $arguments[0]->relationLoaded('blueprint') && $arguments[0]->relationLoaded('site');
            // Explicitly load missing data so query counts expose multiplication
            // while the ordinary policy still decides every ability.
            $arguments[0]->loadMissing(['blueprint.roleRestrictions', 'site']);
        }

        return null;
    });
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(DB::transaction(fn (): bool => CanRestorePageCascadeAction::run($parent, lockForUpdate: true)))->toBeTrue();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    foreach (['blueprints', 'sites'] as $table) {
        $reads = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'from ' . DB::connection()->getQueryGrammar()->wrapTable($table)));
        expect(count($reads))->toBe(1);
    }

    expect($loaded)->toHaveCount(6)->each->toBeTrue();
});

it('restores the whole admin cascade after a stale child deletes following its ancestor', function (): void {
    $this->freezeTime();
    $parent = Page::factory()->createOne();
    $child = Page::factory()->parent($parent)->createOne();
    $grandchild = Page::factory()->parent($child)->createOne();
    $stale = Page::query()->whereKey($child->id)->firstOrFail();
    $parent->refresh()->delete();
    $stale->delete();
    restoreInList($parent);

    expect($child->fresh()->trashed())->toBeFalse()
        ->and($grandchild->fresh()->trashed())->toBeFalse()
        ->and(Page::isBroken())->toBeFalse();
})->group('restore-review');

it('explains before and after a restore which pages stay deleted', function (): void {
    $this->freezeTime();
    $parent = Page::factory()->createOne(['name' => 'Historical parent']);
    $child = Page::factory()->parent($parent)->createOne(['name' => 'Historical child']);
    Page::query()->whereKey([$parent->id, $child->id])->update(['deleted_at' => now()]);

    restoreInList($parent);
    $notification = FilamentNotificationSnapshots::pull()->firstOrFail();

    expect($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe(__('capell-admin::message.page_restore_excluded_descendants', ['pages' => 'Historical child']))
        ->and($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeTrue();
    Page::query()->whereKey($parent->id)->update(['deleted_at' => now()]);
    deletedIn(ListPages::class)
        ->mountAction(TestAction::make('restore')->table($parent))
        ->assertMountedActionModalSee(__('capell-admin::message.page_restore_historical_notice'));
})->group('restore-review');

it('withholds inaccessible historical descendants without disclosing their existence', function (): void {
    $this->freezeTime();
    $parent = Page::factory()->createOne();
    $child = Page::factory()->parent($parent)->createOne(['name' => 'Private foreign child']);
    $foreign = Site::factory()->createOne();
    Page::query()->whereKey([$parent->id, $child->id])->update(['deleted_at' => now()]);
    Page::withTrashed()->whereKey($child->id)->update(['site_id' => $foreign->id]);
    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, ['View:Page', 'Update:Page', 'Publish:Page']));
    test()->authenticatedUser()->assignedSiteIds = collect([$parent->site_id]);
    Gate::before(static fn (mixed $user, string $ability): ?bool => $ability === 'restore' ? true : null);

    restoreInList($parent);
    $notification = FilamentNotificationSnapshots::pull()->firstOrFail();

    expect($notification->getStatus())->toBe('success')
        ->and($notification->getBody())->toBeNull()
        ->and($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeTrue();
})->group('restore-review');

it('keeps the capital of a German noun when a list of deleted records is empty', function (): void {
    app()->setLocale('de');

    deletedIn(ListPages::class)->assertSee('Keine gelöschten Seiten');
});
