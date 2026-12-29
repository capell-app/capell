<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\NotificationSettingsPage;
use Capell\Admin\Models\AdminNotificationRoleDefault;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationTicks;
use Capell\Admin\Support\Notifications\SlackConnection;
use Capell\Admin\Tests\Support\NotificationPeople;
use Capell\Admin\Tests\Support\NotificationsTable;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    NotificationsTable::create();
    Permission::findOrCreate('ViewAny:Enquiry', 'web');
    $this->editorRole = (string) Role::findOrCreate('editor', 'web')->givePermissionTo('ViewAny:Enquiry')->getKey();
    $this->authorRole = (string) Role::findOrCreate('author', 'web')->getKey();
    $this->actingAsAdmin();

    resolve(AdminNotificationGroupRegistry::class)->register(
        key: 'enquiries',
        label: 'New enquiries',
        description: 'Somebody wrote to the site.',
        defaultRecipients: static fn (): Collection => NotificationPeople::these(User::query()->role('editor')->get()),
        channels: ['capell', 'mail', 'slack'],
        defaultChannels: ['capell', 'mail'],
        permission: 'ViewAny:Enquiry',
    );
    resolve(AdminNotificationGroupRegistry::class)->register(
        key: 'capell_newsletter',
        label: 'Capell newsletter',
        description: 'News about Capell.',
        defaultRecipients: static fn (): Collection => new Collection,
        channels: ['mail'],
        onlyByChoice: true,
    );
});

/** @return list<string> */
function editorChannels(User $person): array
{
    return NotificationPeople::channels($person, 'enquiries');
}

it('sets what a role gets until a person chooses, and goes back to the standard', function (): void {
    $editor = $this->createUserWithRole('editor');
    $box = 'ticked.' . NotificationTicks::row($this->editorRole) . '.' . NotificationTicks::row('enquiries');

    $page = Livewire::test(NotificationSettingsPage::class)
        ->set('role', $this->editorRole)
        ->assertSee('New enquiries')
        ->assertSet($box . '.mail', true)
        ->set($box . '.mail', false)
        ->call('save');

    expect(editorChannels($editor))->toBe(['capell']);

    $page->call('useDefault', NotificationTicks::row('enquiries'))->assertSet($box . '.mail', true);
    expect(editorChannels($editor))->toBe(['capell', 'mail'])
        ->and(AdminNotificationRoleDefault::query()->count())->toBe(0);
});

it('lists only messages the role may see, and never a newsletter', function (): void {
    Livewire::test(NotificationSettingsPage::class)
        ->set('role', $this->authorRole)
        ->assertDontSee('New enquiries')
        ->assertDontSee('Capell newsletter')
        ->set('role', $this->editorRole)
        ->assertSee('New enquiries')
        ->assertDontSee('Capell newsletter');
});

it('keeps ticks that are not saved yet while somebody looks at another role', function (): void {
    $editor = $this->createUserWithRole('editor');
    $box = 'ticked.' . NotificationTicks::row($this->editorRole) . '.' . NotificationTicks::row('enquiries') . '.mail';

    Livewire::test(NotificationSettingsPage::class)
        ->set('role', $this->editorRole)
        ->set($box, false)
        ->set('role', $this->authorRole)
        ->set('role', $this->editorRole)
        ->assertSet($box, false)
        ->set('role', $this->authorRole)
        ->call('save');

    expect(editorChannels($editor))->toBe(['capell']);
});

it('stores nothing when somebody saves without a change, so nobody gets more', function (): void {
    $page = Livewire::test(NotificationSettingsPage::class);

    foreach (Role::query()->pluck('id') as $role) {
        $page->set('role', (string) $role);
    }

    $page->call('save');

    expect(AdminNotificationRoleDefault::query()->count())->toBe(0);
});

it('is only for super admins, also after the screen was opened', function (): void {
    $page = Livewire::test(NotificationSettingsPage::class);
    $this->authenticatedUser()->removeRole('super_admin');
    $this->authenticatedUser()->assignRole('editor');

    $page->call('save')->assertForbidden();
    expect(NotificationSettingsPage::canAccess())->toBeFalse();
    get(NotificationSettingsPage::getUrl())->assertForbidden();
});

it('connects Slack without ever showing the connection again', function (): void {
    Livewire::test(NotificationSettingsPage::class)
        ->callAction('connectSlack', ['address' => 'https://example.org/hook', 'label' => '#website'])
        ->assertHasActionErrors(['address']);
    expect(SlackConnection::isReady())->toBeFalse();

    $page = Livewire::test(NotificationSettingsPage::class)
        ->callAction('connectSlack', ['address' => 'https://hooks.slack.com/services/T0/B0/very-secret', 'label' => '#website'])
        ->assertHasNoActionErrors()
        ->assertSee('#website');

    expect(json_encode($page->snapshot))->not->toContain('very-secret')
        ->and($page->html())->not->toContain('very-secret');

    $page->mountAction('connectSlack');
    expect(json_encode($page->snapshot))->not->toContain('very-secret')
        ->and($page->html())->not->toContain('very-secret');
});

it('says whether the Slack test arrived', function (int $status, string $title): void {
    SlackConnection::connect('https://hooks.slack.com/services/T0/B0/abc', '#website');
    app()->instance(Client::class, new Client(['handler' => HandlerStack::create(new MockHandler([new Response($status)]))]));

    Livewire::test(NotificationSettingsPage::class)->callAction('testSlack')->assertNotified(__($title));
})->with([
    'taken' => [200, 'capell-admin::notification_settings.slack_test_sent'],
    'refused' => [404, 'capell-admin::notification_settings.slack_test_failed'],
]);
