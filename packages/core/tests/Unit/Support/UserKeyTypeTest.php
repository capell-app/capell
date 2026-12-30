<?php

declare(strict_types=1);

use Capell\Core\Support\UserKeyType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;

it('asks the model of the users where their table is not there yet', function (bool $whole): void {
    // Bug caught: a new application with UUID keys passed the check, because its own migrations had not run.
    Schema::shouldReceive('hasTable')->with('users')->andReturnFalse();
    $withUuid = new class extends User
    {
        use HasFactory;
        use HasUuids;
    };
    config(['auth.providers.users.model' => $whole ? User::class : $withUuid::class]);

    expect(UserKeyType::isWholeNumber())->toBe($whole);
})->with([
    'whole numbers' => [true],
    'UUIDs' => [false],
]);
