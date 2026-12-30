<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Languages\Pages\ManageLanguages;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Tests\Fixtures\Pages\SystemHealthFixturePage;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    FilamentNotificationSnapshots::pull();
});

/** @return array{title: string, text: string, html: string} */
function whatThePersonReads(): array
{
    $notification = expectPresent(FilamentNotificationSnapshots::pull()->last());
    $html = (string) $notification->getBody();

    return [
        'title' => html_entity_decode((string) $notification->getTitle()),
        'text' => trim(html_entity_decode(strip_tags(str_replace('</p>', ' ', $html)))),
        'html' => $html,
    ];
}

function breakDeletionOf(Site $broken): void
{
    Event::listen('eloquent.deleting: ' . Site::class, function (Site $site) use ($broken): void {
        throw_if($site->is($broken), QueryException::class, 'mysql', 'delete from `secret_table` where `id` = ?', [1], new PDOException('SQLSTATE[42S02] /var/www/app/Secret.php'));
    });
}

it('names the site, says nothing changed and gives the reference that stands in the log', function (): void {
    $site = Site::factory()->withTranslations()->createOne(['name' => 'Laravel <b>shop</b>']);
    breakDeletionOf($site);
    Exceptions::fake();

    Livewire::test(ListSites::class)
        ->selectTableRecords([$site])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    $read = whatThePersonReads();
    Exceptions::assertReported(QueryException::class);

    expect($site->fresh()?->trashed())->toBeFalse()
        ->and($read['title'])->toContain('Laravel')->not->toContain('<b>')
        ->and($read['text'])->toContain((string) __('capell-admin::outcome.nothing_changed'))
        ->and($read['title'] . $read['text'])->not->toContain('secret_table')->not->toContain('SQLSTATE')->not->toContain('/var/www')->not->toContain('Exception')
        ->and(preg_match('/\b[2-9A-HJ-NP-Z]{4}\b/', $read['text']))->toBe(1);
});

it('writes the reference the person reads into the log', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = Context::get(FailureReason::LOG_KEY);
    });

    $reason = FailureReason::of(new RuntimeException('Internal detail'));

    expect($reason->reference)->not->toBeNull()
        ->and($reason->sentence)->toContain($reason->reference)->not->toContain('Internal detail')
        ->and($logged)->toBe([$reason->reference])
        ->and(Context::get(FailureReason::LOG_KEY))->toBeNull();
});

it('says which sites are deleted and which are not when only some could be', function (): void {
    $kept = Site::factory()->withTranslations()->createOne(['name' => 'Kept site']);
    $gone = Site::factory()->withTranslations()->createOne(['name' => 'Gone site']);
    breakDeletionOf($kept);

    Livewire::test(ListSites::class)
        ->selectTableRecords([$kept, $gone])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    $read = whatThePersonReads();

    expect(Site::query()->whereKey($kept->getKey())->exists())->toBeTrue()
        ->and(Site::onlyTrashed()->whereKey($gone->getKey())->exists())->toBeTrue()
        ->and($read['text'])->toContain((string) __('capell-admin::outcome.deleted.done', ['names' => '“Gone site”']))
        ->toContain((string) __('capell-admin::outcome.deleted.left', ['names' => '“Kept site”']));
});

it('names the site a person may not delete', function (): void {
    $denied = Site::factory()->withTranslations()->createOne(['name' => 'Not yours']);
    $allowed = Site::factory()->withTranslations()->createOne(['name' => 'Yours']);
    test()->actingAsUser();
    test()->authenticatedUser()->assignedSiteIds = collect([$denied->getKey(), $allowed->getKey()]);
    // Someone who has every right, except to delete this one site.
    Gate::before(fn (mixed $user, string $ability, array $arguments): bool => ! ($ability === 'delete' && ($arguments[0] ?? null) instanceof Site && $arguments[0]->is($denied)));

    Livewire::test(ListSites::class)
        ->selectTableRecords([$denied, $allowed])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    $read = whatThePersonReads();

    expect($denied->fresh()?->trashed())->toBeFalse()
        ->and($read['text'])->toContain('Not yours')->toContain((string) __('capell-admin::outcome.reason.denied'));
});

