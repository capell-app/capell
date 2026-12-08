<?php

declare(strict_types=1);

namespace Acme\HostPanel;

use Acme\HostPanel\HostUserResource\ListHostUsers;
use Capell\Tests\Fixtures\Models\User;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;
use UnitEnum;

/** One of the host's own resources, with no default sort of its own. */
final class HostUserResource extends Resource
{
    public const string LABEL = 'Acme accounts';

    public const string GROUP = 'Acme administration';

    protected static ?string $model = User::class;

    protected static ?string $slug = 'acme-accounts';

    protected static ?string $navigationLabel = self::LABEL;

    protected static string|UnitEnum|null $navigationGroup = self::GROUP;

    #[Override]
    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name'),
            TextColumn::make('email'),
        ]);
    }

    #[Override]
    public static function canAccess(): bool
    {
        return auth()->check();
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListHostUsers::route('/'),
        ];
    }
}
