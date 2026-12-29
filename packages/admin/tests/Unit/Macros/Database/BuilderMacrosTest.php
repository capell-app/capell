<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('finds rows with no value or a matching one without widening the other constraints', function (): void {
    Schema::create('null_or_rows', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->nullable();
        $table->boolean('active');
    });
    DB::table('null_or_rows')->insert([
        ['name' => 'none', 'email' => null, 'active' => true],
        ['name' => 'match', 'email' => 'owner@example.com', 'active' => true],
        ['name' => 'other', 'email' => 'other@example.com', 'active' => true],
        ['name' => 'inactive match', 'email' => 'owner@example.com', 'active' => false],
    ]);

    $names = DB::table('null_or_rows')
        ->where('active', true)
        ->whereNullOr('email', '=', 'owner@example.com')
        ->orderBy('id')
        ->pluck('name')
        ->all();

    expect($names)->toBe(['none', 'match']);
});
