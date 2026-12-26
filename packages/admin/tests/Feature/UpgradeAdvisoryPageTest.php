<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\UpgradePage;
use Capell\Admin\Tests\Support\MarketplaceUpdateAdvisorySnapshotTable;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Testing\Http\FakeHostAddressResolver;
use Capell\Marketplace\Actions\CheckForUpdatesAction;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

it('shows update and advisory notices in the upgrade center', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'heartbeat',
        'checked_at' => now(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([
            [
                'composer_name' => 'capell-app/blog',
                'title' => 'Blog 1.5.0 is available',
                'summary' => 'Blog 1.5.0 contains editor fixes and moderation improvements.',
                'installed_version' => '1.4.0',
                'recommended_version' => '1.5.0',
                'severity' => 'low',
                'release_notes_url' => 'https://capell.test/releases/blog-1-5-0',
            ],
        ], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([
            [
                'id' => 'CAPELL-2026-001',
                'type' => 'security',
                'severity' => 'critical',
                'title' => 'Critical blog editor patch',
                'summary' => 'Upgrade the blog editor package to close the editor bypass.',
                'affected_packages' => [
                    [
                        'composer_name' => 'capell-app/blog',
                        'installed_version' => '1.4.0',
                        'fixed_version' => '1.5.0',
                    ],
                ],
                'release_notes_url' => 'https://capell.test/releases/blog-security-patch',
                'upgrade_guide_url' => 'https://capell.test/guides/blog-security-patch',
            ],
            [
                'id' => 'CAPELL-BUG-2026-002',
                'type' => 'bug',
                'severity' => 'medium',
                'title' => 'Blog image upload patch',
                'summary' => 'Fixes failed uploads for larger blog images.',
                'affected_packages' => [
                    [
                        'composer_name' => 'capell-app/blog',
                        'installed_version' => '1.4.0',
                        'fixed_version' => '1.5.0',
                    ],
                ],
                'release_notes_url' => 'https://capell.test/releases/blog-upload-patch',
            ],
        ], JSON_THROW_ON_ERROR),
        'metadata' => json_encode(['response_id' => 'heartbeat-response-123'], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    get(UpgradePage::getUrl())
        ->assertOk()
        ->assertSeeText(__('capell-admin::button.check_now'))
        ->assertSeeText(__('capell-admin::generic.updates_to_review'))
        ->assertSeeText('Critical blog editor patch')
        ->assertSeeText('Upgrade the blog editor package to close the editor bypass.')
        ->assertSeeText('Blog image upload patch')
        ->assertSeeText('Fixes failed uploads for larger blog images.')
        ->assertSeeText('Blog 1.5.0 is available')
        ->assertSeeText('Blog 1.5.0 contains editor fixes and moderation improvements.')
        ->assertSeeText('capell-app/blog')
        ->assertSeeText('1.4.0')
        ->assertSeeText('1.5.0')
        ->assertSeeText(__('capell-admin::generic.estimated_impact'))
        ->assertSeeText(__('capell-admin::generic.release_notes'))
        ->assertSeeText(__('capell-admin::generic.upgrade_guide'))
        ->assertSee('href="https://docs.capell.app/core/operations/upgrading/"', false);
});

it('offers no check when the server configuration turns it off, and says so', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');
    config(['capell-admin.upgrades.api_enabled' => false]);

    Livewire::test(UpgradePage::class)
        ->assertActionHidden('checkForUpdates')
        ->assertSee(__('capell-admin::generic.update_check_off_configured'))
        ->assertDontSee(__('capell-admin::button.check_now'));
});

it('renders no link for a stored snapshot URL that is not an absolute https URL', function (string $url): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'heartbeat',
        'checked_at' => now(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([[
            'composer_name' => 'capell-app/blog',
            'title' => 'Blog 1.5.0 is available',
            'severity' => 'low',
            'release_notes_url' => $url,
            'upgrade_guide_url' => $url,
        ]], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([[
            'id' => 'CAPELL-2026-009',
            'type' => 'security',
            'severity' => 'critical',
            'title' => 'Stored pre-fix advisory',
            'release_notes_url' => $url,
            'upgrade_guide_url' => $url,
        ]], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    get(UpgradePage::getUrl())
        ->assertOk()
        ->assertSeeText('Stored pre-fix advisory')
        ->assertDontSee($url, false)
        ->assertDontSeeText(__('capell-admin::generic.release_notes'))
        ->assertDontSeeText(__('capell-admin::generic.upgrade_guide'));
})->with([
    'script' => 'javascript:alert(1)',
    'data document' => 'data:text/html,<script>alert(1)</script>',
    'plain http' => 'http://capell.test/releases/blog',
    'scheme relative' => '//capell.test/releases/blog',
]);

it('dismisses normal update notices without hiding persistent security advisories', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'heartbeat',
        'checked_at' => now(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([
            [
                'notice_id' => 'update-capell-app-blog-1.5.0',
                'composer_name' => 'capell-app/blog',
                'title' => 'Blog 1.5.0 is available',
                'summary' => 'Blog 1.5.0 contains editor fixes.',
                'installed_version' => '1.4.0',
                'recommended_version' => '1.5.0',
                'severity' => 'low',
            ],
        ], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([
            [
                'notice_id' => 'CAPELL-SA-2026-001',
                'type' => 'security',
                'severity' => 'critical',
                'title' => 'Critical blog editor patch',
                'summary' => 'Upgrade the blog editor package.',
            ],
        ], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Livewire::test(UpgradePage::class)
        ->assertSee('Blog 1.5.0 is available')
        ->assertSee('Critical blog editor patch')
        ->call('dismissNotice', 'update-capell-app-blog-1.5.0')
        ->assertNotified(__('capell-admin::message.update_notice_dismissed'))
        ->assertDontSee('Blog 1.5.0 is available')
        ->assertSee('Critical blog editor patch');

    expect(DB::table('marketplace_update_notice_dismissals')
        ->where('user_id', auth()->id())
        ->where('notice_id', 'update-capell-app-blog-1.5.0')
        ->exists())->toBeTrue();
});

it('asks before the first look at the public package list, and looks once when the button is pressed', function (): void {
    FakeHostAddressResolver::bind();
    MarketplaceUpdateAdvisorySnapshotTable::ensure(truncate: true);
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');
    Http::fake(['repo.packagist.org/*' => Http::response(['packages' => []])]);
    $marketplaceCheck = bindFakeAction(CheckForUpdatesAction::class, false);

    $page = Livewire::test(UpgradePage::class)
        ->assertSee(__('capell-admin::generic.update_check_off'))
        ->mountAction('checkForUpdates')
        ->assertActionMounted('checkForUpdates');

    expect($page->instance()->getMountedAction()?->getModalDescription())->toBe(__('capell-admin::generic.update_check_consent'));
    Http::assertNothingSent();

    $page->callMountedAction()->assertNotified(__('capell-admin::message.update_check_complete'));

    expect(DB::table('marketplace_update_advisory_snapshots')->where('source', 'packagist')->exists())->toBeTrue()
        ->and($marketplaceCheck->called)->toBeFalse();
});

it('does not ask again on a site whose owner has turned the check on', function (): void {
    FakeHostAddressResolver::bind();
    config(['capell-admin.upgrades.api_enabled' => true]);
    MarketplaceUpdateAdvisorySnapshotTable::ensure(truncate: true);
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');
    Http::fake(['repo.packagist.org/*' => Http::response('', 503)]);

    Livewire::test(UpgradePage::class)
        ->assertDontSee(__('capell-admin::generic.update_check_off'))
        ->mountAction('checkForUpdates')
        ->assertNotified(__('capell-admin::message.update_check_failed'));

    expect(DB::table('marketplace_update_advisory_snapshots')->exists())->toBeFalse();
});

it('shows the releases behind count in the upgrade navigation badge', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now()->addMinute(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([
            [
                'notice_id' => 'capell-4-4-0',
                'composer_name' => 'capell-app/capell',
                'installed_version' => '4.2.0',
                'recommended_version' => '4.4.0',
                'severity' => 'low',
                'type' => 'feature',
            ],
        ], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    config(['capell-admin.upgrades.danger_threshold' => 3]);

    expect(UpgradePage::getNavigationBadge())->toBe('2 behind')
        ->and(UpgradePage::getNavigationBadgeColor())->toBe('warning');
});

it('summarises mixed upgrade notices and derives operator commands', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([
            [
                'notice_id' => 'capell-major',
                'composer_name' => 'capell-app/capell',
                'installed_version' => '4.2.0',
                'recommended_version' => '5.0.0',
                'severity' => 'low',
            ],
            [
                'notice_id' => 'package-feature',
                'package' => 'capell-app/blog',
                'current_version' => '1.4.0',
                'latest_version' => '1.6.0',
                'release_type' => 'feature',
                'affected_packages' => [
                    [
                        'composer_name' => 'capell-app/media',
                        'installed_version' => '2.0.0',
                        'fixed_version' => '2.1.0',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([
            [
                'notice_id' => 'security-high',
                'type' => 'security',
                'release_type' => 'feature',
                'severity' => 'high',
                'affected_packages' => [
                    [
                        'composer_name' => 'capell-app/blog',
                        'installed_version' => '1.4.0',
                        'fixed_version' => '1.6.0',
                    ],
                ],
            ],
            [
                'notice_id' => 'bug-medium',
                'type' => 'bug',
                'release_type' => 'feature',
                'severity' => 'medium',
                'fixed_versions' => [
                    'capell-app/forms' => '3.2.0',
                    'capell-app/search' => '2.4.1',
                ],
            ],
        ], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $page = new UpgradePage;
    $packageFeatureNotice = $page->updateNotices()[1];
    $securityNotice = $page->securityAdvisories()[0];
    $bugNotice = $page->bugAdvisories()[0];

    expect($page->latestAdvisorySnapshot()?->capell_version)->toBe('4.2.0')
        ->and($page->targetCapellVersion())->toBe('5.0.0')
        ->and($page->updateStatusHeadline())->toContain('5.0.0')
        ->and($page->updateSummaryCounts())->toMatchArray([
            'security' => 1,
            'bugfix' => 1,
            'feature' => 1,
            'major' => 1,
            'package' => 2,
            'total' => 4,
        ])
        ->and($page->noticeComposerNames($packageFeatureNotice))->toBe([
            'capell-app/blog',
            'capell-app/media',
        ])
        ->and($page->noticeComposerNamesLabel($packageFeatureNotice))->toBe('capell-app/blog, capell-app/media')
        ->and($page->noticeComposerCommand($packageFeatureNotice))->toBe("composer update 'capell-app/*' --with-all-dependencies")
        ->and($page->noticeVersionLine($packageFeatureNotice))->toBe(__('capell-admin::generic.current_to_target_version', [
            'current' => '1.4.0',
            'target' => '1.6.0',
        ]))
        ->and($page->noticeCanBeDismissed($packageFeatureNotice))->toBeTrue()
        ->and($page->noticeCanBeDismissed($securityNotice))->toBeFalse()
        ->and($page->noticeFixedVersionsLabel($bugNotice))->toBe('capell-app/forms: 3.2.0, capell-app/search: 2.4.1')
        ->and($page->noticeImpactLabel($securityNotice))->toBe(__('capell-admin::generic.impact_high'))
        ->and($page->noticeImpactLabel($bugNotice))->toBe(__('capell-admin::generic.impact_medium'))
        ->and($page->manualUpgradeCommand(dryRun: true))->toBe('php artisan capell:upgrade --force --no-clear-cache --dry-run');
});

it('uses safe fallback values for missing or malformed advisory data', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now(),
        'capell_version' => null,
        'updates' => json_encode('invalid', JSON_THROW_ON_ERROR),
        'advisories' => json_encode([
            [
                'id' => 'empty-fixed-versions',
                'type' => 'bug',
                'severity' => 'low',
                'fixed_versions' => ['', null],
            ],
        ], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $page = new UpgradePage;
    $noticeWithoutPackages = $page->bugAdvisories()[0];

    expect($page->latestAdvisorySnapshot()?->updates)->toBe([])
        ->and($page->updateNotices())->toBe([])
        ->and($page->targetCapellVersion())->toBe(__('capell-admin::generic.no_core_update_target'))
        ->and($page->updateStatusHeadline())->not->toContain(__('capell-admin::generic.unknown'))->not->toContain(__('capell-admin::generic.no_core_update_target'))
        ->and($page->updateDistanceLabel())->toBe(__('capell-admin::generic.update_distance_unknown'))
        ->and($page->noticeComposerNames($noticeWithoutPackages))->toBe([])
        ->and($page->noticeComposerNamesLabel($noticeWithoutPackages))->toBe(__('capell-admin::generic.unknown'))
        ->and($page->noticeComposerCommand($noticeWithoutPackages))->toBe(__('capell-admin::generic.unknown'))
        ->and($page->noticeInstalledVersion($noticeWithoutPackages))->toBe(__('capell-admin::generic.unknown'))
        ->and($page->noticeRecommendedVersion($noticeWithoutPackages))->toBe(__('capell-admin::generic.unknown'))
        ->and($page->noticeImpactLabel($noticeWithoutPackages))->toBe(__('capell-admin::generic.impact_low'));
});

it('reports a failed dismissal when the requested notice is not in the current snapshot', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Livewire::test(UpgradePage::class)
        ->call('dismissNotice', 'missing-notice')
        ->assertNotified(__('capell-admin::message.update_notice_dismiss_failed'));

    expect(DB::table('marketplace_update_notice_dismissals')->count())->toBe(0);
});

it('names the split Core version and does not claim no check has run once a check is recorded', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    // An installed site requires Core as capell-app/core; only this monorepo is installed as capell-app/capell.
    CapellCore::partialMock()
        ->shouldReceive('getInstalledPrettyVersion')
        ->andReturnUsing(fn (string $packageName): ?string => $packageName === 'capell-app/core' ? '4.3.0' : null);

    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now(),
        'capell_version' => null,
        'updates' => json_encode([], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Livewire::test(UpgradePage::class)
        ->assertSee(__('capell-admin::generic.update_status_up_to_date', ['current' => '4.3.0']))
        ->assertDontSee(__('capell-admin::generic.update_status_not_checked'));
});

it('says no update check has run until one is recorded, without claiming no newer version exists', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    Livewire::test(UpgradePage::class)
        ->assertSee(__('capell-admin::generic.update_status_not_checked'))
        ->assertDontSee('No newer version has been reported');
});

it('keeps saying a Core update is available after its notice is dismissed', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'capell-api',
        'checked_at' => now(),
        'capell_version' => '4.2.0',
        'updates' => json_encode([
            [
                'notice_id' => 'capell-core-4.3.0',
                'composer_name' => 'capell-app/core',
                'title' => 'Core 4.3.0 release',
                'installed_version' => '4.2.0',
                'recommended_version' => '4.3.0',
                'severity' => 'low',
            ],
        ], JSON_THROW_ON_ERROR),
        'advisories' => json_encode([], JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Livewire::test(UpgradePage::class)
        ->call('dismissNotice', 'capell-core-4.3.0')
        ->assertNotified(__('capell-admin::message.update_notice_dismissed'))
        ->assertDontSee('Core 4.3.0 release')
        ->assertSee('Capell 4.3.0 is available.')
        ->assertDontSee('No newer version has been reported');
});

it('shows one command that updates Core and every extension the page lists, and none when nothing is waiting', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo(Permission::findOrCreate('View:UpgradePage', 'web'));

    Livewire::test(UpgradePage::class)->assertDontSeeHtml('data-update-everything');

    $update = static fn (string $name): array => ['composer_name' => $name, 'title' => $name, 'installed_version' => '1.0.0', 'recommended_version' => '1.1.0'];
    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'heartbeat',
        'checked_at' => now(),
        'capell_version' => '1.0.0',
        'updates' => json_encode([$update('capell-app/core'), $update('capell-app/blog'), $update('vendor/reports')], JSON_THROW_ON_ERROR),
        'advisories' => '[]',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Livewire::test(UpgradePage::class)
        ->assertSee(__('capell-admin::generic.update_everything'))
        ->assertSee("composer update 'capell-app/*' vendor/reports --with-all-dependencies && php artisan capell:upgrade --force")
        ->assertSee('Make a backup of the database and the files first.')
        ->assertSee('Without one the command stops, and Core is not updated either.')
        ->assertSee('The command can finish and still leave an old version in place, without an error.');
});

it('keeps the server commands collapsed and says the new package versions are deployed first', function (): void {
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    ensureUpdateNoticeDismissalTable();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    $html = Livewire::test(UpgradePage::class)->html();

    expect($html)->toMatch('/<details(?![^>]*\bopen\b)[^>]*>\s*<summary[^>]*>\s*' . preg_quote(e(__('capell-admin::generic.manual_upgrade_command')), '/') . '/')
        ->and(__('capell-admin::generic.manual_upgrade_command_hint'))->toContain('Composer');
});

function ensureUpdateNoticeDismissalTable(): void
{
    if (! Schema::hasTable('users')) {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });
    }

    if (! Schema::hasTable('marketplace_update_notice_dismissals')) {
        Schema::create('marketplace_update_notice_dismissals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('notice_id');
            $table->timestamp('dismissed_until')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'notice_id']);
        });
    }

    DB::table('users')->insertOrIgnore(['id' => auth()->id()]);
}

it('gives one command that moves Core and the packages released beside it together', function (array $names, string $command): void {
    $notice = ['affected_packages' => array_map(static fn (string $name): array => ['composer_name' => $name], $names)];

    expect((new UpgradePage)->noticeComposerCommand($notice))->toBe($command);
})->with([
    'Core' => [['capell-app/core'], "composer update 'capell-app/*' --with-all-dependencies"],
    'Admin' => [['capell-app/admin'], "composer update 'capell-app/*' --with-all-dependencies"],
    'Core and an extension of another maker' => [['capell-app/core', 'vendor/reports'], "composer update 'capell-app/*' vendor/reports --with-all-dependencies"],
    'an extension' => [['capell-app/blog'], "composer update 'capell-app/*' --with-all-dependencies"],
    'an extension of another maker' => [['vendor/reports'], "composer update 'capell-app/*' vendor/reports --with-all-dependencies"],
    'a name that is no package name' => [['vendor/reports; reboot'], "composer update 'capell-app/*' --with-all-dependencies"],
]);
