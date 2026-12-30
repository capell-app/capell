<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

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
