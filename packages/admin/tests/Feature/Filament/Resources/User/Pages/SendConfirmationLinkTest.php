<?php

declare(strict_types=1);

use Capell\Admin\Actions\Auth\SendAddressConfirmationLinkAction;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Notifications\ConfirmAddressNotification;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\postJson;

uses(CreatesAdminUser::class)->group('user');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Notification::fake();
});

function personWaiting(string $address = 'rosa@harbour.example'): User
{
    $person = UserFactory::new()->createOne(['email' => $address]);
    $person->forceFill(['email_verified_at' => null])->save();

    return $person->refresh();
}

/** The link in the newest mail this person was sent. */
function confirmationLinkFor(User $person): string
{
    $url = null;
    Notification::assertSentTo($person, ConfirmAddressNotification::class, function (ConfirmAddressNotification $mail) use ($person, &$url): bool {
        $url = $mail->toMail($person)->actionUrl;

        return true;
    });

    return (string) $url;
}

function sentConfirmationLink(User $person): string
{
    $sender = auth()->user();
    assert($sender instanceof Authenticatable);
    SendAddressConfirmationLinkAction::run($person, $sender);
    auth()->logout();

    return confirmationLinkFor($person);
}

/** Opens the link as a browser does and presses its button, if it has one. */
function pressConfirmationLink(string $url): void
{
    $html = (string) test()->get($url)->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $found);

    $snapshot = Arr::first(
        array_map(static fn (string $text): string => html_entity_decode($text, ENT_QUOTES), $found[1]),
        static fn (string $text): bool => str_contains($text, '"token"'),
    );

    postJson(resolve('livewire')->getUpdateUri(), ['components' => [[
        'snapshot' => $snapshot,
        'updates' => [],
        'calls' => [['path' => '', 'method' => 'confirm', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
}

it('confirms the address with the link that was sent, and signs nobody in', function (): void {
    $person = personWaiting();
    Livewire::test(ListUsers::class)->callTableAction('send-confirmation-link', $person)->assertNotified();
    auth()->logout();
    $url = confirmationLinkFor($person);

    test()->get($url)->assertOk();
    expect($person->refresh()->email_verified_at)->toBeNull();

    pressConfirmationLink($url);
    expect($person->refresh()->email_verified_at)->not->toBeNull();
    expect(auth()->check())->toBeFalse();
});

it('confirms nothing when the address has changed since', function (): void {
    $person = personWaiting();
    $url = sentConfirmationLink($person);
    $person->update(['email' => 'rosa@another.example']);

    pressConfirmationLink($url);

    expect($person->refresh()->email_verified_at)->toBeNull();
});

it('confirms nothing after an hour', function (): void {
    $person = personWaiting();
    $url = sentConfirmationLink($person);
    Date::setTestNow(now()->addMinutes(61));

    pressConfirmationLink($url);

    expect($person->refresh()->email_verified_at)->toBeNull();
});

it('works once', function (): void {
    $person = personWaiting();
    $url = sentConfirmationLink($person);
    pressConfirmationLink($url);
    expect($person->refresh()->email_verified_at)->not->toBeNull();

    // The address waits again, and the link that was already used does not confirm it.
    $person->forceFill(['email_verified_at' => null])->save();
    pressConfirmationLink($url);

    expect($person->refresh()->email_verified_at)->toBeNull();
});

it('replaces an earlier link with the newest one', function (): void {
    $person = personWaiting();
    $sender = auth()->user();
    assert($sender instanceof Authenticatable);
    SendAddressConfirmationLinkAction::run($person, $sender);
    $earlier = confirmationLinkFor($person);
    Notification::fake();
    $newest = sentConfirmationLink($person);

    pressConfirmationLink($earlier);
    expect($person->refresh()->email_verified_at)->toBeNull();

    pressConfirmationLink($newest);
    expect($person->refresh()->email_verified_at)->not->toBeNull();
});

it('refuses a link that was altered', function (): void {
    $person = personWaiting();
    $other = UserFactory::new()->createOne();
    $url = sentConfirmationLink($person);

    test()->get(str_replace('user=' . $person->getKey(), 'user=' . $other->getKey(), $url))->assertForbidden();
});

it('leads to the address of this installation, wherever it was asked for, and opens there', function (): void {
    config(['app.url' => 'https://install.test:8443']);
    $person = personWaiting();
    $here = URL::getRequest();
    URL::setRequest(Request::create('https://elsewhere.test/admin/users'));
    $url = sentConfirmationLink($person);
    URL::setRequest($here);

    expect($url)->toStartWith('https://install.test:8443/');
    pressConfirmationLink($url);

    expect($person->refresh()->email_verified_at)->not->toBeNull();
});

/** Presses the button for this person, and gives the words of the notice it answered with. */
function sendFromTheUsersScreen(User $person): string
{
    Livewire::test(ListUsers::class)->callTableAction('send-confirmation-link', $person);
    resolve(NotificationMailbox::class)->flush();
    $shown = new Notifications;
    $shown->mount();
    $shown->pullNotifications();

    return (string) $shown->notifications->last()?->getTitle();
}

it('sends three links in 15 minutes from one account, and says when the next one can go', function (): void {
    Date::setTestNow('2026-03-02 09:00:00');
    $people = [personWaiting('ada@harbour.example'), personWaiting('ben@harbour.example'), personWaiting('cleo@harbour.example')];
    $last = personWaiting();

    foreach ($people as $person) {
        sendFromTheUsersScreen($person);
        Notification::assertSentToTimes($person, ConfirmAddressNotification::class, 1);
    }

    Date::setTestNow('2026-03-02 09:05:00');
    expect(sendFromTheUsersScreen($last))->toContain('10 minutes');
    Notification::assertNothingSentTo($last);

    Date::setTestNow('2026-03-02 09:15:01');
    sendFromTheUsersScreen($last);
    Notification::assertSentToTimes($last, ConfirmAddressNotification::class, 1);
});

it('sends three links in 15 minutes to one address from any account, and the last one goes on working', function (): void {
    Date::setTestNow('2026-03-02 09:00:00');
    $person = personWaiting();

    foreach (range(1, 3) as $time) {
        test()->actingAsAdmin();
        sendFromTheUsersScreen($person);
        Notification::assertSentToTimes($person, ConfirmAddressNotification::class, $time);
    }

    $url = confirmationLinkFor($person);
    $person->update(['email' => 'Rosa@Harbour.example']);

    test()->actingAsAdmin();
    Date::setTestNow('2026-03-02 09:14:30');
    expect(sendFromTheUsersScreen($person))->toContain('in 1 minute.');
    Notification::assertSentToTimes($person, ConfirmAddressNotification::class, 3);

    auth()->logout();
    pressConfirmationLink($url);
    expect($person->refresh()->email_verified_at)->not->toBeNull();
});

it('is offered only while the address waits for confirmation', function (): void {
    $waiting = personWaiting();
    $confirmed = UserFactory::new()->createOne(['email_verified_at' => now()]);

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('send-confirmation-link', $waiting)
        ->assertTableActionHidden('send-confirmation-link', $confirmed);
});

it('is offered to the person on their own account', function (): void {
    $me = User::query()->findOrFail(auth()->id());
    $me->forceFill(['email_verified_at' => null])->save();
    test()->actingAs($me->refresh());

    Livewire::test(EditUser::class, ['record' => $me->getRouteKey()])
        ->tap(fn (Testable $page): Testable => $page->assertActionVisible('send-confirmation-link'))
        ->callAction('send-confirmation-link')
        ->assertNotified();

    Notification::assertSentTo($me, ConfirmAddressNotification::class);
});

it('sends nothing for somebody who may not edit the person', function (): void {
    $person = personWaiting();
    $colleague = UserFactory::new()->createOne();

    expect(function () use ($person, $colleague): void {
        SendAddressConfirmationLinkAction::run($person, $colleague);
    })->toThrow(AuthorizationException::class);
    Notification::assertNothingSent();
});