it('says that an address is in the way of a restore', function (): void {
    $site = Site::factory()->withTranslations()->createOne(['name' => 'Laravel']);
    $site->delete();
    Event::listen('eloquent.restoring: ' . Site::class, fn (): never => throw new PageUrlCollisionException('/about', 1, 1));

    Livewire::test(ListSites::class)
        ->filterTable('trashed', false)
        ->selectTableRecords([$site])
        ->callAction(TestAction::make(RestoreBulkAction::class)->table()->bulk());

    $read = whatThePersonReads();

    expect($read['title'])->toContain('Laravel')
        ->and($read['text'])->toContain('/about')->not->toContain('ID');
});

it('says why one site was not deleted from its own page', function (bool $breaks, string $expected): void {
    $site = Site::factory()->withTranslations()->createOne(['name' => 'Laravel']);
    Event::listen('eloquent.deleting: ' . Site::class, function () use ($breaks): bool {
        throw_if($breaks, RuntimeException::class, 'Internal detail');

        return false;
    });

    Filament::setCurrentPanel(Filament::getCurrentOrDefaultPanel());

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->callAction(DeleteAction::class)
        ->assertSuccessful();

    $read = whatThePersonReads();

    expect($site->fresh()?->trashed())->toBeFalse()
        ->and($read['title'])->toContain('Laravel')
        ->and($read['text'])->toContain((string) __($expected))->not->toContain('Internal detail');
})->with([
    'a fault' => [true, 'capell-admin::outcome.nothing_changed'],
    'a listener that only says no' => [false, 'capell-admin::outcome.reason.unexplained'],
]);

it('links to System health only for a person who may see it', function (bool $maySee): void {
    SystemHealthFixturePage::$isVisible = $maySee;
    $panel = expectPresent(Filament::getCurrentOrDefaultPanel());
    Filament::setCurrentPanel($panel->pages([SystemHealthFixturePage::class]));
    Route::get('/system-health-fixture', fn (): string => '')->name(SystemHealthFixturePage::getRouteName($panel));
    Route::getRoutes()->refreshNameLookups();

    $html = FailureReason::of(new RuntimeException('Internal detail'))->toHtml();

    expect(str_contains($html, '<a href='))->toBe($maySee);
})->with(['may see it' => true, 'may not' => false]);

it('says it in German', function (): void {
    app()->setLocale('de');
    $site = Site::factory()->withTranslations()->createOne(['name' => 'Laravel']);
    breakDeletionOf($site);

    Livewire::test(ListSites::class)
        ->selectTableRecords([$site])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    $read = whatThePersonReads();

    expect($read['title'])->toContain('wurde nicht gelöscht')
        ->and($read['text'])->toContain('Kennung');
});

/* Bug caught: "Nothing was changed" stood beside a site that was deleted, because a job after the commit had failed. */
it('does not say that nothing changed when the site is deleted and only later work failed', function (): void {
    $site = Site::factory()->withTranslations()->createOne(['name' => 'Laravel']);
    Event::listen('eloquent.deleted: ' . Site::class, static function (): void {
        DB::afterCommit(static fn () => throw new RuntimeException('The queue is down'));
    });
    Exceptions::fake();
    Filament::setCurrentPanel(Filament::getCurrentOrDefaultPanel());

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->callAction(DeleteAction::class)
        ->assertSuccessful();

    Exceptions::assertReported(RuntimeException::class);
    $read = FilamentNotificationSnapshots::pull()->map(static fn ($notification): string => $notification->getTitle() . ' ' . $notification->getBody())->implode(' ');

    expect(Site::withTrashed()->whereKey($site->getKey())->sole()->trashed())->toBeTrue()
        ->and($read)->not->toContain((string) __('capell-admin::outcome.nothing_changed'))->not->toContain('not deleted');
});

/* Bug caught: a record that something else still needs was kept without a word. */
it('says that something else still uses the site', function (): void {
    $site = Site::factory()->withTranslations()->createOne(['name' => 'Laravel']);
    Event::listen('eloquent.deleting: ' . Site::class, static function (): void {
        $broken = new PDOException('SQLSTATE[23000]: 1451 Cannot delete');
        $broken->errorInfo = ['23000', 1451, 'Cannot delete'];

        throw new QueryException('mysql', 'delete from `sites`', [], $broken);
    });
    Filament::setCurrentPanel(Filament::getCurrentOrDefaultPanel());

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->callAction(DeleteAction::class)->assertSuccessful();

    expect(whatThePersonReads()['text'])->toContain((string) __('capell-admin::outcome.reason.in_use'));
});

