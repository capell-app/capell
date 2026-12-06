<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\RecordHeading;

use Capell\Core\Models\Layout;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Override;

/** An application-style resource with no Capell heading code, as a site's own Filament resources are. */
final class PlainLayoutResource extends Resource
{
    protected static ?string $model = Layout::class;

    protected static ?string $recordTitleAttribute = 'name';

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    /** @param  array<string, mixed>  $parameters */
    #[Override]
    public static function getUrl(?string $name = null, array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        $record = $parameters['record'] ?? null;

        return sprintf('/plain-layouts/%s/%s', $record instanceof Model ? $record->getRouteKey() : 'index', $name ?? 'index');
    }
}
