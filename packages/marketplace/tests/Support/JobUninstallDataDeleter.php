<?php

declare(strict_types=1);

namespace Capell\Marketplace\Tests\Support;

use Capell\Core\Contracts\Extensions\DeletesExtensionData;
use Capell\Core\Data\PackageData;
use Override;
use RuntimeException;

final class JobUninstallDataDeleter implements DeletesExtensionData
{
    /** @var list<string> */
    public static array $deletedPackages = [];

    /** Thrown after some of the data is gone, as when a second table is locked. */
    public static ?string $failsHalfWay = null;

    public static function reset(): void
    {
        self::$deletedPackages = [];
        self::$failsHalfWay = null;
    }

    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '1.0';
    }

    #[Override]
    public function deleteExtensionData(PackageData $package): void
    {
        self::$deletedPackages[] = $package->name;

        throw_if(self::$failsHalfWay !== null, RuntimeException::class, (string) self::$failsHalfWay);
    }
}
