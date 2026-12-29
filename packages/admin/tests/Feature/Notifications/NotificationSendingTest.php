<?php

declare(strict_types=1);

use Capell\Admin\Actions\Diagnostics\BuildSiteHealthReportAction;
use Capell\Admin\Actions\Notifications\SendToNotificationGroupAction;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Models\AdminNotificationChannel;
use Capell\Admin\Models\AdminNotificationSubscription;
use Capell\Admin\Notifications\Concerns\ChoosesNotificationChannels;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationChannelRegistry;
use Capell\Admin\Support\Notifications\SlackConnection;
use Capell\Admin\Tests\Fixtures\Notifications\EnquiryNotification;
use Capell\Admin\Tests\Support\NotificationPeople;
use Capell\Admin\Tests\Support\NotificationsTable;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    NotificationsTable::create();
    $this->actingAsAdmin();
});

const WEBHOOK = 'https://hooks.slack.com/services/T0/B0/very-secret';

/**
 * @param  list<User>  $people
 * @param  list<string>  $channels
 * @param  list<string>  $default
 */
function enquiryGroup(array $people, array $channels = ['capell', 'mail', 'slack'], array $default = ['capell', 'mail', 'slack']): void
{
    resolve(AdminNotificationGroupRegistry::class)->register(
        key: 'enquiries',
        label: 'New enquiries',
        description: 'Somebody wrote to the site.',
        defaultRecipients: static fn (): Collection => NotificationPeople::these($people),
        channels: $channels,
        defaultChannels: $default,
    );
}

/** @param list<Response> $answers */
function slackAnswers(array $answers): void
{
    $calls = new ArrayObject;
    test()->slackCalls = $calls;
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($calls));

    app()->instance(Client::class, new Client(['handler' => $stack]));
    SlackConnection::connect(WEBHOOK, '#website');
}

function mailBreaks(): void
{
    app()->bind(MailChannel::class, static fn (): object => new class
    {
        public function send(): never
        {
            throw new RuntimeException('No mail server');
        }
    });
}

/** @return list<string> */
function notificationProblems(): array
{
    $section = array_find(
        BuildSiteHealthReportAction::run()->sections(),
        static fn (DiagnosticSectionData $section): bool => $section->label === __('capell-admin::notification_settings.health_section'),
    );

    return array_values(array_map(
        static fn (DiagnosticCheckData $check): string => $check->label,
        array_filter($section->checks, static fn (DiagnosticCheckData $check): bool => $check->needsAttention()),
    ));
}

/** @return list<string> */
function bellTitles(User $person): array
{
    return array_values(DB::table('notifications')->where('notifiable_id', $person->getKey())->pluck('data')->map(static fn (string $data): string => json_decode($data, true)['title'])->all());
}

it('sends each channel through the queue by itself', function (): void {
    Queue::fake();
    slackAnswers([]);
    $person = $this->createUser();
    enquiryGroup([$person]);

    SendToNotificationGroupAction::run(new EnquiryNotification);

    $jobs = Queue::getFacadeRoot()->pushed(SendQueuedNotifications::class);
    expect($jobs->every(static fn (SendQueuedNotifications $job): bool => count($job->channels ?? []) === 1))->toBeTrue()
        ->and($jobs->count())->toBe(3)
        ->and(serialize($jobs->all()))->not->toContain('very-secret');
});

it('still sends by the other channels when one fails, and says so in Site health', function (): void {
    slackAnswers([new Response(200), new Response(200)]);
    mailBreaks();
    [$first, $second] = [$this->createUser(), $this->createUser()];
    enquiryGroup([$first, $second]);
    expect(notificationProblems())->toBe([]);

    SendToNotificationGroupAction::run(new EnquiryNotification);

    expect(bellTitles($first))->toBe(['A new enquiry'])
        ->and(bellTitles($second))->toBe(['A new enquiry'])
        ->and($this->slackCalls)->toHaveCount(1)
        ->and(notificationProblems())->toBe([__('capell-admin::notification_preferences.channel_mail')]);

    app()->forgetInstance(MailChannel::class);
    app()->bind(MailChannel::class, static fn (): object => new class
    {
        public function send(): void {}
    });
    Notification::forgetDrivers();
    SendToNotificationGroupAction::run(new EnquiryNotification);

    expect(notificationProblems())->toBe([]);
});

it('writes to Slack once for a message several people get', function (): void {
    slackAnswers([new Response(200), new Response(200), new Response(200)]);
    enquiryGroup([$this->createUser(), $this->createUser(), $this->createUser()], default: ['slack']);

    SendToNotificationGroupAction::run(new EnquiryNotification);
    expect($this->slackCalls)->toHaveCount(1);

    // The way Laravel sends to several people keeps to it too, and the next message is a new one.
    Notification::send((NotificationPeople::group('enquiries')->defaultRecipients)(), new EnquiryNotification);
    expect($this->slackCalls)->toHaveCount(2)
        ->and((string) $this->slackCalls[0]['request']->getUri())->toBe(WEBHOOK)
        ->and((string) $this->slackCalls[0]['request']->getBody())->toContain('A new enquiry');
});

it('tries Slack again for the same message after a failure', function (): void {
    slackAnswers([new Response(500), new Response(200)]);
    $person = $this->createUser();
    enquiryGroup([$person], default: ['slack']);
    $notification = new EnquiryNotification;
    [$channel] = $notification->via($person);
    $notification->id = 'one-message';
    $job = new SendQueuedNotifications(new Collection([$person]), $notification, [$channel]);

    expect(fn () => app()->call($job->handle(...)))->toThrow(RuntimeException::class);
    app()->call($job->handle(...));

    expect($this->slackCalls)->toHaveCount(2)
        ->and(notificationProblems())->toBe([]);
});

