<?php

declare(strict_types=1);

use Capell\Admin\Actions\CheckForUpdatesAction;
use Capell\Admin\Actions\Extensions\BuildExtensionOperationsSummaryAction;
use Capell\Admin\Actions\ListExtensionManagementEntriesAction;
use Capell\Admin\Actions\Upgrade\SendUpgradeNotificationEmailAction;
use Capell\Admin\Console\Commands\SendUpgradeSummaryNotificationCommand;
use Capell\Admin\Data\Extensions\ExtensionOperationsSummaryData;
use Capell\Admin\Data\Themes\ThemeInstallIntentCardData;
use Capell\Admin\Data\Upgrade\UpgradeSummaryData;
use Capell\Admin\Events\ServingAdmin;
use Capell\Admin\Filament\Resources\Sites\Schemas\DefaultSiteForm;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionStatsOverviewFilamentWidget;
use Capell\Admin\Models\FailedJob;
use Capell\Admin\Notifications\UpgradeSummaryNotification;
use Capell\Admin\Support\Dashboard\DefaultSiteStatsDataProvider;
use Capell\Core\Models\Page;
use Carbon\CarbonImmutable;
use Filament\Events\ServingFilament;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Livewire;

require_once dirname(__DIR__, 5) . '/tests/Support/DomQuery.php';

afterEach(function (): void {
    SupportAutoInjectedAssets::$forceAssetInjection = false;
});

it('runs update checks before sending upgrade summary notification emails', function (): void {
    $checkUpdates = bindFakeAction(CheckForUpdatesAction::class);
    $sendEmail = bindFakeAction(SendUpgradeNotificationEmailAction::class, 3);

    $exitCode = Artisan::call(SendUpgradeSummaryNotificationCommand::class);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('Sent 3 upgrade summary notification email(s).')
        ->and($checkUpdates->called)->toBeTrue()
        ->and($sendEmail->called)->toBeTrue();
});

it('counts the published pages of the period asked for in the default site stats', function (): void {
    test()->actingAsAdmin();
    Page::factory()->published(CarbonImmutable::now()->subDays(20))->createOne();
    Page::factory()->published(CarbonImmutable::now()->subDay())->createOne();

    $provider = new DefaultSiteStatsDataProvider;

    expect($provider->build('this_week')->publishedCount)->toBe(1)
        ->and($provider->build('last_30_days')->publishedCount)->toBe(2);
});

it('uses the configured queue failed job table name', function (): void {
    config(['queue.failed.table' => 'custom_failed_jobs']);

    expect((new FailedJob)->getTable())->toBe('custom_failed_jobs');
});

it('forces livewire asset injection while serving admin pages', function (): void {
    SupportAutoInjectedAssets::$forceAssetInjection = false;
    Event::fake([ServingAdmin::class]);

    event(new ServingFilament);

    expect(SupportAutoInjectedAssets::$forceAssetInjection)->toBeTrue();
    Event::assertDispatched(ServingAdmin::class);
});

it('asks for the name, address, languages, theme and AI choices of a new default site', function (): void {
    $components = collect(DefaultSiteForm::configure(Schema::make()->operation('create'))->getComponents());
    $fields = $components->filter(static fn (mixed $component): bool => $component instanceof Field);
    $sections = $components->filter(static fn (mixed $component): bool => $component instanceof Section);

    expect($fields->map(filamentObjectName(...))->all())
        ->toContain('name', 'url', 'theme_id', 'meta.ai_disclosure', 'meta.ai_notice')
        ->and($sections->map(static fn (Section $section): mixed => $section->getHeading())->all())
        ->toContain(__('capell-admin::form.languages'));
});

