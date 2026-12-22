<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Override;

/** A package's screen in the menu. Its badge runs a query, as Filament's own example badges do. */
class PackageScreen extends Page
{
    protected static bool $shouldRegisterNavigation = true;

    #[Override]
    public static function getNavigationLabel(): string
    {
        return str(class_basename(static::class))->headline()->toString();
    }

    #[Override]
    public static function getNavigationBadge(): ?string
    {
        return (string) (new \Capell\Core\Models\Page)->newQuery()->count();
    }

    /** @param array<mixed> $parameters */
    #[Override]
    public static function getUrl(array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        return url('/admin/' . static::getSlug());
    }

    #[Override]
    public static function getSlug(?Panel $panel = null): string
    {
        return str(class_basename(static::class))->kebab()->toString();
    }
}
