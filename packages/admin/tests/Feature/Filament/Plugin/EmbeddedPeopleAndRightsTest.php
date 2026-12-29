<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\Models\HostMember;
use Capell\Admin\Actions\ProblemReports\ResolveSiteWordsAction;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\Embedded\CapellPeople;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Tests\Support\HostPanelTestCase;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Site;
use Closure;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** What an extension asks Capell inside an application's own panel: who holds a role, what they may do, and where. */
final class EmbeddedPeopleAndRightsTest extends HostPanelTestCase
{
    public function test_people_are_found_by_the_role_they_hold_in_capell_and_never_by_the_applications(): void
    {
        [$site, $other] = $this->twoSites();
        $owner = $this->owner();
        $editor = $this->withCapellRole(RoleTemplate::Editor, $site);
        $elsewhere = $this->withCapellRole(RoleTemplate::Editor, $other);
        $author = $this->withCapellRole(RoleTemplate::Author, $site);
        $this->withHostRole('editor');
        $this->withHostRole('administrator');
        $this->withHostRole('super_admin');

        $this->assertSame($this->keys($editor, $elsewhere), $this->keys(...CapellPeople::holding(['editor'])));
        $this->assertSame($this->keys($editor), $this->keys(...CapellPeople::holding(['editor'], (int) $site->getKey())));
        // Somebody who holds a role on every site holds it on this one too.
        $this->assertSame($this->keys($owner, $editor, $author), $this->keys(...CapellPeople::holding(siteId: (int) $site->getKey())));
        $this->assertSame($this->keys($owner), $this->keys(...CapellPeople::owners()));
        $this->assertSame([], $this->keys(...CapellPeople::holding(['super_admin'])));
    }

    public function test_a_message_that_may_become_public_names_nobody_who_works_on_the_persons_sites(): void
    {
        [$site, $other] = $this->twoSites();
        $person = $this->withCapellRole(RoleTemplate::Administrator, $site, 'Petra Lindgren');
        $this->withCapellRole(RoleTemplate::Editor, $site, 'Jonas Albers');
        $this->withCapellRole(RoleTemplate::Editor, $other, 'Ottilie Brandt');
        $this->actingAs($person);

        $words = ResolveSiteWordsAction::run('Petra asked Jonas and Ottilie');

        $this->assertContains('Petra', $words);
        $this->assertContains('Jonas', $words);
        // Somebody on a site the person has no part in: saying so would tell them the account exists.
        $this->assertNotContains('Ottilie', $words);
    }

    public function test_a_permission_is_answered_for_the_site_it_is_asked_about(): void
    {
        [$site, $other] = $this->twoSites();
        $editor = $this->withCapellRole(RoleTemplate::Editor, $site);

        $this->assertTrue(CapellAbility::allowsOnSite($editor, 'Update:Page', $site));
        $this->assertFalse(CapellAbility::allowsOnSite($editor, 'Update:Page', $other));
        $this->assertFalse(CapellAbility::allowsOnSite($this->withHostRole('editor'), 'Update:Page', $site));
        $this->assertFalse(CapellAbility::allowsOnSite(null, 'Update:Page', $site));
    }

    public function test_the_developer_can_give_a_role_more_in_the_configuration(): void
    {
        [$site] = $this->twoSites();
        config(['capell-admin.embedded.role_permissions' => ['editor' => ['View:Report', 'impersonate_users', 7]]]);

        $this->assertTrue(CapellAbility::allowsOnSite($this->withCapellRole(RoleTemplate::Editor, $site), 'View:Report', $site));
        $this->assertTrue(CapellAbility::allowsOnSite($this->withCapellRole(RoleTemplate::Administrator, $site), 'View:Report', $site));
        $this->assertFalse(CapellAbility::allowsOnSite($this->withCapellRole(RoleTemplate::Author, $site), 'View:Report', $site));
        $this->assertFalse(CapellAbility::allowsOnSite($this->withCapellRole(RoleTemplate::Editor, $site), 'impersonate_users', $site));
    }

    public function test_a_rule_the_application_applies_to_everything_does_not_answer_for_capell(): void
    {
        $admin = $this->withHostRole('admin');
        Gate::before(static fn (Authenticatable $user): ?bool => $user instanceof HostMember && $user->hasRole('admin') ? true : null);
        Gate::define('capell-example.use', static fn (Authenticatable $user): bool => CapellAbility::allowsFor($user, 'Use:Example'));
        Gate::define('shop.refund', $this->applicationRule());

        $this->assertFalse(Gate::forUser($admin)->allows('capell-example.use'));
        $this->assertTrue(Gate::forUser($this->owner())->allows('capell-example.use'));
        // The application's own abilities are answered as before Capell was added.
        $this->assertTrue(Gate::forUser($admin)->allows('shop.refund'));
        $this->assertFalse(Gate::forUser($this->owner())->allows('shop.refund'));
    }

    public function test_in_capells_own_admin_the_gate_answers_for_every_kind_of_account(): void
    {
        config(['capell.install.mode' => 'standalone']);
        // Signed in, but without Laravel's own interface for asking what somebody may do.
        $account = static fn (int $id): GenericUser => new GenericUser(['id' => $id]);
        Gate::swap(new AccessGate(app(), static fn (): null => null));
        Gate::define('Use:Example', static fn (Authenticatable $user): bool => $user->getAuthIdentifier() === 7);

        $this->assertTrue(CapellAbility::allowsFor($account(7), 'Use:Example'));
        $this->assertFalse(CapellAbility::allowsFor($account(8), 'Use:Example'));
        $this->assertFalse(CapellAbility::allowsFor(null, 'Use:Example'));
        $this->assertTrue(CapellAbility::allowsFor(new class
        {
            public function can(string $permission): bool
            {
                return $permission === 'Use:Example';
            }
        }, 'Use:Example'));
    }

    public function test_links_go_to_the_panel_the_application_made(): void
    {
        $this->assertSame('backoffice', AdminPanelEntrypoint::panel());
        $this->assertSame($this->backoffice()->getPath(), AdminPanelEntrypoint::panelPath());

        config(['capell.install.mode' => 'standalone', 'capell-admin.path' => 'control']);

        $this->assertSame('control', AdminPanelEntrypoint::panelPath());
    }

    /** A closure written in the application's own code, which refuses everybody. */
    private function applicationRule(): Closure
    {
        return Closure::bind(static fn (Authenticatable $user): bool => false, null, HostMember::class);
    }

    /** @return array{Site, Site} */
    private function twoSites(): array
    {
        return [Site::factory()->createOne(), Site::factory()->createOne()];
    }

    /** @return list<int> */
    private function keys(Model ...$people): array
    {
        $keys = array_map(static fn (Model $person): int => (int) $person->getKey(), array_values($people));
        sort($keys);

        return $keys;
    }
}
