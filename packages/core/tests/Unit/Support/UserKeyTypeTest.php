<?php

declare(strict_types=1);

use Capell\Core\Support\UserKeyType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;

final class PersonWithUuid extends User
{
    use HasFactory;
    use HasUuids;
}

it('asks the model of the users where their table is not there yet', function (string $model, bool $whole): void {
    // Bug caught: a new application with UUID keys passed the check, because its own migrations had not run.
    Schema::shouldReceive('hasTable')->with('users')->andReturnFalse();
    config(['auth.providers.users.model' => $model]);

    expect(UserKeyType::isWholeNumber())->toBe($whole);
})->with([
    'whole numbers' => [User::class, true],
    'UUIDs' => [PersonWithUuid::class, false],
]);
