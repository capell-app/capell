<?php

declare(strict_types=1);

use Capell\Admin\Actions\Activity\DeleteActivityLogAction;
use Capell\Admin\Actions\Activity\RevertActivityAction;
use Capell\Admin\Contracts\Activity\ActivityRevertHandler;
use Capell\Admin\Data\Activity\ActivityRevertSelectionData;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Tests\Fixtures\Activity\GlobalAuditUser;
use Capell\Admin\Tests\Fixtures\Autoload\CapturingActivityRevertHandlerForTest;
use Capell\Admin\Tests\Fixtures\Autoload\PermissiveActivityRevertHandlerForTest;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Illuminate\Auth\Access\AuthorizationException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

it('restores fillable attributes from the old activity values', function (): void {
    test()->actingAs(createActivityLogPermittedUser(CapellPermission::RevertActivityLog));

    $language = Language::factory()->createOne(['name' => 'French']);

    $activity = loggedActivity(activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language'));

    $result = RevertActivityAction::run($activity);

    expect($result->successful)->toBeTrue()
        ->and($language->refresh()->name)->toBe('Francais');
});

it('undoes a change only for somebody who may change that record', function (): void {
    test()->actingAs(createActivityLogPermittedUser(CapellPermission::RevertActivityLog, maySaveLanguages: false));

    $language = Language::factory()->createOne(['name' => 'French']);

    $activity = loggedActivity(activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language'));

    $result = RevertActivityAction::run($activity);

    expect($result->successful)->toBeFalse()
        ->and($result->messageKey)->toBe('capell-admin::activity.revert_unauthorized')
        ->and($language->refresh()->name)->toBe('French');
});

it('undoes the words of a site for whoever may change that site', function (bool $maySaveSites): void {
    $user = createActivityLogPermittedUser(CapellPermission::RevertActivityLog, maySaveLanguages: false);
    test()->actingAs($user);

    if ($maySaveSites) {
        assert($user instanceof GlobalAuditUser);
        $user->givePermissionTo(Permission::findOrCreate('Update:Site'));
    }

    $words = Site::factory()->withTranslations()->createOne()->translations()->firstOrFail();
    $words->update(['title' => 'Acme Gardens']);

    $activity = loggedActivity(activity()
        ->performedOn($words)
        ->event('updated')
        ->withProperties(['old' => ['title' => 'Acme'], 'attributes' => ['title' => 'Acme Gardens']])
        ->log('updated translation'));

    expect(RevertActivityAction::run($activity)->successful)->toBe($maySaveSites)
        ->and($words->refresh()->title)->toBe($maySaveSites ? 'Acme' : 'Acme Gardens');
})->with(['with the right' => [true], 'without it' => [false]]);

it('only restores selected old activity values', function (): void {
    test()->actingAs(createActivityLogPermittedUser(CapellPermission::RevertActivityLog));

    $language = Language::factory()->createOne([
        'name' => 'French',
        'code' => 'fr',
    ]);

    $activity = loggedActivity(activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais', 'code' => 'fra'],
            'attributes' => ['name' => 'French', 'code' => 'fr'],
        ])
        ->log('updated language'));

    $result = RevertActivityAction::run($activity, ['name']);

    expect($result->successful)->toBeTrue()
        ->and($language->refresh()->name)->toBe('Francais')
        ->and($language->code)->toBe('fr');
});

