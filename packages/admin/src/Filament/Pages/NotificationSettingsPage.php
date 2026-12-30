<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\Notifications\SaveRoleNotificationDefaultAction;
use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Data\Notifications\NotificationChannelData;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Models\AdminNotificationRoleDefault;
use Capell\Admin\Notifications\ChannelTestNotification;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\Channels\SlackChannel;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Support\Notifications\NotificationChannelRegistry;
use Capell\Admin\Support\Notifications\NotificationRoles;
use Capell\Admin\Support\Notifications\NotificationRules;
use Capell\Admin\Support\Notifications\NotificationTicks;
use Capell\Admin\Support\Notifications\SlackConnection;
use Capell\Core\Contracts\Permissions\UserAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification as Notifications;
use Override;
use Throwable;

/**
 * What each role gets until a person chooses otherwise, and the connection to Slack. Both count on every site, so the
 * screen is for super admins.
 */
final class NotificationSettingsPage extends Page
{
    /** The role on the screen, by its key. */
    public string $role = '';

    /**
     * What is ticked, kept for each role somebody has looked at, so that another role does not lose it.
     *
     * @var array<string, array<string, array<string, bool>>> role => row => channel => ticked
     */
    public array $ticked = [];

    /** @var array<string, array<string, string>> role => row => "1" or "0" */
    public array $mayChange = [];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Bell;

    protected static ?string $slug = 'notification-settings';

    protected static bool $shouldRegisterNavigation = true;

    protected string $view = 'capell-admin::filament.pages.notification-settings';

    private ?NotificationRules $rules = null;

    #[Override]
    public static function canAccess(): bool
    {
        return resolve(UserAccess::class)->isGlobalAdministrator(Filament::auth()->user());
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::notification_settings.title');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Settings;
    }

