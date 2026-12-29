<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

enum AdminNotificationGroupEnum: string
{
    case PackageOperations = 'package_operations';
    case SlowPages = 'slow_pages';

    public function label(): string
    {
        return match ($this) {
            self::PackageOperations => (string) __('capell-admin::notification_groups.package_operations.label'),
            self::SlowPages => (string) __('capell-admin::notification_groups.slow_pages.label'),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::PackageOperations => (string) __('capell-admin::notification_groups.package_operations.description'),
            self::SlowPages => (string) __('capell-admin::notification_groups.slow_pages.description'),
        };
    }
}
