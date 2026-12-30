<?php

declare(strict_types=1);

use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\HowItWentFilamentWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('widget');

// An install creates the permissions and the default roles, and drawing a screen does not.
beforeEach(function (): void {
    foreach (resolve(RoleTemplatePermissions::class)->permissionsFor(RoleTemplate::Administrator) as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    SeedRolePresetRolesAction::run();
});

/**
 * A site whose home page a person wrote and put live.
 *
 * @param  array<string, mixed>  $meta
 */
function publishedForHowItWent(string $domain = 'baeckerei-huber.de', array $meta = [], ?string $publishedAt = null, bool $byPerson = true): Site
{
    $site = Site::factory()->createOne(['name' => 'Bäckerei Huber']);
    SiteDomain::query()->where('site_id', $site->id)->forceDelete();
    SiteDomain::factory()->site($site)->default()->createOne(['domain' => $domain]);
    $home = Page::factory()->home()->site($site)->createOne(['visible_from' => now()->subHour()]);

    $site->refresh()->forceFill(['meta' => [
        ...($site->meta ?? []),
        ...$meta,
        'first_run' => ['published_at' => $publishedAt ?? now()->subHour()->toIso8601String()],
    ]])->save();

    PageRevision::query()->where('page_uuid', $home->uuid)->delete();
    if ($byPerson) {
        PageRevision::query()->create([
            'page_uuid' => $home->uuid,
            'version' => 1,
            'actor_id' => auth()->id(),
            'summary' => 'Edited',
            'is_rollback' => false,
            'source' => 'edit',
            'occurred_at' => now(),
        ]);
    }

    return $site;
}

function seesHowItWent(): bool
{
    app()->forgetScopedInstances();

    return str_contains((string) test()->get(CapellDashboard::getUrl())->assertOk()->getContent(), 'data-how-it-went');
}

it('asks on the dashboard once a person has put a real site live', function (string $locale, string $heading, string $well, string $trouble): void {
    app()->setLocale($locale);
    $this->actingAsAdmin();
    publishedForHowItWent();

    expect(seesHowItWent())->toBeTrue();

    Livewire::test(HowItWentFilamentWidget::class)
        ->assertSee($heading)
        ->assertSee($well)
        ->assertSee($trouble)
        ->assertDontSee('capell-admin::');
})->with([
    'English' => ['en', 'Tell us how it went', 'It went well', 'Something got in the way'],
    'German' => ['de', 'Erzählen Sie uns, wie es lief', 'Es lief gut', 'Es gab Schwierigkeiten'],
]);

it('does not ask about a site that is not live yet', function (): void {
    $this->actingAsAdmin();
    $site = publishedForHowItWent();
    Page::query()->where('site_id', $site->id)->update(['visible_from' => PublishSentinel::draftValue()]);
    $site->forceFill(['meta' => []])->save();

    expect(seesHowItWent())->toBeFalse();
});

it('does not ask about a demo, a local copy, an old site or a page nobody touched', function (array $site): void {
    $this->actingAsAdmin();
    publishedForHowItWent(...$site);

    expect(seesHowItWent())->toBeFalse();
})->with([
    'a demo site' => [['meta' => ['demo_kit' => ['provisioned' => true]]]],
    'localhost' => [['domain' => 'localhost']],
    'a .test address' => [['domain' => 'huber.test']],
    'an address in the local network' => [['domain' => '192.168.1.20']],
    'live for a long time' => [['publishedAt' => '2024-01-01T10:00:00+00:00']],
    'only seeded by an install' => [['byPerson' => false]],
]);

it('asks somebody who may manage the site and never a writer', function (string $role, bool $asked): void {
    $this->actingAsAdmin();
    $site = publishedForHowItWent();
    $person = RealSiteScopedAdminResourceUser::query()->whereKey($this->createUser()->getKey())->firstOrFail();
    $person->assignRoleForSite($site, $role);
    $this->actingAs($person);

    expect(HowItWentFilamentWidget::canView())->toBe($asked);
})->with([
    'administrator' => ['administrator', true],
    'editor' => ['editor', false],
    'author' => ['author', false],
]);

it('refuses an answer from somebody who may not manage the site', function (string $method, array $arguments): void {
    $this->actingAsAdmin();
    publishedForHowItWent();
    $card = Livewire::test(HowItWentFilamentWidget::class);

    $this->actingAs($this->createUserWithRole('editor'));

    $card->call($method, ...$arguments)->assertForbidden();
    expect(AdminSettings::instance()->refresh()->how_it_went_closed)->toBeFalse();
})->with([
    'choosing' => ['choose', ['went-well']],
    'writing' => ['prepare', []],
    'answering' => ['markAnswered', []],
    'closing' => ['notNow', []],
]);

it('closes for good and for everybody with "Not now"', function (): void {
    $this->actingAsAdmin();
    publishedForHowItWent();

    Livewire::test(HowItWentFilamentWidget::class)->call('notNow')->assertRedirect();
    expect(seesHowItWent())->toBeFalse();

    $this->actingAs($this->createUserWithRole('super_admin'));
    expect(seesHowItWent())->toBeFalse();

    // A second site that goes live does not bring the question back.
    publishedForHowItWent('second-bakery.de');
    expect(seesHowItWent())->toBeFalse();
});

it('is not asked again once the person took the message, and keeps the message on the screen', function (): void {
    $this->actingAsAdmin();
    publishedForHowItWent();

    $card = Livewire::test(HowItWentFilamentWidget::class)
        ->call('choose', 'went-well')
        ->call('prepare');

    // Only looking at the message is not an answer yet.
    expect(seesHowItWent())->toBeTrue();

    $card->call('markAnswered')
        ->assertSeeHtml('data-how-it-went-message')
        ->assertSee(__('capell-admin::how_it_went.answered'));

    expect(seesHowItWent())->toBeFalse();
});

it('keeps the answer when the upgrade has not added the setting yet', function (): void {
    $this->actingAsAdmin();
    publishedForHowItWent();
    DB::table('settings')->where('group', 'admin')->where('name', 'how_it_went_closed')->delete();
    // Read from the table, as on an installation without a settings cache.
    AdminSettings::instance()->refresh();

    Livewire::test(HowItWentFilamentWidget::class)->call('notNow')->assertRedirect();

    expect(seesHowItWent())->toBeFalse();
});

it('can be turned off in the configuration', function (): void {
    $this->actingAsAdmin();
    publishedForHowItWent();
    config()->set('capell-admin.dashboard.ask_how_it_went', false);

    expect(seesHowItWent())->toBeFalse();
});

it('shows the whole message without private details and offers GitHub and an email', function (): void {
    $this->actingAsAdmin(['name' => 'Petra Müller']);
    publishedForHowItWent();

    $card = Livewire::test(HowItWentFilamentWidget::class)
        ->call('choose', 'got-in-the-way')
        ->set('note', 'Petra Müller could not find the menu of Bäckerei Huber, write to petra@baeckerei-huber.de')
        ->call('prepare')
        ->assertHasNoErrors();

    $message = $card->get('messageTitle') . "\n" . $card->get('messageBody');

    expect($message)
        ->toContain('Something got in the way')
        ->toContain('could not find the menu of')
        ->toContain('Capell ')
        ->not->toContain('capell-admin::');

    foreach (['Petra', 'Müller', 'Huber', 'baeckerei-huber'] as $private) {
        expect(str_contains($message, $private))->toBeFalse($private);
    }

    $card->assertSeeHtml('https://github.com/capell-app/capell/issues/new?template=how_it_went.yml')
        ->assertSeeHtml('href="mailto:hello@capell.app"');

    // The form the link names has to be there, with the field it fills.
    expect(file_get_contents(dirname(__DIR__, 5) . '/.github/ISSUE_TEMPLATE/' . HowItWentFilamentWidget::ISSUE_TEMPLATE))
        ->toContain('id: report');
});

it('takes the names of every site the person manages out of the message, and of everybody who works on them', function (bool $perSite): void {
    $this->actingAsAdmin();
    $published = publishedForHowItWent();
    $other = Site::factory()->createOne(['name' => 'Konditorei Vogt']);
    $person = RealSiteScopedAdminResourceUser::query()->whereKey($this->createUser(['name' => 'Petra Lindgren'])->getKey())->firstOrFail();
    $colleague = RealSiteScopedAdminResourceUser::query()->whereKey($this->createUser(['name' => 'Jonas Albers'])->getKey())->firstOrFail();
    $owner = RealSiteScopedAdminResourceUser::query()->whereKey($this->createUser(['name' => 'Ottilie Brandt'])->getKey())->firstOrFail();
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;

    try {
        $person->assignRoleForSite($published, 'administrator');
        $person->assignRoleForSite($other, 'administrator');
        $colleague->assignRoleForSite($other, 'editor');
        $owner->assignGlobalRole('super_admin');
        $this->actingAs($person);
        $registrar->setPermissionsTeamId($perSite ? $published->getKey() : null);

        $message = Livewire::test(HowItWentFilamentWidget::class)
            ->call('choose', 'got-in-the-way')
            ->set('note', 'Petra asked Jonas and Ottilie why the menu of Bäckerei Huber is the one of Konditorei Vogt')
            ->call('prepare')
            ->get('messageBody');

        expect($message)->toContain('why the menu of');
        foreach (['Petra', 'Jonas', 'Ottilie', 'Huber', 'Vogt'] as $private) {
            expect(str_contains((string) $message, $private))->toBeFalse($private);
        }
    } finally {
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
    }
})->with(['one set of roles for every site' => [false], 'roles for each site' => [true]]);

it('does not ask about a site whose home page has long been public without a date', function (): void {
    $this->actingAsAdmin();
    $site = publishedForHowItWent();
    // The upgrade finds no date on such a page and writes down the day of the upgrade.
    Page::query()->where('site_id', $site->id)->update(['visible_from' => null, 'created_at' => now()->subYears(2)]);

    expect(seesHowItWent())->toBeFalse();
});

it('sends nothing from the installation at any step', function (): void {
    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request->url();

        return Http::response();
    });
    Mail::fake();
    Queue::fake();
    $this->actingAsAdmin();
    publishedForHowItWent();
    Queue::fake();

    expect(seesHowItWent())->toBeTrue();

    Livewire::test(HowItWentFilamentWidget::class)
        ->call('choose', 'got-in-the-way')
        ->set('note', 'The menu was hard to find')
        ->call('prepare')
        ->call('markAnswered')
        ->assertOk();

    expect($requests)->toBe([]);
    Mail::assertNothingOutgoing();
    Queue::assertNothingPushed();
});

it('does not read the sites again once the first one is old', function (): void {
    $this->actingAsAdmin();
    publishedForHowItWent(publishedAt: now()->subDays(60)->toIso8601String());
    $reads = 0;
    DB::listen(static function (QueryExecuted $query) use (&$reads): void {
        $reads += (int) (str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'first_run'));
    });

    expect(seesHowItWent())->toBeFalse()->and($reads)->toBeGreaterThan(0);

    $reads = 0;
    expect(seesHowItWent())->toBeFalse()->and($reads)->toBe(0);

    // Asked again a day later, for a site whose date was put right.
    $this->travel(25)->hours();
    seesHowItWent();
    expect($reads)->toBeGreaterThan(0);
});
