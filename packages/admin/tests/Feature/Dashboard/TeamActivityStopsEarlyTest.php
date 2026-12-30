<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildWorkFirstActivityAction;
use Capell\Admin\Data\Dashboard\DashboardActivityItemData;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;

uses(CreatesAdminUser::class);

/**
 * A busy team's history, newest last: bursts within one half hour, changes either side of one, and changes that do not count.
 *
 * @param  list<Page>  $pages
 * @param  list<Model>  $people
 */
function recordTeamHistory(array $pages, array $people, int $changes, int $minutesApart = 2): void
{
    DB::table('activity_log')->delete();
    $rows = [];

    for ($change = 0; $change < $changes; $change++) {
        $at = now()->startOfHour()->subMinutes(($changes - $change) * $minutesApart);
        $page = $pages[intdiv($change * 5, 3) % count($pages)];
        $person = $people[intdiv($change, 2) % count($people)];
        $rows[] = [
            'log_name' => 'default',
            'description' => 'updated',
            'event' => $change % 11 === 0 ? 'created' : 'updated',
            'subject_type' => $page->getMorphClass(),
            'subject_id' => $page->getKey(),
            'causer_type' => $person->getMorphClass(),
            'causer_id' => $person->getKey(),
            'properties' => json_encode(['attributes' => [$change % 5 === 0 ? 'updated_at' : 'name' => 'Changed']], JSON_THROW_ON_ERROR),
            'created_at' => $at,
            'updated_at' => $at,
        ];
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('activity_log')->insert($chunk);
    }
}

/**
 * @param  list<DashboardActivityItemData>  $items
 * @return list<array<string, mixed>>
 */
function teamActivityRows(array $items): array
{
    return array_map(static fn (DashboardActivityItemData $item): array => $item->toArray(), $items);
}

beforeEach(function (): void {
    $this->actingAsAdmin();
    $this->sites = Site::factory()->count(2)->create()->all();
    $this->pages = array_map(fn (int $page): Page => Page::withoutEvents(fn (): Page => Page::factory()->site($this->sites[$page % 2])->create()), range(0, 3));
    $this->people = [$this->authenticatedUser(), $this->createUserWithRole('super_admin'), $this->createUserWithRole('super_admin')];
});

it('shows the same activity as reading the whole history does, with every change counted', function (): void {
    recordTeamHistory($this->pages, $this->people, 500);
    $actor = $this->authenticatedUser();

    foreach ([null, $this->sites[0]->id] as $siteId) {
        $everything = teamActivityRows(BuildWorkFirstActivityAction::run($actor, $siteId, null, PHP_INT_MAX));
        expect(collect($everything)->max('changes'))->toBeGreaterThan(1);

        foreach ([0, 1, 2, 5, 17, 60] as $limit) {
            expect(teamActivityRows(BuildWorkFirstActivityAction::run($actor, $siteId, null, $limit)))->toBe(array_slice($everything, 0, $limit));
        }
    }
});

it('keeps the rows somebody is looking at when newer activity pushes them down', function (): void {
    recordTeamHistory($this->pages, $this->people, 500);
    $actor = $this->authenticatedUser();
    $everything = teamActivityRows(BuildWorkFirstActivityAction::run($actor, null, null, PHP_INT_MAX));
    $looking = [$everything[3], $everything[40], $everything[90]];

    $kept = teamActivityRows(BuildWorkFirstActivityAction::run($actor, null, null, 5, array_column($looking, 'key')));

    expect($kept)->toBe([...array_slice($everything, 0, 5), $everything[40], $everything[90]]);
});

it('does not read the whole history for a row that is no longer there', function (): void {
    recordTeamHistory($this->pages, $this->people, 3000);
    $actor = $this->authenticatedUser();
    $shown = BuildWorkFirstActivityAction::run($actor, null, null, 5);
    $gone = $shown[4];
    DB::table('activity_log')->where('subject_id', $gone->pageId)->delete();
    $read = 0;
    Event::listen('eloquent.retrieved: ' . Activity::class, static function () use (&$read): void {
        $read++;
    });

    $items = BuildWorkFirstActivityAction::run($actor, null, null, 5, array_column($shown, 'key'));

    expect(array_column($items, 'key'))->not->toContain($gone->key)
        ->and($items)->not->toBe([])
        ->and($read)->toBeLessThan(1000);
});

it('finds the newest changes with an index, also on a site that had none', function (): void {
    $migration = require dirname(__DIR__, 4) . '/core/database/migrations/2026_12_29_000010_index_the_activity_log_by_date.php';
    expect(Schema::hasIndex('activity_log', ['created_at']))->toBeTrue();

    $migration->down();
    expect(Schema::hasIndex('activity_log', ['created_at']))->toBeFalse();

    $migration->up();
    $migration->up();

    expect(Schema::hasIndex('activity_log', ['created_at']))->toBeTrue();
});
