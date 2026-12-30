<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Http\Middleware\RequireSamePersonAsPage;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/** @return string The address a form of this person asks once their sign-in has ended. */
function addressAskedByForm(): string
{
    $site = Site::factory()->hasSiteDomains()->createOne();
    $html = test()->get(EditSite::getUrl(['record' => $site]))->assertOk()->getContent();

    preg_match('/data-check="([^"]+)"/', (string) $html, $address);

    return html_entity_decode($address[1] ?? '');
}

it('gives the token of the new session to the person who opened the form', function (): void {
    test()->actingAsAdmin();
    $person = test()->authenticatedUser();
    $address = addressAskedByForm();

    Auth::logout();
    test()->getJson($address)->assertOk()->assertExactJson(['state' => 'out', 'token' => null]);

    test()->actingAs($person);
    $answer = test()->getJson($address)->assertOk()->assertJsonPath('state', 'again');

    expect($answer->json('token'))->toBe(session()->token())->not->toBeEmpty()
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store');
});

it('gives nothing to somebody else', function (): void {
    test()->actingAsAdmin();
    $address = addressAskedByForm();

    test()->actingAsAdmin();

    test()->getJson($address)->assertOk()->assertExactJson(['state' => 'other', 'token' => null]);
    test()->getJson(Str::before($address, '?'))->assertOk()->assertJsonPath('token', null);
});

it('puts the message on every screen for whoever is signed in, and on no other', function (): void {
    test()->get((string) filament()->getCurrentOrDefaultPanel()?->getLoginUrl())->assertOk()->assertDontSee('data-capell-signed-out', false);

    test()->actingAsAdmin();

    test()->get(ExtensionsPage::getUrl())->assertOk()
        ->assertSee('data-capell-signed-out', false)
        ->assertSee(__('capell-admin::message.signed_out'));
});

it('saves nothing in the name of somebody who signed in after the form was opened', function (): void {
    test()->actingAsAdmin();
    $opener = test()->authenticatedUser();
    $site = Site::factory()->hasSiteDomains()->createOne(['name' => 'Before']);
    $html = (string) test()->get(EditSite::getUrl(['record' => $site]))->assertOk()->getContent();
    preg_match('/data-check="([^"]+)"/', $html, $address);
    parse_str((string) parse_url(html_entity_decode($address[1] ?? ''), PHP_URL_QUERY), $asked);
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $snapshots);
    $form = Arr::first(
        array_map(html_entity_decode(...), $snapshots[1]),
        static fn (string $snapshot): bool => data_get(json_decode($snapshot, true), 'data.data.0.name') === 'Before',
    );
    $save = fn (): TestResponse => $this->postJson(Livewire::getUpdateUri(), [
        '_token' => csrf_token(),
        'components' => [['snapshot' => $form, 'updates' => ['data.name' => 'Typed'], 'calls' => [['path' => '', 'method' => 'save', 'params' => []]]]],
    ], ['X-Livewire' => '1', RequireSamePersonAsPage::HEADER => $asked['person'] ?? '']);

    test()->actingAsAdmin();
    $save()->assertStatus(419);
    expect($site->refresh()->name)->toBe('Before');

    test()->actingAs($opener);
    $save()->assertOk();
    expect($site->refresh()->name)->toBe('Typed');
});
