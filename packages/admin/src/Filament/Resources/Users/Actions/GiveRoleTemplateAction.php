<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Actions;

use Capell\Admin\Actions\Users\ApplyRoleTemplateAction;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Users\Pages\RoleTemplates;
use Capell\Admin\Support\Users\SiteAccessFields;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Validation\ValidationException;

/** Gives the person being edited one of the three default roles on a site, in one step. */
final class GiveRoleTemplateAction
{
    public const string NAME = 'giveRoleTemplate';

    public static function make(): Action
    {
        return Action::make(self::NAME)
            ->label(__('capell-admin::role_presets.action.label'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('gray')
            ->modalHeading(fn (?Model $record): string => (string) __('capell-admin::role_presets.action.heading', ['name' => (string) $record?->getAttribute('name')]))
            ->modalDescription(__('capell-admin::role_presets.action.description'))
            ->visible(fn (?Model $record): bool => $record instanceof User && SiteAccessFields::mayGiveTo($record) && SiteAccessFields::siteOptions() !== [])
            ->extraModalFooterActions([
                Action::make('seeRoleTemplates')
                    ->label(__('capell-admin::role_presets.action.see_all'))
                    ->link()
                    ->url(fn (): string => RoleTemplates::getUrl(), shouldOpenInNewTab: true),
            ])
            ->schema([
                Radio::make('role')
                    ->label(__('capell-admin::role_presets.action.role'))
                    ->options(self::roleOptions())
                    ->descriptions(self::roleDescriptions())
                    ->required(),
                Select::make('site_id')
                    ->label(__('capell-admin::role_presets.action.site'))
                    ->options(fn (): array => SiteAccessFields::siteOptions())
                    ->required(),
            ])
            ->action(function (array $data, ?Model $record): void {
                $actor = auth()->user();
                $role = RolePreset::tryFrom((string) ($data['role'] ?? ''));
                $site = SiteAccess::current()->site((int) ($data['site_id'] ?? 0), fallbackToDefault: false);

                if (! $actor instanceof User || ! $record instanceof User || ! $role instanceof RolePreset || ! $site instanceof Site) {
                    return;
                }

                try {
                    ApplyRoleTemplateAction::run($actor, $record, $role, $site);
                } catch (AuthorizationException|ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title((string) __('capell-admin::role_presets.action.refused'))
                        ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode(' ') : (string) __('capell-admin::site_permissions.user_not_available'))
                        ->send();

                    return;
                }

                Notification::make()->success()->title((string) __('capell-admin::role_presets.action.given'))->send();
            });
    }

    /** @return array<string, string> */
    private static function roleOptions(): array
    {
        $options = [];

        foreach (RolePreset::cases() as $role) {
            $options[$role->value] = $role->label();
        }

        return $options;
    }

    /** @return array<string, string> */
    private static function roleDescriptions(): array
    {
        $descriptions = [];

        foreach (RolePreset::cases() as $role) {
            $descriptions[$role->value] = $role->description();
        }

        return $descriptions;
    }
}
