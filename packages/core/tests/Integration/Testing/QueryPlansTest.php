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

it('leaves out questions that no index can help', function (): void {
    expect(QueryPlans::lookupsWithoutIndexWhile(static function (): void {
        DB::table('query_plan_rows')->get();
        DB::table('query_plan_rows')->where('id', 1)->get();
        DB::table('query_plan_rows')->where('is_shown', true)->get();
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
})->skip(fn (): bool => in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'MySQL and MariaDB index every link by themselves.');
