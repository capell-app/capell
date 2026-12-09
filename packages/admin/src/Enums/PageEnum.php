<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Capell\Admin\Filament\Pages\AnalyticsDashboard;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\GuidedSetup;
use Capell\Admin\Filament\Pages\RecentlyDeletedPage;
use Capell\Admin\Filament\Pages\Reports\ReportsPage;
use Capell\Admin\Filament\Pages\SecurityPage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\SiteAdminMetricsPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Pages\SitemapPage;
use Capell\Admin\Filament\Pages\TranslationBoardPage;
use Capell\Admin\Filament\Pages\UpgradePage;

enum PageEnum: string
{
    case Analytics = AnalyticsDashboard::class;

    case DashboardTools = DashboardToolsPage::class;

    case Extension = ExtensionsPage::class;

    case GuidedSetup = GuidedSetup::class;

    case RecentlyDeleted = RecentlyDeletedPage::class;

    case Security = SecurityPage::class;

    case Reports = ReportsPage::class;

    case SiteHealth = SiteHealthPage::class;

    case SiteAdminMetrics = SiteAdminMetricsPage::class;

    case SettingsPage = SettingsPage::class;

    case SitemapPage = SitemapPage::class;

    case TranslationBoard = TranslationBoardPage::class;

    case UpgradePage = UpgradePage::class;

}