/* Bug caught: a window whose fields could not be read stayed open and empty, and saving it wrote the empty fields. */
it('closes a window that could not be filled and says so', function (): void {
    $site = Site::factory()->withTranslations()->createOne(['name' => 'Laravel']);
    Action::configureUsing(static function (Action $action): void {
        if ($action->getName() === 'edit-theme') {
            $action->beforeFormFilled(static fn () => throw new RuntimeException('Cannot read'));
        }
    }, isImportant: true);
    Filament::setCurrentPanel(Filament::getCurrentOrDefaultPanel());

    Livewire::test(ListSites::class)
        ->call('mountAction', 'edit-theme', [], ['table' => true, 'recordKey' => (string) $site->getKey()])
        ->assertSuccessful()
        ->assertSet('mountedActions', []);

    $read = whatThePersonReads();

    expect($read['title'])->toBe(html_entity_decode((string) __('capell-admin::outcome.not_opened', ['action' => __('capell-admin::button.edit_theme')])))
        ->and($read['text'])->toContain((string) __('capell-admin::outcome.nothing_changed'));
});

it('keeps the default site while there are others and says what to do', function (bool $inSelection): void {
    $default = Site::query()->default()->first() ?? Site::factory()->default()->withTranslations()->createOne();
    Site::factory()->withTranslations()->createOne(['default' => false]);
    Filament::setCurrentPanel(Filament::getCurrentOrDefaultPanel());

    $inSelection
        ? Livewire::test(ListSites::class)->selectTableRecords([$default])->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        : Livewire::test(EditSite::class, ['record' => $default->getRouteKey()])->callAction(DeleteAction::class)->assertSuccessful();

    expect($default->fresh()?->trashed())->toBeFalse()
        ->and(whatThePersonReads()['text'])->toContain((string) __('capell-admin::form.default_site'));
})->with(['its own page' => false, 'the list' => true]);

/* Bug caught: a language was made for the first site only, the window closed, and the person read nothing. */
it('says that part may be done when an action without a transaction breaks after it made something', function (): void {
    Language::factory()->createOne();
    $sites = [Site::factory()->withTranslations()->createOne(), Site::factory()->withTranslations()->createOne()];
    $made = 0;
    Event::listen('eloquent.creating: ' . SiteDomain::class, static function () use (&$made): void {
        throw_if(++$made === 2, RuntimeException::class, 'The second site broke');
    });
    Filament::setCurrentPanel(Filament::getCurrentOrDefaultPanel());

    Livewire::test(ManageLanguages::class)
        ->mountAction('create')
        ->fillForm(['name' => 'Probe', 'code' => 'xp', 'locale' => 'xp', 'flag' => 'gb', 'order' => 9, 'setup' => true, 'setup_sites' => array_map(static fn (Site $site): mixed => $site->getKey(), $sites)])
        ->callMountedAction();

    expect(Language::query()->where('code', 'xp')->exists())->toBeTrue()
        ->and(whatThePersonReads()['text'])->toContain((string) __('capell-admin::outcome.maybe_changed'));
});

it('moves the default to another site, after which the earlier one can be deleted', function (): void {
    $default = Site::query()->default()->first() ?? Site::factory()->default()->withTranslations()->createOne();
    $other = Site::factory()->withTranslations()->createOne(['default' => false]);
    Filament::setCurrentPanel(Filament::getCurrentOrDefaultPanel());

    Livewire::test(EditSite::class, ['record' => $default->getRouteKey()])->assertFormFieldDisabled('default');
    Livewire::test(EditSite::class, ['record' => $other->getRouteKey()])
        ->assertFormFieldVisible('default')
        ->fillForm(['default' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($other->fresh()?->isDefault())->toBeTrue()
        ->and($default->fresh()?->isDefault())->toBeFalse();

    Livewire::test(EditSite::class, ['record' => $default->getRouteKey()])->callAction(DeleteAction::class)->assertSuccessful();

    expect(Site::onlyTrashed()->whereKey($default->getKey())->exists())->toBeTrue();
});
