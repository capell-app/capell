<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\MyNotificationsPage;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Models\AdminNotificationRoleDefault;
use Capell\Admin\Models\AdminNotificationSubscription;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationTicks;
use Capell\Admin\Support\Notifications\SlackConnection;
use Capell\Admin\Tests\Support\NotificationPeople;
use Capell\Admin\Tests\Support\NotificationsTable;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    NotificationsTable::create();
    Permission::findOrCreate('ViewAny:Enquiry', 'web');
    Role::findOrCreate('editor', 'web')->givePermissionTo('ViewAny:Enquiry');
    Role::findOrCreate('author', 'web');
    config()->set('capell-admin.access.allowed_roles', ['super_admin', 'editor', 'author']);

    resolve(AdminNotificationGroupRegistry::class)->register(
        key: 'enquiries.new',
        label: 'New enquiries',
        description: 'Somebody wrote to the site.',
        defaultRecipients: static fn (): Collection => NotificationPeople::these(User::query()->role('editor')->get()),
        channels: ['capell', 'mail', 'slack'],
        defaultChannels: ['capell', 'mail'],
        permission: 'ViewAny:Enquiry',
    );
});

/** @return list<string> */
function enquiryChannels(User $person): array
{
    return NotificationPeople::channels($person, 'enquiries.new');
}

it('lets somebody choose what they hear about, and where, for themselves', function (): void {
    [$editor, $other] = [$this->createUserWithRole('editor'), $this->createUserWithRole('editor')];
    $row = NotificationTicks::row('enquiries.new');

    Livewire::actingAs($editor)->test(MyNotificationsPage::class)
        ->assertOk()
        ->assertSee('New enquiries')
        ->assertSet(sprintf('ticked.%s.mail', $row), true)
        ->set(sprintf('ticked.%s.mail', $row), false)
        ->call('save')
        ->assertSet(sprintf('ticked.%s.mail', $row), false)
        ->assertSet(sprintf('ticked.%s.capell', $row), true);

    expect(enquiryChannels($editor))->toBe(['capell'])
        ->and(enquiryChannels($other))->toBe(['capell', 'mail']);
});

it('shows only the messages somebody may receive, and account security as always sent', function (): void {
    Livewire::actingAs($this->createUserWithRole('author'))->test(MyNotificationsPage::class)
        ->assertDontSee('New enquiries')
        ->assertDontSee(__('capell-admin::notification_groups.package_operations.label'))
        ->assertSee(__('capell-admin::notification_groups.account_security.label'))
        ->assertSee(__('capell-admin::notification_preferences.always_sent'));
});

it('stores nothing for a message somebody adds to the request', function (): void {
    $author = $this->createUserWithRole('author');

    Livewire::actingAs($author)->test(MyNotificationsPage::class)
        ->set('ticked.' . NotificationTicks::row('enquiries.new') . '.mail', true)
        ->call('save');

    expect(AdminNotificationSubscription::query()->count())->toBe(0);
});

it('offers Slack only once it is connected', function (): void {
    $editor = $this->createUserWithRole('editor');
    $row = NotificationTicks::row('enquiries.new');
    expect(Livewire::actingAs($editor)->test(MyNotificationsPage::class)->get('ticked.' . $row))->not->toHaveKey('slack');

    SlackConnection::connect('https://hooks.slack.com/services/T0/B0/abc', '#website');

    Livewire::actingAs($editor)->test(MyNotificationsPage::class)
        ->assertSet(sprintf('ticked.%s.slack', $row), false)
        ->set(sprintf('ticked.%s.slack', $row), true)
        ->call('save');
    expect(enquiryChannels($editor))->toBe(['capell', 'mail', 'slack']);
});

it('does not let somebody change what an administrator fixed for their role', function (): void {
    $editor = $this->createUserWithRole('editor');
    AdminNotificationRoleDefault::query()->create(['role_key' => (string) Role::findByName('editor', 'web')->getKey(), 'group_key' => 'enquiries.new', 'channels' => ['mail'], 'people_may_change' => false]);

    Livewire::actingAs($editor)->test(MyNotificationsPage::class)
        ->assertSee(__('capell-admin::notification_preferences.set_by_role'))
        ->set('ticked.' . NotificationTicks::row('enquiries.new') . '.mail', false)
        ->call('save');

    expect(enquiryChannels($editor))->toBe(['mail']);
});

it('is found in the menu of the person', function (): void {
    $this->actingAsAdmin();

    get(MyNotificationsPage::getUrl())->assertOk()->assertSee(MyNotificationsPage::getUrl(), false);
});

it('keeps what somebody chose when an administrator saves their account without touching it', function (): void {
    $this->actingAsAdmin();
    $editor = $this->createUserWithRole('editor');
    AdminNotificationSubscription::query()->create(['user_type' => $editor::class, 'user_id' => $editor->getKey(), 'group_key' => 'enquiries.new', 'subscribed' => true, 'channels' => ['mail']]);

    Livewire::test(EditUser::class, ['record' => $editor->getKey()])
        ->fillForm(['name' => 'A new name'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($editor->refresh()->name)->toBe('A new name')
        ->and(enquiryChannels($editor))->toBe(['mail'])
        ->and(AdminNotificationSubscription::query()->count())->toBe(1);

    Livewire::test(EditUser::class, ['record' => $editor->getKey()])
        ->fillForm(['admin_notification_subscriptions' => []])
        ->call('save')
        ->assertHasNoFormErrors();
    expect(enquiryChannels($editor))->toBe([]);
});
