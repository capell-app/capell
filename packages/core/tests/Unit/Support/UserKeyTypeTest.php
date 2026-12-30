<?php

declare(strict_types=1);

use Capell\Core\Support\UserKeyType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

it('asks the model of the users where their table is not there yet', function (Model $user, bool $whole): void {
    // Bug caught: a new application with UUID keys passed the check, because its own migrations had not run.
    Schema::shouldReceive('hasTable')->with('users')->andReturnFalse();
    config(['auth.providers.users.model' => $user::class]);

    expect(UserKeyType::isWholeNumber())->toBe($whole);
})->with([
    'whole numbers' => [new class extends Model
    {
        use HasFactory;
    }, true],
    'UUIDs' => [new class extends Model
    {
        use HasFactory;
        use HasUuids;
    }, false],
]);
