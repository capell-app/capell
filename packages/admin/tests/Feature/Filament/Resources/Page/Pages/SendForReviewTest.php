<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\Publishing\FindPagePublishersAction;
use Capell\Admin\Actions\Publishing\PublishRecordAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordPublishAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\SendPageForReviewAction;
use Capell\Admin\Actions\Publishing\UnpublishRecordAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Data\Dashboard\DashboardApprovalItemData;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardApprovalsTable;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Actions\Notifications\StoreNotificationDataAsJsonAction;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Fixtures\Models\UserWithoutNotifications;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    config(['permission.teams' => true, 'auth.providers.users.model' => Person::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    Schema::create('notifications', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('type');
        $table->morphs('notifiable');
        $table->text('data');
        $table->timestamp('read_at')->nullable();
        $table->timestamps();
    });
    // What Capell does after migrations: PostgreSQL can read inside the data only as JSON.
    StoreNotificationDataAsJsonAction::run();

    $this->site = Site::factory()->withTranslations()->createOne();
    $this->author = reviewPerson('Ada Author', $this->site, RolePreset::Author);
    $this->editor = reviewPerson('Ed Editor', $this->site, RolePreset::Editor);
    $this->page = Page::factory()->site($this->site)->withTranslations($this->site->siteDomains->first()->language)
        ->createOne(['name' => 'Summer fair', 'visible_from' => PagePublishSentinel::draftValue()]);
    workAs($this->author);
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

function reviewPerson(string $name, Site $site, RolePreset $preset): Person
{
    $person = new Person;
    $person->forceFill(['name' => $name, 'email' => fake()->unique()->safeEmail(), 'password' => 'password'])->save();
    $person->assignRoleForSite($site, Role::query()->where('name', $preset->roleName())->firstOrFail());

    return $person->refresh();
}

function workAs(Person $person): void
{
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(test()->site->getKey());
    test()->actingAs($person->refresh());
}

/** @return list<DashboardApprovalItemData> */
function waitingFor(Person $person): array
{
    return resolve(DashboardApprovalsDataProvider::class)->build($person->refresh(), null, 5)->items;
}

it('gives an author one main button, which saves the page and hands it to the people who can publish it', function (): void {
    $elsewhere = reviewPerson('Eve Elsewhere', Site::factory()->createOne(), RolePreset::Editor);

    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->assertActionVisible('sendForReview')
        ->assertActionHasLabel('sendForReview', 'Send for review')
        ->assertActionHasColor('sendForReview', 'primary')
        ->assertActionHasColor('saveDraft', 'gray')
        ->assertActionHidden('save')
        ->assertActionHidden('schedulePublish')
        ->fillForm(['name' => 'Summer fair 2027'])
        ->callAction('sendForReview')
        ->assertHasNoFormErrors()
        ->assertNotified('Sent for review');

    expect($this->page->refresh()->name)->toBe('Summer fair 2027')
        ->and($this->page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);

    [$waiting] = waitingFor($this->editor);
    expect($waiting->title)->toBe('Summer fair 2027')
        ->and($waiting->submitter)->toBe('Ada Author')
        ->and($waiting->submittedAt)->not->toBeNull()
        ->and($waiting->reviewUrl)->toContain('/' . $this->page->getRouteKey() . '/edit')
        ->and(waitingFor($elsewhere))->toBe([])
        ->and(waitingFor($this->author))->toBe([]);

    expect(DB::table('notifications')->pluck('notifiable_id')->map(intval(...))->all())->toBe([$this->editor->getKey()])
        ->and(DB::table('notifications')->value('data'))->toContain('Summer fair 2027')->toContain('Ada Author');

    workAs($this->editor);
    Livewire::test(DashboardApprovalsTable::class)->assertSee('Summer fair 2027')->assertSee('Ada Author');
    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $this->page->getKey()])
        ->assertSee('Waiting for review.');
});

