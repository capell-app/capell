<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Bridges;

use Capell\Admin\Actions\Notifications\ListAdminNotificationSubscriptionStateAction;
use Capell\Admin\Actions\Notifications\SaveAdminNotificationSubscriptionsAction;
use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Data\Notifications\NotificationChoiceData;
use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Enums\UserSchemaHookEnum;
use Capell\Admin\Filament\Pages\MyNotificationsPage;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationRules;
use Capell\Core\Support\TableName;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema as SchemaFacade;
use Override;

/**
 * A yes or no for each notification group on somebody's account, for whoever may edit that account. People choose for
 * themselves, channel by channel, on their own Notifications screen.
 */
final class AdminNotificationPreferencesUserResourceBridge extends AbstractUserResourceBridge
{
    private const string FIELD = 'admin_notification_subscriptions';

    #[Override]
    public function extendComponentsForHook(Schema $schema, UserSchemaHookEnum $hook, UserSchemaContextData $context): array
    {
        $person = $context->record;

        if ($hook !== UserSchemaHookEnum::AfterRoles || ! $person instanceof Model) {
            return [];
        }

        if (! SchemaFacade::hasTable(TableName::resolve('capell_admin_notification_subscriptions'))) {
            return [];
        }

        if ($this->isOwn($person)) {
            return [
                Section::make(__('capell-admin::notification_preferences.heading'))
                    ->description(__('capell-admin::notification_preferences.own_description'))
                    ->headerActions([
                        Action::make('openMyNotifications')
                            ->label(__('capell-admin::notification_preferences.open_own'))
                            ->color('gray')
                            ->url(static fn (): string => MyNotificationsPage::getUrl()),
                    ])
                    ->columnSpanFull(),
            ];
        }

        if ($this->groupsFor($person) === []) {
            return [];
        }

        return [
            Section::make(__('capell-admin::notification_preferences.heading'))
                ->description(__('capell-admin::notification_preferences.description'))
                ->schema([
                    CheckboxList::make(self::FIELD)
                        ->label(__('capell-admin::notification_preferences.groups'))
                        ->options(fn (): array => array_map(static fn (AdminNotificationGroupData $group): string => $group->label, $this->groupsFor($person)))
                        ->descriptions(fn (): array => array_map(static fn (AdminNotificationGroupData $group): string => $group->description, $this->groupsFor($person)))
                        // The form is filled from the account's columns, and this is not one of them.
                        ->afterStateHydrated(static function (CheckboxList $component) use ($person): void {
                            $component->state(ListAdminNotificationSubscriptionStateAction::run($person));
                        })
                        ->columns()
                        ->dehydrated(),
                ])
                ->columnSpanFull(),
        ];
    }

    #[Override]
    public function mutateDataBeforeSave(Model $record, array $data): array
    {
        if (! array_key_exists(self::FIELD, $data)) {
            return $data;
        }

        $ticked = is_array($data[self::FIELD]) ? array_values($data[self::FIELD]) : [];
        unset($data[self::FIELD]);

        if ($this->isOwn($record)) {
            return $data;
        }

        $offered = array_keys($this->groupsFor($record));
        $before = array_values(array_intersect($offered, ListAdminNotificationSubscriptionStateAction::run($record)));
        $ticked = array_values(array_intersect($offered, $ticked));

        // Whatever was left alone goes on following the person's role.
        SaveAdminNotificationSubscriptionsAction::run($record, $ticked, array_values([...array_diff($ticked, $before), ...array_diff($before, $ticked)]));

        return $data;
    }

    private function isOwn(Model $person): bool
    {
        $viewer = auth()->user();

        return $viewer instanceof Model && $viewer::class === $person::class && (string) $viewer->getKey() === (string) $person->getKey();
    }

    /**
     * What an administrator can switch for this person: what they may receive, and a group whose extension leaves the
     * decision to administrators.
     *
     * @return array<string, AdminNotificationGroupData>
     */
    private function groupsFor(Model $person): array
    {
        $rules = new NotificationRules;

        return array_filter(
            resolve(AdminNotificationGroupRegistry::class)->all(),
            static function (AdminNotificationGroupData $group) use ($rules, $person): bool {
                if ($group->mustBeSent || $group->onlyByChoice) {
                    return false;
                }

                $choice = $rules->choiceFor($person, $group);

                return $choice instanceof NotificationChoiceData
                    ? $choice->mayChange
                    : ! $group->canReceive instanceof Closure && $group->permission === null;
            },
        );
    }
}