    #[Override]
    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-admin::notification_settings.subheading');
    }

    public function mount(): void
    {
        $this->role = (string) (array_key_first(NotificationRoles::all()) ?? '');
        $this->fillRole();
    }

    public function updatedRole(): void
    {
        $this->fillRole();
    }

    /** Stores every role somebody changed on this screen, whichever one is on it now. */
    public function save(): void
    {
        $actor = $this->administrator();

        foreach (array_keys(NotificationRoles::all()) as $roleKey) {
            $roleKey = (string) $roleKey;
            $roleRow = NotificationTicks::row($roleKey);

            foreach ($this->groups($roleKey) as $group) {
                $row = NotificationTicks::row($group->key);

                if (! isset($this->ticked[$roleRow][$row])) {
                    continue;
                }

                $stored = $this->rules()->roleDefault($roleKey, $group);
                $before = $this->rules()->channelsOfRole($roleKey, $group);
                $offered = $this->offered($group);
                $ticked = array_values(array_intersect($offered, NotificationTicks::channels($this->ticked[$roleRow][$row])));
                // A channel that is not connected at the moment is not on the screen, so what was set for it stays.
                $channels = [...$ticked, ...array_values(array_diff($before, $offered))];
                $mayChange = ($this->mayChange[$roleRow][$row] ?? '1') !== '0';

                if (array_diff($channels, $before) === [] && array_diff($before, $channels) === [] && $mayChange === ($stored->people_may_change ?? true)) {
                    continue;
                }

                SaveRoleNotificationDefaultAction::run($actor, $roleKey, $group->key, $channels, $mayChange);
            }
        }

        $this->startAgain();

        Notification::make()->success()->title(__('capell-admin::notification_settings.saved'))->send();
    }

    /** Back to what the group sends this role by itself. */
    public function useDefault(string $row): void
    {
        $actor = $this->administrator();

        foreach ($this->groups($this->role) as $group) {
            if (NotificationTicks::row($group->key) === $row) {
                SaveRoleNotificationDefaultAction::run($actor, $this->role, $group->key, null);
                $this->rules = null;
                $this->fillGroup($this->role, $group);
            }
        }
    }

    public function connectSlackAction(): Action
    {
        return Action::make('connectSlack')
            ->label(fn (): string => (string) (SlackConnection::isReady() ? __('capell-admin::notification_settings.slack_replace') : __('capell-admin::notification_settings.slack_connect')))
            ->color('gray')
            ->visible(static fn (): bool => SlackConnection::isInstalled())
            ->modalHeading(__('capell-admin::notification_settings.slack_connect'))
            ->modalDescription(__('capell-admin::notification_settings.slack_help'))
            ->schema([
                TextInput::make('address')
                    ->label(__('capell-admin::notification_settings.slack_address'))
                    ->helperText(__('capell-admin::notification_settings.slack_address_help'))
                    ->password()
                    ->autocomplete('off')
                    ->required()
                    ->maxLength(500)
                    ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                        if (! is_string($value) || ! SlackConnection::isAddress(trim($value))) {
                            $fail(__('capell-admin::notification_settings.slack_address_wrong'));
                        }
                    }),
                TextInput::make('label')
                    ->label(__('capell-admin::notification_settings.slack_label'))
                    ->helperText(__('capell-admin::notification_settings.slack_label_help'))
                    ->placeholder('#website')
                    ->default(static fn (): ?string => SlackConnection::label())
                    ->required()
                    ->maxLength(80),
            ])
            ->action(function (array $data): void {
                $this->administrator();
                SlackConnection::connect(trim((string) $data['address']), trim((string) $data['label']));
                $this->refillKeepingChanges();

                Notification::make()->success()->title(__('capell-admin::notification_settings.slack_connected_now'))->body(__('capell-admin::notification_settings.slack_connected_next'))->send();
            });
    }

    public function testSlackAction(): Action
    {
        return Action::make('testSlack')
            ->label(__('capell-admin::notification_settings.slack_test'))
            ->color('gray')
            ->visible(static fn (): bool => SlackConnection::isReady())
            ->action(function (): void {
                $this->administrator();

                try {
                    Notifications::sendNow(new AnonymousNotifiable, new ChannelTestNotification, [SlackChannel::class]);
                } catch (Throwable $throwable) {
                    Notification::make()->danger()->title(__('capell-admin::notification_settings.slack_test_failed'))->body(e(__('capell-admin::notification_settings.slack_test_failed_body')) . ' ' . FailureReason::of($throwable)->toHtml())->send();

                    return;
                }

                Notification::make()->success()->title(__('capell-admin::notification_settings.slack_test_sent'))->send();
            });
    }

    public function disconnectSlackAction(): Action
    {
        return Action::make('disconnectSlack')
            ->label(__('capell-admin::notification_settings.slack_disconnect'))
            ->color('danger')
            ->link()
            ->requiresConfirmation()
            ->modalDescription(__('capell-admin::notification_settings.slack_disconnect_help'))
            ->visible(static fn (): bool => SlackConnection::isReady())
            ->action(function (): void {
                $this->administrator();
                SlackConnection::disconnect();
                $this->refillKeepingChanges();
            });
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        $groups = $this->groups($this->role);

        return [
            'roles' => NotificationRoles::all(),
            'roleRow' => NotificationTicks::row($this->role),
            'groups' => $groups,
            'channels' => array_filter(
                resolve(NotificationChannelRegistry::class)->ready(),
                static fn (NotificationChannelData $channel): bool => array_any($groups, static fn (AdminNotificationGroupData $group): bool => in_array($channel->key, $group->channels ?? [], true)),
            ),
            'chosenHere' => array_values(array_map(
                static fn (AdminNotificationGroupData $group): string => $group->key,
                array_filter($groups, fn (AdminNotificationGroupData $group): bool => $this->rules()->roleDefault($this->role, $group) instanceof AdminNotificationRoleDefault),
            )),
            'slackInstalled' => SlackConnection::isInstalled(),
            'slackLabel' => SlackConnection::isReady() ? SlackConnection::label() : null,
        ];
    }

    private function fillRole(): void
    {
        // Somebody may already have changed ticks for this role before looking at another.
        if (isset($this->ticked[NotificationTicks::row($this->role)])) {
            return;
        }

        foreach ($this->groups($this->role) as $group) {
            $this->fillGroup($this->role, $group);
        }
    }

    private function fillGroup(string $roleKey, AdminNotificationGroupData $group): void
    {
        $roleRow = NotificationTicks::row($roleKey);
        $row = NotificationTicks::row($group->key);

        $this->ticked[$roleRow][$row] = NotificationTicks::boxes($this->offered($group), $this->rules()->channelsOfRole($roleKey, $group));
        $this->mayChange[$roleRow][$row] = $this->rules()->roleDefault($roleKey, $group)?->people_may_change === false ? '0' : '1';
    }

    private function startAgain(): void
    {
        $this->ticked = [];
        $this->mayChange = [];
        $this->rules = null;
        $this->fillRole();
    }

    /** Slack's column comes or goes; ticks that are not saved yet stay as they are. */
    private function refillKeepingChanges(): void
    {
        $ticked = $this->ticked;
        $mayChange = $this->mayChange;
        $this->startAgain();
        $this->ticked = array_replace_recursive($this->ticked, $ticked);
        $this->mayChange = array_replace_recursive($this->mayChange, $mayChange);
    }

    /** @return list<AdminNotificationGroupData> the groups this role may receive */
    private function groups(string $roleKey): array
    {
        if (! array_key_exists($roleKey, NotificationRoles::all())) {
            return [];
        }

        return array_values(array_filter(
            resolve(AdminNotificationGroupRegistry::class)->all(),
            fn (AdminNotificationGroupData $group): bool => $this->rules()->roleMayReceive($roleKey, $group),
        ));
    }

    /** @return list<string> */
    private function offered(AdminNotificationGroupData $group): array
    {
        return $group->channels === null
            ? $group->possibleChannels()
            : array_values(array_intersect($group->channels, array_keys(resolve(NotificationChannelRegistry::class)->ready())));
    }

    private function rules(): NotificationRules
    {
        return $this->rules ??= new NotificationRules;
    }

    private function administrator(): Authenticatable
    {
        // A page stays open after a role is taken away.
        abort_unless(self::canAccess(), 403);

        $actor = Filament::auth()->user();
        abort_unless($actor instanceof Authenticatable, 403);

        return $actor;
    }
}