/** A package's own button for the same thing. It gives up when the buttons ask each other for ever, so the test ends. */
function addReviewButtonOfAPackage(bool $isShown): void
{
    app()->instance('tests.review-button', new class($isShown) implements ResourceHeaderActionExtender
    {
        private int $timesAsked = 0;

        public function __construct(private readonly bool $isShown) {}

        public function supports(string $pageClass): bool
        {
            return is_a($pageClass, EditPage::class, true);
        }

        /** @return list<Action> */
        public function actions(): array
        {
            return [Action::make('submitPageForReview')->visible(function (): bool {
                throw_if(++$this->timesAsked > 500, RuntimeException::class, 'The buttons ask each other for ever.');

                return $this->isShown;
            })];
        }
    });
    app()->tag(['tests.review-button'], ResourceHeaderActionExtender::TAG);
}

it('finishes the editor when an author sends a page, whatever review button a package adds', function (?bool $packageButtonIsShown): void {
    $packageButtonIsShown === null || addReviewButtonOfAPackage(isShown: false);
    $editor = Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->callAction('sendForReview')
        ->assertNotified('Sent for review')
        ->assertActionVisible('sendForReview')
        ->assertActionDisabled('sendForReview');

    if ($packageButtonIsShown === true) {
        addReviewButtonOfAPackage(isShown: true);
        $editor = Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()]);
        $editor->assertActionVisible('submitPageForReview')->assertActionHidden('sendForReview');
    }

    $editor->assertOk();
})->with(['no package' => null, 'a hidden button' => false, 'a button that is shown' => true]);

it('opens a page that waits for review', function (RolePreset $role, ?bool $packageButtonIsShown): void {
    $packageButtonIsShown === null || addReviewButtonOfAPackage($packageButtonIsShown);
    SendPageForReviewAction::run($this->page, $this->author);
    workAs(reviewPerson('Olive Opener', $this->site, $role));

    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->assertOk()
        ->{$role === RolePreset::Author && $packageButtonIsShown !== true ? 'assertActionVisible' : 'assertActionHidden'}('sendForReview');
})->with([RolePreset::Author, RolePreset::Editor, RolePreset::Administrator])->with(['no package' => null, 'a hidden button' => false, 'a button that is shown' => true]);

it('says a sent page is waiting for review instead of offering to send it again, and tells people once', function (): void {
    $editor = Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])->callAction('sendForReview');

    foreach ([$editor, Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])] as $waiting) {
        $waiting->assertActionHasLabel('sendForReview', 'Waiting for review')
            ->assertActionDisabled('sendForReview')
            ->assertActionHasColor('sendForReview', 'gray')
            ->assertActionHasColor('saveDraft', 'primary');
    }

    expect(SendPageForReviewAction::run($this->page->refresh(), $this->author)->wasAlreadyWaiting)->toBeTrue()
        ->and(DB::table('notifications')->count())->toBe(1);
});

it('sends a page for review without telling anybody when the application has nowhere to put notifications', function (Closure $prepare, bool $isFault = false): void {
    Exceptions::fake();
    $prepare();
    expect(FindPagePublishersAction::run($this->page)->modelKeys())->toBe([$this->editor->getKey()]);

    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->callAction('sendForReview')
        ->assertHasNoFormErrors()
        ->assertNotified(Notification::make('page-sent-for-review')->success()
            ->title(__('capell-admin::message.page_sent_for_review'))
            ->body(__('capell-admin::message.page_sent_for_review_nobody_told')));

    expect(waitingFor($this->editor))->toHaveCount(1);
    // Only a table that looked right and still refused the message is worth a line in the log.
    Exceptions::assertReportedCount($isFault ? 1 : 0);
})->with([
    'no table' => [fn () => Schema::drop('notifications')],
    "the application's own table" => [function (): void {
        Schema::drop('notifications');
        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->string('message');
        });
    }],
    'people without notifications' => [function (): void {
        config(['auth.providers.users.model' => UserWithoutNotifications::class]);
        UserWithoutNotifications::query()->whereKey(test()->editor->getKey())->firstOrFail()
            ->assignRoleForSite(test()->site, Role::query()->where('name', RolePreset::Editor->roleName())->firstOrFail());
    }],
    'a table that refuses the message' => [fn () => Schema::table('notifications', fn (Blueprint $table) => $table->dropColumn('type')), true],
]);

