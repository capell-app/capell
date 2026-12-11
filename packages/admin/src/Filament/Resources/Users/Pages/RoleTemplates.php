<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Pages;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Override;

/** Says in plain words what each of the three default roles lets a person do. */
class RoleTemplates extends Page
{
    protected string $view = 'capell-admin::filament.resources.users.role-templates';

    /** @return class-string<UserResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<UserResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::User);

        return $resource;
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return (string) __('capell-admin::role_presets.page_title');
    }

    /**
     * @return list<array{label: string, summary: string, can: list<string>, cannot: list<string>}>
     */
    public function roles(): array
    {
        return array_map(static fn (RolePreset $role): array => [
            'label' => $role->label(),
            'summary' => $role->description(),
            'can' => $role->canDo(),
            'cannot' => $role->cannotDo(),
        ], RolePreset::cases());
    }
}
