<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Actions;

use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Data\Users\UserInvitationData;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Support\Users\SiteAccessFields;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\HtmlString;

final class InviteUserHeaderAction
{
    public static function make(): Action
    {
        return Action::make('inviteUser')
            ->label(__('capell-admin::invitations.action.label'))
            ->icon(Heroicon::OutlinedEnvelope)
            ->modalHeading(__('capell-admin::invitations.action.heading'))
            ->modalDescription(__('capell-admin::invitations.action.description'))
            ->modalSubmitActionLabel(__('capell-admin::invitations.action.submit'))
            ->visible(fn (): bool => self::grantablePresets() !== [])
            ->schema([
                TextInput::make('name')
                    ->label(__('capell-admin::invitations.form.name'))
                    ->required()
                    ->maxLength(255),
                TextInput::make('email')
                    ->label(__('capell-admin::invitations.form.email'))
                    ->helperText(__('capell-admin::invitations.form.email_help'))
                    ->email()
                    ->required()
                    ->maxLength(255),
                Radio::make('preset')
                    ->label(__('capell-admin::invitations.form.preset'))
                    ->options(fn (): array => self::presetOptions())
                    ->descriptions(fn (): array => self::presetDescriptions())
                    ->default(fn (): ?string => self::grantablePresets()[0]->value ?? null)
                    ->in(fn (): array => array_keys(self::presetOptions()))
                    // The sites on offer can differ from role to role.
                    ->live(condition: fn (): bool => ! self::reachesEverySite())
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        // For someone who works on every site an empty field means all of them, so nothing is taken out.
                        if (! self::reachesEverySite()) {
                            $set('site_ids', self::startingSites($get('preset'), (array) $get('site_ids')));
                        }
                    })
                    ->required(),
                Select::make('site_ids')
                    ->label(__('capell-admin::invitations.form.sites'))
                    ->helperText(fn (): string => (string) (self::reachesEverySite() ? __('capell-admin::invitations.form.sites_help') : __('capell-admin::invitations.form.own_sites_help')))
                    ->options(fn (Get $get): array => self::siteOptions($get('preset')))
                    ->multiple()
                    ->default(fn (): array => self::startingSites(self::grantablePresets()[0]->value ?? null))
                    ->in(fn (Get $get): array => array_keys(self::siteOptions($get('preset'))))
                    ->placeholder(fn (): string => (string) (self::reachesEverySite() ? __('capell-admin::invitations.form.sites_placeholder') : __('capell-admin::invitations.form.own_sites_placeholder')))
                    ->required(fn (): bool => ! self::reachesEverySite())
                    ->visible(fn (): bool => ! self::reachesEverySite() || SiteAccessFields::siteOptions() !== []),
            ])
            ->action(function (array $data): void {
                $actor = self::actor();

                if (! $actor instanceof Authenticatable) {
                    return;
                }

                $invitation = UserInvitationData::fromForm($data);

                InviteUserAction::run($invitation, $actor);

                Notification::make()
                    ->title(__('capell-admin::invitations.action.sent_title'))
                    ->body(__('capell-admin::invitations.action.sent_body', [
                        'email' => $invitation->email,
                        'days' => InvitationPasswordBroker::expiresInDays(),
                    ]))
                    ->success()
                    ->send();
            });
    }

    /**
     * @return list<RolePreset>
     */
    private static function grantablePresets(): array
    {
        $actor = self::actor();

        if (! $actor instanceof Authenticatable) {
            return [];
        }

        return array_map(RolePreset::from(...), AccountQuestionMemo::remember('presets-to-invite-with', [$actor], [], static fn (): array => array_map(
            static fn (RolePreset $preset): string => $preset->value,
            InviteUserAction::grantablePresets($actor),
        )));
    }

    private static function reachesEverySite(): bool
    {
        $actor = self::actor();

        return $actor instanceof Authenticatable && InviteUserAction::reachesEverySite($actor);
    }

    /**
     * The sites to choose from. Someone who does not work on every site sees only those they
     * administer and can give the chosen role on. The invitation itself checks both again.
     *
     * @return array<int, string>
     */
    private static function siteOptions(mixed $preset): array
    {
        if (self::reachesEverySite()) {
            return SiteAccessFields::siteOptions();
        }

        $actor = self::actor();
        $preset = is_string($preset) ? RolePreset::tryFrom($preset) : null;

        return $actor instanceof Authenticatable && $preset instanceof RolePreset
            ? AccountQuestionMemo::remember('sites-to-invite-to', [$actor], [$preset->value], static fn (): array => InviteUserAction::siteOptionsFor($actor, $preset))
            : [];
    }

    /**
     * What the sites field holds when the form opens or the role changes: the choices that still
     * apply, or the only site there is. Someone who works on every site starts with none, which means all.
     *
     * @param  array<array-key, mixed>  $chosen
     * @return list<int>
     */
    private static function startingSites(mixed $preset, array $chosen = []): array
    {
        $siteIds = array_keys(self::siteOptions($preset));

        if (count($siteIds) === 1 && ! self::reachesEverySite()) {
            return $siteIds;
        }

        return array_values(array_intersect($siteIds, array_map(intval(...), array_filter($chosen, is_numeric(...)))));
    }

    /**
     * @return array<string, string>
     */
    private static function presetOptions(): array
    {
        $options = [];

        foreach (self::grantablePresets() as $preset) {
            $options[$preset->value] = $preset->label();
        }

        return $options;
    }

    /**
     * @return array<string, HtmlString>
     */
    private static function presetDescriptions(): array
    {
        $descriptions = [];

        foreach (self::grantablePresets() as $preset) {
            // One line per role; the full lists open only for someone who asks.
            $descriptions[$preset->value] = new HtmlString(
                '<span class="block">' . e($preset->description()) . '</span>'
                . '<details class="mt-1" data-role-details="' . e($preset->value) . '">'
                . '<summary class="cursor-pointer text-primary-600 dark:text-primary-400">' . e(__('capell-admin::invitations.form.see_what_they_can_do')) . '</summary>'
                . self::list(__('capell-admin::role_presets.can_heading'), $preset->canDo())
                . self::list(__('capell-admin::role_presets.cannot_heading'), $preset->cannotDo())
                . '</details>',
            );
        }

        return $descriptions;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function list(string $heading, array $lines): string
    {
        $items = implode('', array_map(
            static fn (string $line): string => '<li>' . e($line) . '</li>',
            $lines,
        ));

        return '<span class="mt-2 block font-medium">' . e($heading) . '</span>'
            . '<ul class="list-disc ps-5">' . $items . '</ul>';
    }

    private static function actor(): ?Authenticatable
    {
        $user = auth()->user();

        return $user instanceof Authenticatable ? $user : null;
    }
}
