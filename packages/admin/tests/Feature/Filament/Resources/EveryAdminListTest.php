<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Capell\Admin\Testing\Filament\AdminListSweep;
use Capell\Admin\Tests\Fixtures\Models\Notice;
use Capell\Admin\Tests\Fixtures\Webhooks\NoopInboundWebhookHandler;
use Capell\Admin\Tests\Fixtures\Widgets\ReadsListStateWidget;
use Capell\Core\Enums\InboundWebhookEventStatus;
use Capell\Core\Models\BlockTemplate;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\InboundWebhookEvent;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Testing\Assertions\QueryPlans;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\DB;

uses(CreatesAdminUser::class);

afterEach(function (): void {
    Notice::uninstall();
});

it('opens, sorts, searches, filters and saves on every admin list without an error', function (): void {
    test()->actingAsAdmin();
    app()->tag([ReadsListStateWidget::class], PageResourceWidgetExtender::TAG);
    Notice::install();

    Blueprint::factory()->theme()->default()->create();

    // One of each kind of record, and a second kind of page with its own table.
    $site = Site::factory()->withTranslations()->createOne();
    $page = Page::factory()->site($site)->withTranslations()->createOne();
    $notice = Notice::query()->create([
        'name' => 'Pool closed',
        'site_id' => $site->getKey(),
        'layout_id' => $page->layout_id,
        'blueprint_id' => $page->blueprint_id,
        'visible_from' => now()->subDay(),
    ]);
    $notice->translations()->create(['language_id' => $site->language_id, 'title' => 'Pool closed']);
    $page->layout->update(['theme_id' => $site->theme_id]);
    $address = PageUrl::factory()->site($site)->state(['pageable_type' => $notice->getMorphClass(), 'pageable_id' => $notice->getKey(), 'language_id' => $site->language_id])->createOne();
    $redirect = PageUrl::factory()->site($site)->manualRedirect()->createOne(['language_id' => $site->language_id]);
    Blueprint::factory()->page()->createOne();
    BlockTemplate::factory()->createOne();
    // Each of these owners is edited from its picture's row.
    foreach ([$site->theme, $page->blueprint, $site->language, $address, $redirect] as $owner) {
        Media::factory()->createOne(['model_type' => $owner->getMorphClass(), 'model_id' => $owner->getKey()]);
    }

    InboundWebhookEvent::query()->create([
        'provider' => 'example',
        'event_id' => 'evt_1',
        'type' => 'example.sent',
        'occurred_at' => now(),
        'status' => InboundWebhookEventStatus::Failed,
        'payload' => [],
        'payload_hash' => hash('sha256', 'example'),
        'handler' => NoopInboundWebhookHandler::class,
        'attempts' => 1,
    ]);
    test()->createUserWithRole('super_admin', ['name' => 'Second person']);

    $problems = [];
    $empty = [];
    $lookups = [];
    // MySQL and MariaDB ended this test's transaction when the table above was made.
    $inTransaction = DB::getPdo()->inTransaction();

    foreach (AdminListSweep::registeredLists() as $list) {
        $lookups += QueryPlans::lookupsWithoutIndexWhile(static function () use ($list, &$problems): void {
            foreach (AdminListSweep::problems($list) as $step => $problem) {
                $problems[] = class_basename($list) . ', ' . $step . ': ' . $problem;
            }
        });

        if (is_subclass_of($list, ListRecords::class) && $list::getResource()::getEloquentQuery()->doesntExist()) {
            $empty[] = class_basename($list);
        }
    }

    // A list with no record has no row to try, so every new list needs a record above.
    expect($empty)->toBe([])
        ->and($problems)->toBe([])
        // A list that reads a whole table to find a few rows gets slower with every row, so its columns need an index.
        ->and(array_diff_key($lookups, array_flip([
            // The names of the permission library, read whole and kept in the cache.
            'role_has_permissions (role_id)',
            'roles (guard_name, name)',
            // A site has few of these, and their names are looked up only while somebody saves or copies one.
            'blueprints (name)',
            'languages (locale)',
            'languages (name)',
            'themes (name)',
        ])))->toBe([])
        // The sweep leaves the connection as it found it, so a test's own tidying after it is not undone.
        ->and(DB::getPdo()->inTransaction())->toBe($inTransaction);
});

it('has an index for every link between tables', function (): void {
    // The tables of the permission library are read whole and kept in the cache.
    expect(array_values(array_diff(QueryPlans::foreignKeysWithoutIndex(), [
        'model_has_permissions.permission_id',
        'model_has_roles.role_id',
        'role_has_permissions.role_id',
    ])))->toBe([]);
});