it('takes a page off the waiting list once it is published or scheduled, and lets it be sent again later', function (bool $scheduled): void {
    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])->callAction('sendForReview');

    workAs($this->editor);
    $result = $scheduled
        ? ScheduleRecordPublishAction::run($this->page->refresh(), $this->editor, CarbonImmutable::now()->addWeek())
        : PublishRecordAction::run($this->page->refresh(), $this->editor);
    expect($result->changed())->toBeTrue()->and(waitingFor($this->editor))->toBe([]);

    RevertRecordToDraftAction::run($this->page->refresh(), $this->editor);
    expect(waitingFor($this->editor))->toBe([]);

    workAs($this->author);
    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->callAction('sendForReview')
        ->assertNotified('Sent for review');
    expect(waitingFor($this->editor))->toHaveCount(1);
})->with(['published' => [false], 'scheduled' => [true]]);

it('shows an editor Publish, not Send for review', function (): void {
    workAs($this->editor);

    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->assertActionHidden('sendForReview')
        ->assertActionVisible('save')
        ->assertActionVisible('schedulePublish');
});

it('offers an author no publishing controls in the panel, and the server refuses them too', function (): void {
    $panel = Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $this->page->getKey()])
        ->assertDontSee('Set date');
    foreach (['publishNow', 'schedulePublish', 'scheduleUnpublish', 'setExpiry', 'unpublish'] as $action) {
        $panel->assertActionHidden($action);
    }

    $refused = [
        PublishRecordAction::run($this->page->refresh(), $this->author->fresh()),
        ScheduleRecordPublishAction::run($this->page->refresh(), $this->author->fresh(), CarbonImmutable::now()->addWeek()),
    ];
    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])->call('saveAndPublish');

    expect($this->page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);

    workAs($this->editor);
    $this->page->forceFill(['visible_from' => now()->subDay()])->save();
    workAs($this->author);
    $refused[] = UnpublishRecordAction::run($this->page->refresh(), $this->author->fresh());
    $refused[] = ScheduleRecordUnpublishAction::run($this->page->refresh(), $this->author->fresh(), CarbonImmutable::now()->addWeek());

    foreach ($refused as $result) {
        expect($result->changed())->toBeFalse();
    }

    expect($this->page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and($this->page->visible_until)->toBeNull();
});

it('says so when the publish panel could not make a change', function (): void {
    workAs($this->editor);
    app()->instance(AuthorizesPublicationTransition::class, new class implements AuthorizesPublicationTransition
    {
        public function allows(PublicationTransitionRequestData $request): bool
        {
            return false;
        }
    });

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $this->page->getKey()])
        ->callAction('publishNow')
        ->assertNotified(__('capell-admin::message.publication_change_refused'));
});

it('finds everybody who may publish the page on its site and nobody else', function (): void {
    $administrator = reviewPerson('Al Administrator', $this->site, RolePreset::Administrator);
    $owner = new Person;
    $owner->forceFill(['name' => 'Olive Owner', 'email' => 'olive@example.test', 'password' => 'password'])->save();
    PermissionTeamContext::run(null, fn (): mixed => $owner->assignRole(Role::findOrCreate('super_admin', 'web')));
    reviewPerson('Eve Elsewhere', Site::factory()->createOne(), RolePreset::Administrator);
    test()->createUser(['name' => 'A customer']);

    expect(FindPagePublishersAction::run($this->page)->modelKeys())
        ->toEqualCanonicalizing([$this->editor->getKey(), $administrator->getKey(), $owner->getKey()]);
});

it('finds the people who may publish in an embedded install, where the roles belong to Capell', function (): void {
    config(['capell.install.mode' => 'embedded', 'auth.providers.users.model' => User::class]);
    $access = resolve(UserAccess::class);
    [$editor, $author, $elsewhere] = User::factory()->count(3)->create()->all();
    $access->assignOnSite($editor, $this->site, RoleTemplate::Editor->value);
    $access->assignOnSite($author, $this->site, RoleTemplate::Author->value);
    $access->assignOnSite($elsewhere, Site::factory()->createOne(), RoleTemplate::Editor->value);

    expect(FindPagePublishersAction::run($this->page)->modelKeys())->toBe([$editor->getKey()]);
});
