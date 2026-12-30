<?php

declare(strict_types=1);

use Capell\Core\Testing\Assertions\QueryPlans;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::create('query_plan_owners', static fn (Blueprint $table) => $table->id());
    Schema::create('query_plan_rows', static function (Blueprint $table): void {
        $table->id();
        $table->string('code', 20);
        $table->boolean('is_shown')->default(true);
        $table->unsignedBigInteger('owner_id')->nullable();
        $table->unsignedBigInteger('created_by')->nullable();
        $table->foreign('owner_id')->references('id')->on('query_plan_owners');
        $table->foreign('created_by')->references('id')->on('query_plan_owners');
    });
});

afterEach(function (): void {
    Schema::dropIfExists('query_plan_pairs');
    Schema::dropIfExists('query_plan_rows');
    Schema::dropIfExists('query_plan_owners');
});

it('names a column that is looked up without an index, until it has one', function (): void {
    $look = static fn (): array => array_keys(QueryPlans::lookupsWithoutIndexWhile(static function (): void {
        DB::table('query_plan_rows')->where('code', 'a')->get();
        DB::table('query_plan_rows')->whereIn('query_plan_rows.code', ['a', 'b'])->delete();
    }));

    expect($look())->toBe(['query_plan_rows (code)']);

    Schema::table('query_plan_rows', static fn (Blueprint $table) => $table->index('code'));

    expect($look())->toBe([]);
});

it('names a link that is asked for with its column last, and a filter on a list sorted by an index', function (): void {
    Schema::table('query_plan_rows', static fn (Blueprint $table) => $table->unsignedBigInteger('place_id')->default(1));
    Schema::table('query_plan_rows', static fn (Blueprint $table) => $table->dateTime('made_at')->nullable()->index());

    expect(array_keys(QueryPlans::lookupsWithoutIndexWhile(static function (): void {
        // The question of withCount().
        DB::table('query_plan_owners')->selectSub(DB::table('query_plan_rows')->selectRaw('count(*)')->whereColumn('query_plan_owners.id', 'query_plan_rows.place_id'), 'rows_count')->get();
        DB::table('query_plan_rows')->where('code', 'a')->latest('made_at')->limit(10)->get();
    })))->toBe(['query_plan_rows (code)', 'query_plan_rows (place_id)']);
});

it('names the order of a page of rows that no index has ready, until one has', function (): void {
    Schema::table('query_plan_rows', static fn (Blueprint $table) => $table->dateTime('made_at')->nullable());
    $ask = static fn (): array => array_keys(QueryPlans::ordersWithoutIndexWhile(static function (): void {
        // The other table inside this question has a column with the same name, and is not the one sorted.
        DB::table('query_plan_rows')->select('query_plan_rows.*')->selectSub(DB::table('query_plan_owners')->selectRaw('count(*)'), 'owners_count')
            ->where('owner_id', 1)->latest('made_at')->orderBy('id')->limit(10)->get();
        // A single row, every row, the key and a made-up column need no index of their own.
        DB::table('query_plan_rows')->orderBy('code')->first();
        DB::table('query_plan_rows')->orderBy('code')->get();
        DB::table('query_plan_rows')->orderBy('id')->limit(10)->get();
        DB::table('query_plan_rows')->selectRaw('count(*) as rows_count')->groupBy('code')->orderBy('rows_count')->limit(10)->get();
    }));

    expect($ask())->toBe(['query_plan_rows (made_at)']);

    // An index that begins with another column has the dates of each owner in order, and this asks for one owner.
    Schema::table('query_plan_rows', static fn (Blueprint $table) => $table->index(['owner_id', 'made_at']));
    expect($ask())->toBe([]);

    expect(array_keys(QueryPlans::ordersWithoutIndexWhile(static fn () => DB::table('query_plan_rows')->oldest('made_at')->limit(10)->get())))->toBe(['query_plan_rows (made_at)']);
    Schema::table('query_plan_rows', static fn (Blueprint $table) => $table->index('made_at'));
    expect(QueryPlans::ordersWithoutIndexWhile(static fn () => DB::table('query_plan_rows')->oldest('made_at')->limit(10)->get()))->toBe([]);
});

it('leaves out questions that no index can help', function (): void {
    expect(QueryPlans::lookupsWithoutIndexWhile(static function (): void {
        DB::table('query_plan_rows')->get();
        DB::table('query_plan_rows')->where('id', 1)->get();
        DB::table('query_plan_rows')->where('is_shown', true)->get();
        DB::table('query_plan_rows')->where('code', '<>', 'a')->get();
        DB::table('query_plan_rows')->insert(['code' => 'a']);
    }))->toBe([]);
});

it('names a link without an index, but not one that only says who did it', function (): void {
    $links = static fn (): array => array_values(array_filter(
        QueryPlans::foreignKeysWithoutIndex(),
        static fn (string $link): bool => str_starts_with($link, 'query_plan_rows.'),
    ));

    expect($links())->toBe(['query_plan_rows.owner_id']);

    Schema::table('query_plan_rows', static fn (Blueprint $table) => $table->index('owner_id'));

    expect($links())->toBe([]);

    // A unique index on the first column of a longer link leads to one row, so the link needs none of its own.
    Schema::create('query_plan_pairs', static function (Blueprint $table): void {
        $table->unsignedBigInteger('first')->unique();
        $table->unsignedBigInteger('second');
        $table->foreign(['first', 'second'])->references(['id', 'id'])->on('query_plan_owners');
    });
    expect(QueryPlans::foreignKeysWithoutIndex())->not->toContain('query_plan_pairs.first,second');
})->skip(fn (): bool => in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'MySQL and MariaDB index every link by themselves.');
