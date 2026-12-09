<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Pages;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Users\Actions\InviteUserHeaderAction;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Filament\Resources\Pages\ListRecords;
use Override;

class ListUsers extends ListRecords
{
    use HasPrimaryHeaderAction;

    /** @return class-string<UserResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<UserResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::User);

        return $resource;
    }

    #[Override]
    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    #[Override]
    protected function getActions(): array
    {
        return [
            InviteUserHeaderAction::make(),
            CreateAction::make(),
        ];
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        return ListKit::headerWidgets(static::getResource());
    }
}