it('never lets the Slack connection out with an error', function (): void {
    slackAnswers([new Response(404, body: 'no_service')]);
    $reported = [];
    resolve(ExceptionHandler::class)->reportable(static function (Throwable $throwable) use (&$reported): bool {
        $reported[] = (string) $throwable;

        return false;
    });
    enquiryGroup([$this->createUser()], default: ['slack']);

    SendToNotificationGroupAction::run(new EnquiryNotification);

    expect($reported)->not->toBeEmpty()
        ->and(implode('', $reported))->toContain('404')->not->toContain('very-secret');
});

it('stores the Slack connection encrypted and leaves it out of whatever shows the record', function (): void {
    SlackConnection::connect(WEBHOOK, '#website');

    expect((string) DB::table((new AdminNotificationChannel)->getTable())->value('connection'))->not->toBe('')->not->toContain('very-secret')
        ->and(AdminNotificationChannel::query()->sole()->toJson())->not->toContain('very-secret')
        ->and(SlackConnection::address())->toBe(WEBHOOK);
});

it('takes only the address of a Slack webhook as a connection', function (string $address): void {
    expect(fn () => SlackConnection::connect($address, '#website'))->toThrow(InvalidArgumentException::class)
        ->and(SlackConnection::isReady())->toBeFalse();
})->with(['http://hooks.slack.com/services/T0/B0/x', 'https://hooks.slack.com.example.org/services/T0/B0/x', 'https://127.0.0.1/services/T0', "https://hooks.slack.com/services/T0/B0/x\n", 'https://hooks.slack.com@example.org/services/T0']);

it('asks again whether somebody wants and may have a message when it leaves the queue', function (Closure $change): void {
    $person = $this->createUser();
    $people = [$person];
    resolve(AdminNotificationGroupRegistry::class)->register(
        key: 'enquiries',
        label: 'New enquiries',
        description: 'Somebody wrote to the site.',
        defaultRecipients: static function () use (&$people): Collection {
            return NotificationPeople::these($people);
        },
        channels: ['capell'],
        defaultChannels: ['capell'],
    );
    Queue::fake();
    SendToNotificationGroupAction::run(new EnquiryNotification);
    $job = Queue::getFacadeRoot()->pushed(SendQueuedNotifications::class)->sole();

    $change($person, $people);
    $fromTheQueue = unserialize(serialize($job));
    assert($fromTheQueue instanceof SendQueuedNotifications);
    app()->call($fromTheQueue->handle(...));

    expect(bellTitles($person))->toBe([]);
})->with([
    'the right is gone' => [static function (User $person, array &$people): void {
        $people = [];
    }],
    'the person has switched it off' => [static function (User $person): void {
        AdminNotificationSubscription::query()->create(['user_type' => $person::class, 'user_id' => $person->getKey(), 'group_key' => 'enquiries', 'subscribed' => false]);
    }],
]);

it('sends by a channel that an extension or the site registered', function (): void {
    $pager = new class
    {
        /** @var list<string> */
        public array $sent = [];

        public function send(User $person, EnquiryNotification $notification): void
        {
            $this->sent[] = $person->email . ': ' . $notification->toPager($person)['text'];
        }
    };
    Notification::extend('pager', static fn (): object => $pager);
    [$withPager, $without] = [$this->createUser(['email' => 'anna@example.org']), $this->createUser(['email' => 'ben@example.org'])];
    resolve(NotificationChannelRegistry::class)->register(
        key: 'pager',
        via: 'pager',
        label: static fn (): string => 'Pager',
        messageMethod: 'toPager',
        reaches: static fn (Model $person): bool => $person->getAttribute('email') === 'anna@example.org',
    );
    enquiryGroup([$withPager, $without], ['mail', 'pager'], ['pager']);

    SendToNotificationGroupAction::run(new EnquiryNotification);

    expect($pager->sent)->toBe(['anna@example.org: A new enquiry']);
});

it('leaves a notification that does not ask alone', function (): void {
    $person = $this->createUser();
    AdminNotificationSubscription::query()->create(['user_type' => $person::class, 'user_id' => $person->getKey(), 'group_key' => 'enquiries', 'subscribed' => false]);
    enquiryGroup([$person]);
    $sent = 0;
    Event::listen(MessageSending::class, static function () use (&$sent): void {
        $sent++;
    });

    $person->notify(new class extends BaseNotification
    {
        /** @return list<string> */
        public function via(): array
        {
            return ['mail'];
        }

        public function toMail(): MailMessage
        {
            return (new MailMessage)->subject('Hello');
        }
    });

    expect($sent)->toBe(1);
});

it('writes to an account of a host application that is not set up for notifications', function (): void {
    Notification::fake();
    // Any record with an email address and without Laravel's Notifiable stands in for such an account.
    $person = Site::factory()->createOne()->forceFill(['email' => 'owner@example.test']);

    /** @var Collection<int, Model> $people */
    $people = new Collection([$person]);
    resolve(AdminNotificationGroupRegistry::class)->register(
        key: 'enquiries',
        label: 'New enquiries',
        description: 'Somebody wrote to the site.',
        defaultRecipients: static fn (): Collection => $people,
        channels: ['mail'],
        defaultChannels: ['mail'],
    );
    $message = new class extends BaseNotification
    {
        use ChoosesNotificationChannels;

        public function notificationGroup(): string
        {
            return 'enquiries';
        }

        public function toMail(object $notifiable): MailMessage
        {
            return (new MailMessage)->line('Somebody wrote.');
        }
    };

    SendToNotificationGroupAction::run($message);

    Notification::assertSentOnDemand($message::class, static fn (object $sent, array $channels, AnonymousNotifiable $to): bool => $to->routes === ['mail' => 'owner@example.test']);
});
