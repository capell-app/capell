<?php

declare(strict_types=1);

use Capell\Core\Actions\BuildCapellSiteFromSpecAction;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Models\Language;
use Capell\Core\Support\TableName;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Queue::fake();
});

function oneDefaultLanguageSpec(string $name, string $code): CapellSiteSpecData
{
    return CapellSiteSpecData::validateAndCreate([
        'site' => ['name' => $name, 'businessName' => $name],
        'language' => ['code' => $code],
        'theme' => ['key' => 'default', 'colors' => ['primary' => '#123456']],
        'pages' => [[
            'name' => 'Home',
            'slug' => 'home',
            'title' => 'Home',
            'pageType' => 'default',
            'order' => 0,
            'sections' => [['type' => 'content', 'content' => '<p>Copy.</p>']],
        ]],
        'initialVisibility' => 'private',
        'acknowledgePublic' => false,
    ]);
}

/** Lands another process's default language just after CreateDefaultLanguagesAction found none. */
function landADefaultAfterTheCheck(bool &$raced): void
{
    DB::listen(function (QueryExecuted $query) use (&$raced): void {
        $checkingForADefault = str_contains($query->sql, 'exists') && str_contains($query->sql, 'languages')
            && collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains('class', CreateDefaultLanguagesAction::class);

        if ($raced || ! $checkingForADefault) {
            return;
        }

        $raced = true;
        Language::query()->create(['code' => 'de', 'name' => 'German', 'locale' => 'de_DE', 'flag' => 'de', 'default' => true]);
    });
}

it('creates an ordinary language when another default lands between the default check and the insert', function (): void {
    // Bug caught: CreateDefaultLanguagesAction checks for a default and then inserts, so two processes on an
    // install with none both created their language as the default.
    $raced = false;
    landADefaultAfterTheCheck($raced);

    $french = CreateDefaultLanguagesAction::run(['fr'])->first();

    expect($raced)->toBeTrue()
        ->and(Language::query()->default()->pluck('code')->all())->toBe(['de'])
        ->and($french?->code)->toBe('fr')
        ->and($french?->isDefault())->toBeFalse();
});

it('leaves one default language when another import creates its default between the check and the insert', function (): void {
    // Bug caught: two imports on an install with no default each found none and each created its own language
    // as the default, leaving two. The other import is played here by a default that lands just after this
    // import found none, as a second process committing in that window would.
    expect(Language::query()->default()->exists())->toBeFalse();

    $raced = false;
    landADefaultAfterTheCheck($raced);

    $site = BuildCapellSiteFromSpecAction::run(oneDefaultLanguageSpec('Harbour Books', 'fr'));

    expect($raced)->toBeTrue()
        ->and(Language::query()->default()->pluck('code')->all())->toBe(['de'])
        ->and(Language::query()->where('code', 'fr')->value('default'))->toBeFalse()
        ->and($site->language?->code)->toBe('fr');
});

it('refuses a second live default language at the database', function (): void {
    // Bug caught: nothing below the application stopped a second default, so any path that skipped the check
    // (or raced it) could commit one.
    Language::factory()->english()->createOne();

    expect(fn (): Language => Language::query()->create(['code' => 'fr', 'name' => 'French', 'locale' => 'fr_FR', 'flag' => 'fr', 'default' => true]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('lets another language become the default once the old default is deleted, and restores the old one as ordinary', function (): void {
    $english = Language::factory()->english()->createOne();
    $english->delete();

    $french = Language::query()->create(['code' => 'fr', 'name' => 'French', 'locale' => 'fr_FR', 'flag' => 'fr', 'default' => true]);
    $english->restore();

    expect($french->refresh()->isDefault())->toBeTrue()
        ->and($english->refresh()->isDefault())->toBeFalse()
        ->and(Language::query()->default()->count())->toBe(1);
});

it('keeps the default Capell reads when an install already has two, and is reversible', function (): void {
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_09_000010_enforce_one_default_language.php';
    $migration->down();

    $table = TableName::resolve('languages');

    expect(Schema::hasColumn($table, 'default_marker'))->toBeFalse();

    $row = static fn (string $code, bool $default, bool $deleted = false): int => (int) DB::table($table)->insertGetId([
        'code' => $code, 'name' => $code, 'locale' => $code, 'flag' => $code, 'default' => $default,
        'status' => true, 'order' => 0, 'deleted_at' => $deleted ? now() : null,
    ]);
    $first = $row('en', true);
    $second = $row('fr', true);
    $deleted = $row('de', true, deleted: true);

    $migration->up();
    $migration->up();

    expect(DB::table($table)->whereNull('deleted_at')->where('default', true)->pluck('id')->all())->toBe([$first])
        ->and(DB::table($table)->where('id', $first)->value('default_marker'))->toEqual(1)
        ->and(DB::table($table)->whereIn('id', [$second, $deleted])->whereNotNull('default_marker')->count())->toBe(0)
        ->and(Schema::hasIndex($table, TableName::namedIndex('languages', 'languages_one_default_unique')))->toBeTrue();

    $migration->down();

    expect(Schema::hasColumn($table, 'default_marker'))->toBeFalse();

    $migration->up();
});

it('leaves an install with no default language without one, and lets a default be saved afterwards', function (): void {
    // Bug caught: a backfill that picked a default where there was none would change which language sites use.
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_09_000010_enforce_one_default_language.php';
    $migration->down();

    $table = TableName::resolve('languages');
    DB::table($table)->insert([
        ['code' => 'en', 'name' => 'English', 'locale' => 'en', 'flag' => 'en', 'default' => false, 'status' => true, 'order' => 0],
        ['code' => 'fr', 'name' => 'French', 'locale' => 'fr', 'flag' => 'fr', 'default' => false, 'status' => true, 'order' => 0],
    ]);

    $migration->up();

    expect(DB::table($table)->where('default', true)->exists())->toBeFalse()
        ->and(DB::table($table)->whereNotNull('default_marker')->exists())->toBeFalse();

    Language::query()->where('code', 'fr')->firstOrFail()->forceFill(['default' => true])->save();

    expect(Language::query()->default()->pluck('code')->all())->toBe(['fr']);
});
