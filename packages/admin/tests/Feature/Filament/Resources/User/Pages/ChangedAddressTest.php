<?php

declare(strict_types=1);

use Capell\Admin\Actions\Auth\IssueAdminLoginLinkAction;
use Capell\Admin\Filament\Pages\Auth\SignInWithLink;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('user');

it('asks for an address changed on the user screen to be confirmed again', function (bool $own, array $changes, string $address, bool $confirmed): void {
    test()->actingAsAdmin();
    $person = $own ? auth()->user() : UserFactory::new()->createOne();
    assert($person instanceof User);
    $person->forceFill(['email' => 'alma@example.test', 'email_verified_at' => now()->subMonth()])->saveQuietly();

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->fillForm([...$changes, ...($own ? ['current_password' => 'password'] : [])])
        ->call('save')
        ->assertHasNoFormErrors();

    $person->refresh();

    expect($person->getAttribute('email'))->toBe($address)
        ->and($person->getAttribute('email_verified_at') !== null)->toBe($confirmed);
})->with([
    'on your own account' => [true],
    'on the account of another person' => [false],
])->with([
    'a new address' => [['email' => 'new-address@example.test'], 'new-address@example.test', false],
    'only the name' => [['name' => 'Alma A.'], 'alma@example.test', true],
]);

it('asks for your current password before you change your own address or password', function (array $changes, ?string $given): void {
    test()->actingAsAdmin();
    $me = auth()->user();
    assert($me instanceof User);
    $before = $me->refresh()->only(['email', 'password']);

    Livewire::test(EditUser::class, ['record' => $me->getKey()])
        ->fillForm([...$changes, 'current_password' => $given])
        ->call('save')
        ->assertHasFormErrors(['current_password']);

    expect($me->refresh()->only(['email', 'password']))->toBe($before);
})->with([
    'a new address' => [['email' => 'new-address@example.test']],
    'a new password' => [['password' => 'a-long-new-password', 'password_confirmation' => 'a-long-new-password']],
])->with([
    'without it' => [null],
    'with another password' => ['not-my-password'],
]);

it('changes your own password once you give the current one', function (): void {
    test()->actingAsAdmin();
    $me = auth()->user();
    assert($me instanceof User);

    Livewire::test(EditUser::class, ['record' => $me->getKey()])
        ->fillForm(['password' => 'a-long-new-password', 'password_confirmation' => 'a-long-new-password', 'current_password' => 'password'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Hash::check('a-long-new-password', $me->refresh()->getAuthPassword()))->toBeTrue();
});

it('does not ask an administrator for a password to help another person', function (): void {
    test()->actingAsAdmin();
    $person = UserFactory::new()->createOne();

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->assertFormFieldHidden('current_password')
        ->fillForm(['password' => 'a-long-new-password', 'password_confirmation' => 'a-long-new-password'])
        ->call('save')
        ->assertHasNoFormErrors();
});

it('lets a person who signed in with a link choose a password, and asks for it from then on', function (): void {
    test()->actingAsAdmin();
    $me = auth()->user();
    assert($me instanceof User);
    // As after an install without a password, or `capell:user`: nobody was ever told this one.
    $me->forceFill(['password' => Hash::make(Str::password(48))])->saveQuietly();
    auth()->logout();

    parse_str((string) parse_url((string) IssueAdminLoginLinkAction::run($me->refresh(), AdminLoginLinks::panel()), PHP_URL_QUERY), $link);
    Livewire::withQueryParams($link)->test(SignInWithLink::class)->call('signIn')->assertRedirect();
    expect(auth()->id())->toBe($me->getKey());

    $choose = fn (string $password) => Livewire::test(EditUser::class, ['record' => $me->getKey()])
        ->fillForm(['password' => $password, 'password_confirmation' => $password])
        ->call('save');

    $choose('a-long-new-password')->assertHasNoFormErrors();
    expect(Hash::check('a-long-new-password', $me->refresh()->getAuthPassword()))->toBeTrue();

    $choose('another-long-password')->assertHasFormErrors(['current_password']);
    expect(Hash::check('a-long-new-password', $me->refresh()->getAuthPassword()))->toBeTrue();
});

it('still asks a person who signed in with a link for a password before their address changes', function (): void {
    test()->actingAsAdmin();
    $me = auth()->user();
    assert($me instanceof User);
    auth()->logout();

    parse_str((string) parse_url((string) IssueAdminLoginLinkAction::run($me->refresh(), AdminLoginLinks::panel()), PHP_URL_QUERY), $link);
    Livewire::withQueryParams($link)->test(SignInWithLink::class)->call('signIn')->assertRedirect();

    Livewire::test(EditUser::class, ['record' => $me->getKey()])
        ->fillForm(['email' => 'new-address@example.test'])
        ->call('save')
        ->assertHasFormErrors(['current_password']);

    expect($me->refresh()->getAttribute('email'))->not->toBe('new-address@example.test');
});

it('asks for the current password of the very person whose account it is', function (): void {
    test()->actingAsAdmin();
    $me = auth()->user();
    assert($me instanceof User);
    $person = UserFactory::new()->createOne();
    $person->givePermissionTo(Permission::findOrCreate('ViewAny:User', 'web'));

    auth()->logout();

    parse_str((string) parse_url((string) IssueAdminLoginLinkAction::run($me->refresh(), AdminLoginLinks::panel()), PHP_URL_QUERY), $link);
    Livewire::withQueryParams($link)->test(SignInWithLink::class)->call('signIn')->assertRedirect();
    auth()->login($person);

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->fillForm(['password' => 'a-long-new-password', 'password_confirmation' => 'a-long-new-password'])
        ->call('save')
        ->assertHasFormErrors(['current_password']);

    expect(Hash::check('a-long-new-password', $person->refresh()->getAuthPassword()))->toBeFalse();
});
