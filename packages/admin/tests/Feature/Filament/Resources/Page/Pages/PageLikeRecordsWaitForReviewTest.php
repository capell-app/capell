<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\Pages\IssuePagePreviewTokenAction;
use Capell\Admin\Actions\Publishing\FindPagePublishersAction;
use Capell\Admin\Actions\Publishing\SendPageForReviewAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Activity\ActivityPageAccess;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Support\Publishing\PagesWaitingForReview;
use Capell\Admin\Tests\Fixtures\Models\ReviewableStory;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser as Person;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Themes\PreviewsPageLikeRecords;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Data\PageVariationData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('page');

/*
 * A package's own page-like record is sent for review, listed and previewed by the same code as a page.
 */

beforeEach(function (): void {
    config(['permission.teams' => true, 'auth.providers.users.model' => Person::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    Schema::create('reviewable_stories', function (TableBlueprint $table): void {
        $table->id();
        $table->uuid('uuid');
        $table->string('name');
        $table->json('meta')->nullable();
        foreach (['site_id', 'blueprint_id', 'layout_id'] as $column) {
            $table->unsignedBigInteger($column)->nullable();
        }

        $table->visibleDates();
        $table->softDeletes();
        $table->timestamps();
    });
    $this->morphMap = Relation::morphMap();
    Relation::morphMap(['reviewable_story' => ReviewableStory::class]);
    CapellCore::registerPageVariation(new PageVariationData(name: 'story', model: ReviewableStory::class, resourceName: 'page'));
    Gate::policy(ReviewableStory::class, new class
    {
        public function viewAny(User $user): bool
        {
            return true;
        }

        public function update(User $user, ReviewableStory $story): bool
        {
            return true;
        }

        public function publish(User $user, ReviewableStory $story): bool
        {
            return $user->checkPermissionTo(CapellPermission::PublishPage->name());
        }
    }::class);

    $this->site = Site::factory()->withTranslations()->createOne();
    [$this->author, $this->editor] = array_map(function (RolePreset $preset): Person {
        $person = new Person;
        $person->forceFill(['name' => $preset->name, 'email' => fake()->unique()->safeEmail(), 'password' => 'password'])->save();
        $person->assignRoleForSite($this->site, Role::query()->where('name', $preset->roleName())->firstOrFail());

        return $person->refresh();
    }, [RolePreset::Author, RolePreset::Editor]);

    $this->story = new ReviewableStory;
    $this->story->forceFill([
        'uuid' => (string) str()->uuid(),
        'name' => 'The village shop',
        'site_id' => $this->site->getKey(),
        'blueprint_id' => Blueprint::factory()->page()->createOne()->getKey(),
        'visible_from' => PagePublishSentinel::draftValue(),
    ])->save();
    signInStoryPerson($this->author);
});

afterEach(function (): void {
    // The map is static, so a story left in it would reach later tests in the same process.
    Relation::morphMap($this->morphMap, merge: false);
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

function signInStoryPerson(Person $person): void
{
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(test()->site->getKey());
    test()->actingAs($person->refresh());
}

it('puts a page-like record an author sends on the list of the people who can publish it', function (): void {
    expect(ReviewableRecords::models())->toBe([Page::class, ReviewableStory::class])
        ->and(FindPagePublishersAction::run($this->story)->modelKeys())->toBe([$this->editor->getKey()])
        ->and(SendPageForReviewAction::run($this->story, $this->author)->wasAlreadyWaiting)->toBeFalse()
        ->and(SendPageForReviewAction::run($this->story, $this->author)->wasAlreadyWaiting)->toBeTrue()
        ->and(PagesWaitingForReview::includes($this->story))->toBeTrue();

    $waiting = resolve(DashboardApprovalsDataProvider::class);
    signInStoryPerson($this->editor);
    $items = $waiting->build($this->editor, null, 5)->items;

    expect($items)->toHaveCount(1)
        ->and($items[0]->title)->toBe('The village shop')
        ->and($items[0]->submitter)->toBe('Author')
        ->and($items[0]->recordType)->toBe(ReviewableStory::class)
        ->and($waiting->build($this->author->refresh(), null, 5)->items)->toBe([]);

    $this->story->forceFill(['visible_from' => now()->subMinute()])->save();

    expect($waiting->build($this->editor->refresh(), null, 5)->items)->toBe([]);
});

it('has nothing to send where anybody who may edit the record may publish it', function (): void {
    Gate::policy(ReviewableStory::class, new class
    {
        public function update(User $user, ReviewableStory $story): bool
        {
            return true;
        }
    }::class);

    expect(ReviewableRecords::models())->toBe([Page::class])
        ->and(ReviewableRecords::includes($this->story))->toBeFalse();
});

it('previews a page-like record for the people who can edit it, and nobody else', function (): void {
    app()->instance(ThemePreviewRendererInterface::class, new class implements PreviewsPageLikeRecords, ThemePreviewRendererInterface
    {
        public function render(Theme $theme, Site $site, Page $page, ?Language $language = null, ?SiteDomain $siteDomain = null): Response
        {
            return new Response('A page');
        }

        public function renderRecord(Theme $theme, Site $site, Model&Pageable $record, ?Language $language = null, ?SiteDomain $siteDomain = null): Response
        {
            return new Response('Preview of ' . $record->name);
        }
    });
    $address = IssuePagePreviewTokenAction::run($this->story);

    test()->get($address)->assertOk()->assertSee('Preview of The village shop')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    test()->get(str_replace('signature=', 'signature=0', $address))->assertForbidden();

    $stranger = new Person;
    $stranger->forceFill(['name' => 'Stranger', 'email' => 'stranger@example.test', 'password' => 'password'])->save();
    $stranger->assignRoleForSite(Site::factory()->createOne(), Role::query()->where('name', RolePreset::Editor->roleName())->firstOrFail());
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    session()->flush();
    test()->actingAs($stranger->refresh())->get($address)->assertForbidden();

    auth()->logout();
    test()->get($address)->assertRedirect();
});

it('holds a changed copy of a page only, so a live page-like record opens for reading and one taken off the site is edited', function (): void {
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });
    $this->story->forceFill(['visible_from' => now()->subDay()])->saveQuietly();

    expect(PageReviewGuard::canStage(new Page))->toBeTrue()
        ->and(PageReviewGuard::canStage($this->story))->toBeFalse()
        ->and(PageReviewGuard::requiresReview($this->author, $this->story))->toBeTrue();

    $this->story->forceFill(['visible_until' => now()->subHour()])->saveQuietly();

    expect(PageReviewGuard::requiresReview($this->author, $this->story))->toBeFalse();
});

it('undoes a change to a live page-like record only for people who may publish it', function (): void {
    $this->story->forceFill(['visible_from' => now()->subDay()])->save();
    $change = activity()->performedOn($this->story)->event('updated')
        ->withProperties(['old' => ['name' => 'The shop'], 'attributes' => ['name' => 'The village shop']])
        ->log('updated story');
    assert($change instanceof Activity);

    expect(resolve(ActivityPageAccess::class)->canUpdate($change, $this->author))->toBeFalse();

    signInStoryPerson($this->editor);
    expect(resolve(ActivityPageAccess::class)->canUpdate($change, $this->editor))->toBeTrue();
});
