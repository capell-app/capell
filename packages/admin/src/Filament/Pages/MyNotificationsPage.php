<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use Capell\Admin\Actions\Notifications\SaveNotificationChoicesAction;
use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Data\Notifications\NotificationChannelData;
use Capell\Admin\Data\Notifications\NotificationChoiceData;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationChannelRegistry;
use Capell\Admin\Support\Notifications\NotificationRules;
use Capell\Admin\Support\Notifications\NotificationTicks;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\EmbeddedUserAccess;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Override;

/** What the signed-in person hears about, and where. Everybody has this screen, for themselves only. */
final class MyNotificationsPage extends Page
{
    /** @var array<string, array<string, bool>> row => channel => ticked */
    public array $ticked = [];

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'my-notifications';

    protected string $view = 'capell-admin::filament.pages.my-notifications';

    /** @var list<NotificationChoiceData>|null */
    private ?array $choices = null;

    #[Override]
    public static function canAccess(): bool
    {
        $person = Filament::auth()->user();

        if (! $person instanceof Model) {
            return false;
        }

        // An application can have any number of accounts that do not work in Capell.
        $access = resolve(UserAccess::class);
        if (! InstallMode::isEmbedded()) {
            return true;
        }

        if (! $access instanceof EmbeddedUserAccess) {
            return true;
        }

        return $access->usesCapell($person);
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('capell-admin::notification_preferences.title');
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-admin::notification_preferences.subheading');
    }

    public function mount(): void
    {
        $this->fillTicks();
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        $person = $this->person();
        $channels = [];

        foreach ($this->choices() as $choice) {
            $row = NotificationTicks::row($choice->group->key);

            // A group that arrived after the screen was opened has no row in it, and nobody has said no to it.
            if (array_key_exists($row, $this->ticked)) {
                $channels[$choice->group->key] = NotificationTicks::channels($this->ticked[$row]);
            }
        }

        SaveNotificationChoicesAction::run($person, $person, $channels);

        $this->choices = null;
        $this->fillTicks();

        Notification::make()->success()->title(__('capell-admin::notification_preferences.saved'))->send();
    }

    /** @return array{choices: list<NotificationChoiceData>, channels: array<string, NotificationChannelData>} */
    #[Override]
    protected function getViewData(): array
    {
        $choices = $this->choices();
        $used = array_merge(...array_map(static fn (NotificationChoiceData $choice): array => $choice->offered, $choices));

        return [
            'choices' => $choices,
            'channels' => array_filter(
                resolve(NotificationChannelRegistry::class)->ready(),
                static fn (NotificationChannelData $channel): bool => in_array($channel->key, $used, true),
            ),
        ];
    }

    private function fillTicks(): void
    {
        $this->ticked = [];

        foreach ($this->choices() as $choice) {
            $this->ticked[NotificationTicks::row($choice->group->key)] = NotificationTicks::boxes($choice->offered, $choice->chosen);
        }
    }

    /** @return list<NotificationChoiceData> what this person may receive; what is always sent comes last */
    private function choices(): array
    {
        if ($this->choices !== null) {
            return $this->choices;
        }

        $person = $this->person();
        $rules = new NotificationRules;

        $choices = array_values(array_filter(array_map(
            static fn (AdminNotificationGroupData $group): ?NotificationChoiceData => $rules->choiceFor($person, $group),
            resolve(AdminNotificationGroupRegistry::class)->all(),
        ), static fn (?NotificationChoiceData $choice): bool => $choice instanceof NotificationChoiceData && $choice->offered !== []));

        usort($choices, static fn (NotificationChoiceData $first, NotificationChoiceData $second): int => $first->group->mustBeSent <=> $second->group->mustBeSent);

        return $this->choices = $choices;
    }

    private function person(): Model&Authenticatable
    {
        $person = Filament::auth()->user();
        abort_unless($person instanceof Model, 403);

        return $person;
    }
}