it('normalises marketplace theme install intent cards for the admin catalogue', function (): void {
    $card = ThemeInstallIntentCardData::fromIntent((object) [
        'extension_name' => ' Campaign Studio ',
        'composer_command' => ' composer require vendor/campaign-studio ',
        'metadata' => [
            'description' => ' Launch-ready editorial theme ',
            'image_url' => ' https://cdn.example.test/theme.jpg ',
        ],
    ]);

    $fallback = ThemeInstallIntentCardData::fromIntent((object) [
        'extension_name' => ' ',
        'composer_command' => null,
        'metadata' => [
            'description' => ' ',
            'image_url' => 123,
        ],
    ]);

    expect($card->title)->toBe('Campaign Studio')
        ->and($card->description)->toBe('Launch-ready editorial theme')
        ->and($card->composerCommand)->toBe('composer require vendor/campaign-studio')
        ->and($card->imageUrl)->toBe('https://cdn.example.test/theme.jpg')
        ->and($fallback->title)->toBe('')
        ->and($fallback->description)->toBe((string) __('capell-admin::table.theme_no_description'))
        ->and($fallback->composerCommand)->toBe('')
        ->and($fallback->imageUrl)->toBeNull();
});

it('builds the upgrade summary notification mail from the advisory summary', function (): void {
    config(['app.url' => 'https://admin.example.test']);

    $notification = new UpgradeSummaryNotification(new UpgradeSummaryData(
        securityCount: 2,
        bugfixCount: 1,
        featureCount: 1,
        majorCount: 0,
        updateCount: 2,
        totalCount: 4,
        maxVersionsBehind: 3,
        navigationBadge: '3 behind',
        navigationBadgeColor: 'danger',
        notices: [],
    ));

    $mail = $notification->toMail(new stdClass);

    expect($notification->via(new stdClass))->toBe(['mail'])
        ->and($mail->subject)->toBe((string) __('capell-admin::notification.upgrade_summary_subject'))
        ->and($mail->greeting)->toBe((string) __('capell-admin::notification.upgrade_summary_greeting'))
        ->and(implode("\n", $mail->introLines))->toContain('3')
        ->and(implode("\n", $mail->introLines))->toContain('2')
        ->and($mail->actionText)->toBe((string) __('capell-admin::notification.upgrade_summary_cta'))
        ->and($mail->actionUrl)->not->toBe('')
        ->and($mail->outroLines)->toContain((string) __('capell-admin::notification.upgrade_summary_footer'));
});

it('renders extension operation stats from the summary action', function (): void {
    $summary = new ExtensionOperationsSummaryData(
        needsAttentionCount: 2,
        blockedCount: 1,
        updatesCount: 3,
        unhealthyCount: 2,
        installedCount: 8,
        uninstalledCount: 5,
        availableCount: 13,
        packages: [],
        alerts: [],
    );

    test()->actingAsAdmin();
    bindFakeAction(BuildExtensionOperationsSummaryAction::class, $summary);
    bindFakeAction(ListExtensionManagementEntriesAction::class, []);

    $tiles = static fn (): array => array_map(
        static fn (DOMElement $tile): string => trim((string) preg_replace('/\s+/', ' ', domText($tile))),
        domElements(
            domXPath(Livewire::test(ExtensionStatsOverviewFilamentWidget::class)->html()),
            '//*[contains(concat(" ", @class, " "), " capell-extension-stat ")]',
        ),
    );

    // Only what needs acting on gets a count: no installed or available tiles, and no updates tile at zero.
    expect($tiles())->toHaveCount(1)
        ->and($tiles()[0])->toStartWith(__('capell-admin::generic.extension_operations_tab_needs_attention') . ' 2 ');

    bindFakeAction(BuildExtensionOperationsSummaryAction::class, new ExtensionOperationsSummaryData(
        needsAttentionCount: 0,
        blockedCount: 0,
        updatesCount: 0,
        unhealthyCount: 0,
        installedCount: 0,
        uninstalledCount: 0,
        availableCount: 0,
        packages: [],
        alerts: [],
    ));

    expect($tiles())->toBe([]);
});
