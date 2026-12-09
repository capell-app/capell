<?php

declare(strict_types=1);

namespace Capell\Admin\Enums\Reports;

/**
 * The slice of the shared findings store a report owns. A report replaces only its own category.
 */
enum ReportFindingCategory: string
{
    case PublishingReadiness = 'publishing_readiness';

    case AccessibilityReadiness = 'accessibility_readiness';

    case PackageReadiness = 'package_readiness';

    case PageSetup = 'page_setup';
}
