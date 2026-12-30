<?php

declare(strict_types=1);

use Capell\Core\Database\Factories\UserFactory;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Any save of a person's address. */
function personWithConfirmedAddress(): User
{
    $person = UserFactory::new()->createOne(['email' => 'alma@example.test']);
    $person->forceFill(['email_verified_at' => now()->subMonth()])->saveQuietly();

    return $person->refresh();
}

it('asks for a changed address to be confirmed again', function (): void {
    $person = personWithConfirmedAddress();

    $person->forceFill(['email' => 'new-address@example.test'])->save();

    expect($person->refresh()->getAttribute('email_verified_at'))->toBeNull();
});

it('asks again when the person was read without the confirmed date', function (): void {
    $person = personWithConfirmedAddress();

    User::query()->select(['id', 'email'])->whereKey($person->getKey())->sole()->forceFill(['email' => 'new-address@example.test'])->save();

    expect($person->refresh()->getAttribute('email_verified_at'))->toBeNull();
});

it('keeps an address confirmed when it is still the same address', function (array $changes): void {
    $person = personWithConfirmedAddress();

    $person->forceFill($changes)->save();

    expect($person->refresh()->getAttribute('email_verified_at'))->not->toBeNull();
})->with([
    'another name' => [['name' => 'Alma A.']],
    'capital letters' => [['email' => 'Alma@Example.test']],
]);

it('keeps the date when the same save confirms the new address', function (): void {
    $person = personWithConfirmedAddress();

    $person->forceFill(['email' => 'new-address@example.test', 'email_verified_at' => now()])->save();

    expect($person->refresh()->getAttribute('email_verified_at'))->not->toBeNull();
});

it('saves a changed address where people have no confirmed date', function (): void {
    $person = personWithConfirmedAddress();
    Schema::table($person->getTable(), fn (Blueprint $table) => $table->dropColumn('email_verified_at'));

    $person->refresh()->forceFill(['email' => 'new-address@example.test'])->save();

    expect($person->refresh()->getAttribute('email'))->toBe('new-address@example.test');
});
