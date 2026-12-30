<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Tests\Fixtures\Pages\SystemHealthFixturePage;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Context;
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
