# Notifications

_Not in Capell 1.0.100: it comes with the release after it._

Use this when your extension tells people who work in Capell about something, such as a new enquiry. People choose on their own **Notifications** screen what they hear about and where, and a super admin sets the defaults for each role under **Settings > Notifications**. Your notification asks them; it does not name its own channels.

A message to a visitor or a customer does not belong here. Write it as an ordinary Laravel notification with its own `via()`.

## An example

Register a group in your admin provider:

```php
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;

$this->callAfterResolving(AdminNotificationGroupRegistry::class, static function (AdminNotificationGroupRegistry $groups): void {
    $groups->register(
        key: 'acme.enquiries',
        label: __('acme::notifications.enquiries'),
        description: __('acme::notifications.enquiries_description'),
        defaultRecipients: static fn () => User::permission('ViewAny:Enquiry')->get(),
        channels: ['capell', 'mail', 'slack'],
        defaultChannels: ['mail'],
        permission: 'ViewAny:Enquiry',
    );
});
```

Let the notification use the trait, name its group and say what it sends by each channel:

```php
use Capell\Admin\Notifications\Concerns\ChoosesNotificationChannels;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Models\Site;
use Filament\Notifications\Notification as BellMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\SlackMessage;

final class NewEnquiry extends Notification implements ShouldQueue
{
    use ChoosesNotificationChannels;
    use Queueable;

    public function __construct(private readonly Site $site) {}

    public function notificationGroup(): string
    {
        return 'acme.enquiries';
    }

    public function mayBeReadBy(Model $person): bool
    {
        return CapellAbility::allowsOnSite($person, 'ViewAny:Enquiry', $this->site);
    }

    public function toDatabase(object $notifiable): array
    {
        return BellMessage::make()->title(__('acme::notifications.new_enquiry'))->getDatabaseMessage();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject(__('acme::notifications.new_enquiry'));
    }

    public function toSlack(object $notifiable): SlackMessage
    {
        return (new SlackMessage)->text(__('acme::notifications.new_enquiry'));
    }
}
```

Then send it to everybody the group reaches:

```php
use Capell\Admin\Actions\Notifications\SendToNotificationGroupAction;

SendToNotificationGroupAction::run(new NewEnquiry($site));
```

The `permission` of a group counts on any site. For a message about one site, say with `mayBeReadBy()` who may read it.

Pass people as the second argument to tell only them, such as the reviewers of one page. What each of them chose still counts.

## Who decides

The first of these that has an answer decides:

1. What must be sent: the group has `mustBeSent`, or a super admin fixed the default of a role.
2. The person's own choice.
3. The default of their role. With several roles they get everything any of them sends.
4. The default of the group.

The permission is asked again when the message leaves the queue. Somebody who has lost it gets nothing, whatever they chose.

## What a group can say

| Parameter         | Use                                                                                                                             |
| ----------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| `channels`        | The channels its messages can use. Without it the group stays only on or off, and your notification's own `via()` is used.      |
| `defaultChannels` | What somebody gets who chose nothing. Name what you sent before, so that nobody gets more after an update.                      |
| `permission`      | The permission somebody needs to see the group and to receive it. Use `canReceive` where one permission does not say it.        |
| `frequency`       | At once, daily or weekly, shown to the person. Your own schedule does the sending.                                              |
| `mustBeSent`      | Nobody can switch it off. For account security, sign-in and invitations only.                                                   |
| `namesThePerson`  | Each message is about the one person it goes to, such as a review assigned to them. There is no list of recipients to work out. |
| `onlyByChoice`    | Off until the person switches it on, such as a newsletter. No role and no administrator can switch it on for them.              |

Always give a group a `permission` or `canReceive`. Without one, it is open to its default recipients, to people who may edit accounts, and to whoever one of them switches it on for.

## Channels

Capell has `capell` (the bell), `mail` and `slack`. A channel is offered only when it is ready and the notification has its method, such as `toMail()`.

Slack needs Laravel's own package:

```bash
composer require laravel/slack-notification-channel
```

A super admin then connects it with an incoming webhook. There is one connection for the installation, and everybody in that Slack channel reads the messages, so leave out names, addresses and what a visitor wrote. A message for several people is written to Slack once.

Register a channel of your own with the name Laravel knows it by:

```php
use Capell\Admin\Support\Notifications\NotificationChannelRegistry;

$this->callAfterResolving(NotificationChannelRegistry::class, static function (NotificationChannelRegistry $channels): void {
    $channels->register(
        key: 'sms',
        via: 'vonage',
        label: static fn (): string => __('acme::notifications.sms'),
        messageMethod: 'toVonage',
        reaches: static fn (Model $person): bool => filled($person->getAttribute('phone')),
    );
});
```

Pass `shared: true` when everybody reads the same place, and `isReady` when it has to be set up first.

## When a channel fails

Each person and each channel is sent as its own job, so one that fails stops no other. **Site health** names the channel until a message gets through again.

## Moving an existing notification

A notification that does not use the trait goes on as before. Move one class at a time, and keep what people have:

1. Add `channels` and `permission` to the group. Set `defaultChannels` to what the class sends today.
2. Replace `via()` with the trait and add `notificationGroup()`.
3. Send it with `SendToNotificationGroupAction`.

Somebody who had switched the group on gets its default channels, and somebody who had switched it off gets nothing.

## Related guides

- [Admin extensions](admin-extensions.md)
- [Users and roles](../admin/users-and-roles.md)