it('filters selected paths before resolving package revert handlers', function (): void {
    CapturingActivityRevertHandlerForTest::$selection = null;
    app()->tag([CapturingActivityRevertHandlerForTest::class], ActivityRevertHandler::TAG);
    test()->actingAs(createActivityLogPermittedUser(CapellPermission::RevertActivityLog));

    $activity = loggedActivity(activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language'));

    $result = RevertActivityAction::run($activity, ['name', 'id']);
    $selection = capturedActivityRevertSelection();

    assert($selection instanceof ActivityRevertSelectionData);

    expect($result->successful)->toBeTrue()
        ->and($result->skippedFields)->toBe(['missing_old_value' => ['id']])
        ->and($selection->selectedPaths)->toBe(['name']);
});

it('denies revert when the actor does not have the activity log revert permission', function (): void {
    test()->actingAs(GlobalAuditUser::fromUser(test()->createUser()));

    $language = Language::factory()->createOne(['name' => 'French']);

    $activity = loggedActivity(activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language'));

    $result = RevertActivityAction::run($activity, ['name']);

    expect($result->successful)->toBeFalse()
        ->and($result->skippedFields)->toBe(['unauthorized' => ['name']])
        ->and($language->refresh()->name)->toBe('French');
});

it('denies revert before resolving package handlers', function (): void {
    app()->tag([PermissiveActivityRevertHandlerForTest::class], ActivityRevertHandler::TAG);
    test()->actingAs(GlobalAuditUser::fromUser(test()->createUser()));

    $language = Language::factory()->createOne(['name' => 'French']);

    $activity = loggedActivity(activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language'));

    $result = RevertActivityAction::run($activity, ['name']);

    expect($result->successful)->toBeFalse()
        ->and($language->refresh()->name)->toBe('French');
});

it('does not overwrite a field when the current value no longer matches the activity after value', function (): void {
    test()->actingAs(createActivityLogPermittedUser(CapellPermission::RevertActivityLog));

    $language = Language::factory()->createOne(['name' => 'French']);

    $activity = loggedActivity(activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language'));

    $language->update(['name' => 'French updated again']);

    $result = RevertActivityAction::run($activity, ['name']);

    expect($result->successful)->toBeFalse()
        ->and($result->skippedFields)->toBe(['stale_value' => ['name']])
        ->and($language->refresh()->name)->toBe('French updated again');
});

it('does not directly revert nested activity paths', function (): void {
    test()->actingAs(createActivityLogPermittedUser(CapellPermission::RevertActivityLog));

    $language = Language::factory()->createOne(['name' => 'French']);

    $activity = loggedActivity(activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['meta.title' => 'Francais'],
            'attributes' => ['meta.title' => 'French'],
        ])
        ->log('updated language'));

    $result = RevertActivityAction::run($activity, ['meta.title']);

    expect($result->successful)->toBeFalse()
        ->and($result->skippedFields)->toBe(['nested_path' => ['meta.title']])
        ->and($language->refresh()->name)->toBe('French');
});

it('does not directly mutate workspace stamped activity entries', function (): void {
    test()->actingAs(createActivityLogPermittedUser(CapellPermission::RevertActivityLog));

    $language = Language::factory()->createOne(['name' => 'French']);

    $activity = loggedActivity(activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'workspace_id' => 123,
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language'));

    $result = RevertActivityAction::run($activity, ['name']);

    expect($result->successful)->toBeFalse()
        ->and($result->skippedFields)->toBe(['workspace_context' => ['name']])
        ->and($language->refresh()->name)->toBe('French');
});

it('compares stale casted values after applying model casts', function (): void {
    test()->actingAs(createActivityLogPermittedUser(CapellPermission::RevertActivityLog));

    $language = Language::factory()->createOne(['status' => true]);

    $activity = loggedActivity(activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['status' => false],
            'attributes' => ['status' => '1'],
        ])
        ->log('updated language'));

    $result = RevertActivityAction::run($activity, ['status']);

    expect($result->successful)->toBeTrue()
        ->and($language->refresh()->status)->toBeFalse();
});

it('deletes activity log entries only with delete permission', function (): void {
    $activity = loggedActivity(activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties(['old' => ['name' => 'Francais'], 'attributes' => ['name' => 'French']])
        ->log('updated language'));

    test()->actingAs(GlobalAuditUser::fromUser(test()->createUser()));

    DeleteActivityLogAction::run($activity);
})->throws(AuthorizationException::class);

it('deletes activity log entries for permitted actors', function (): void {
    test()->actingAs(createActivityLogPermittedUser(CapellPermission::DeleteActivityLog));

    $activity = loggedActivity(activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties(['old' => ['name' => 'Francais'], 'attributes' => ['name' => 'French']])
        ->log('updated language'));

    expect(DeleteActivityLogAction::run($activity))->toBeTrue()
        ->and(Activity::query()->whereKey($activity->getKey())->exists())->toBeFalse();

    $deletionAudit = Activity::query()
        ->where('description', 'deleted activity log entry')
        ->first();

    $deletionAudit = expectPresent($deletionAudit);

    $properties = ActivityLogCompat::properties($deletionAudit);

    expect($deletionAudit)->toBeInstanceOf(Activity::class)
        ->and($properties['deleted_activity_id'])->toBe($activity->getKey())
        ->and($properties['deleted_activity_subject_type'])->toBe($activity->subject_type);
});

function createActivityLogPermittedUser(CapellPermission $permission, bool $globalAudit = true, bool $maySaveLanguages = true): object
{
    Permission::findOrCreate($permission->name());

    $user = test()->createUserWithPermission($permission->name());

    if ($maySaveLanguages) {
        $user->givePermissionTo(Permission::findOrCreate('Update:Language'));
    }

    if ($globalAudit) {
        return GlobalAuditUser::fromUser($user);
    }

    return $user;
}

function loggedActivity(mixed $activity): Activity
{
    assert($activity instanceof Activity);

    return $activity;
}

function capturedActivityRevertSelection(): ?ActivityRevertSelectionData
{
    return CapturingActivityRevertHandlerForTest::$selection;
}

it('denies a foreign site subject in the default revert handler', function (): void {
    $assigned = Site::factory()->create();
    $foreign = Site::factory()->create(['name' => 'Current foreign name']);
    $actor = createActivityLogPermittedUser(CapellPermission::RevertActivityLog, globalAudit: false);
    $actor->assignedSiteIds = collect([(int) $assigned->getKey()]);

    test()->actingAs($actor);
    $activity = loggedActivity(activity()->performedOn($foreign)->event('updated')->withProperties([
        'old' => ['name' => 'Previous foreign name'], 'attributes' => ['name' => 'Current foreign name'],
    ])->log('updated site'));

    $result = RevertActivityAction::run($activity);

    expect($result->successful)->toBeFalse()
        ->and($foreign->refresh()->name)->toBe('Current foreign name');
});
