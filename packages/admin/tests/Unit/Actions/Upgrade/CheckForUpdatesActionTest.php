<?php

declare(strict_types=1);

use Capell\Admin\Actions\CheckForUpdatesAction;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Support\MarketplaceUpdateAdvisorySnapshotTable;
use Capell\Core\Actions\Upgrade\ResolveInstalledComposerVersionsAction;
use Capell\Core\Testing\Http\FakeHostAddressResolver;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** @return array{packages: array<string, array<array{version: string}>>} */
function publicVersions(string $package, string ...$versions): array
{
    return ['packages' => [$package => array_map(static fn (string $version): array => ['version' => $version], $versions)]];
}

beforeEach(function (): void {
    FakeHostAddressResolver::bind();
    MarketplaceUpdateAdvisorySnapshotTable::ensure(truncate: true);
    config(['app.url' => 'https://customer.example', 'capell-admin.upgrades.api_enabled' => null]);
    bindFakeAction(ResolveInstalledComposerVersionsAction::class, [
        'capell-app/blog' => 'v1.4.0',
        'capell-app/core' => 'v1.0.99',
        'capell-app/private' => 'v2.0.0',
    ]);
    Http::fake([
        'repo.packagist.org/p2/capell-app/core.json' => Http::response(publicVersions('capell-app/core', 'v1.0.100', 'v1.0.99', 'dev-main', 'v2.0.0-beta1')),
        'repo.packagist.org/p2/capell-app/blog.json' => Http::response(publicVersions('capell-app/blog', 'v1.4.0', 'v1.3.0')),
        'repo.packagist.org/p2/capell-app/private.json' => Http::response('', 404),
    ]);
});

it('sends nothing at all until the owner has agreed, and claims nothing', function (): void {
    expect(CheckForUpdatesAction::run())->toBeFalse();

    artisanCommand('capell:admin-upgrade-summary-email')->assertSuccessful();

    Http::assertNothingSent();
    expect(DB::table('marketplace_update_advisory_snapshots')->exists())->toBeFalse();
});

it('sends nothing when the server configuration says off, also when somebody presses the button', function (): void {
    config(['capell-admin.upgrades.api_enabled' => false]);
    resolve(AdminSettings::class)->check_for_updates = true;

    expect(CheckForUpdatesAction::run(askedByPerson: true))->toBeFalse();

    Http::assertNothingSent();
    expect(DB::table('marketplace_update_advisory_snapshots')->exists())->toBeFalse();
});

it('keeps a choice made in the configuration', function (mixed $configured, bool $setting, bool $expected): void {
    config(['capell-admin.upgrades.api_enabled' => $configured]);
    resolve(AdminSettings::class)->check_for_updates = $setting;

    expect(CheckForUpdatesAction::isTurnedOn())->toBe($expected);
})->with([
    'on in the configuration' => ['true', false, true],
    'off in the configuration' => ['false', true, false],
    'on in Settings' => [null, true, true],
    'on in Settings, empty in the configuration' => ['', true, true],
]);

it('reads the newest public releases without naming the site', function (): void {
    resolve(AdminSettings::class)->check_for_updates = true;

    expect(CheckForUpdatesAction::run())->toBeTrue();

    $updates = json_decode((string) DB::table('marketplace_update_advisory_snapshots')->where('source', 'packagist')->value('updates'), true);

    expect($updates)->toHaveCount(1)
        ->and($updates[0])->toMatchArray(['composer_name' => 'capell-app/core', 'installed_version' => '1.0.99', 'recommended_version' => '1.0.100']);

    Http::assertSentCount(3);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET'
        || $request->body() !== ''
        || str_contains($request->url() . json_encode($request->headers()), 'customer.example')
        || str_contains($request->url(), '1.0.99'));
});

it('keeps a reported security problem in view until its package has moved on', function (): void {
    $advisory = static fn (string $version): array => [
        'notice_id' => 'blog-' . $version, 'type' => 'security', 'severity' => 'high', 'composer_name' => 'capell-app/blog', 'installed_version' => $version,
    ];
    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'marketplace',
        'checked_at' => now()->subHour(),
        'updates' => '[]',
        'advisories' => json_encode([$advisory('1.4.0'), $advisory('1.3.0')]),
        'metadata' => '[]',
    ]);

    CheckForUpdatesAction::run(askedByPerson: true);

    $kept = json_decode((string) DB::table('marketplace_update_advisory_snapshots')->where('source', 'packagist')->value('advisories'), true);

    expect(array_column($kept, 'notice_id'))->toBe(['blog-1.4.0']);
});

it('records nothing when the list does not answer for Core', function (): void {
    Http::swap(new Factory);
    Http::fake(['repo.packagist.org/*' => Http::response('', 503)]);

    expect(CheckForUpdatesAction::run(askedByPerson: true))->toBeFalse()
        ->and(DB::table('marketplace_update_advisory_snapshots')->exists())->toBeFalse();
});
