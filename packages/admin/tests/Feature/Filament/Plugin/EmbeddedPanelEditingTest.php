<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\HostAccount;
use Acme\HostPanel\HostPanelProvider;
use Acme\HostPanel\HostUserResource\ListHostUsers;
use Capell\Admin\Actions\Dashboard\ResolveFirstRunStateAction;
use Capell\Admin\Actions\Pages\IssuePagePreviewTokenAction;
use Capell\Admin\Data\Dashboard\FirstRunStateData;
use Capell\Admin\Data\Dashboard\FirstRunTaskData;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Http\Middleware\RequireSamePersonAsPage;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\SitePermissionScopeResolver;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Admin\Tests\Support\PostsLivewireUpdates;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Publishing\PublishSentinel;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Component;

use function Livewire\on;

use Override;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens and saves through the addresses a browser uses, in a host's own panel and with a host's own User
 * model. Livewire::test() skips the panel's middleware, which is where a save lost the site it belongs to.
 */
final class EmbeddedPanelEditingTest extends AdminTestCase
{
    use PostsLivewireUpdates;

    /** @var array<string, class-string<Model>> */
    private array $originalMorphMap = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalMorphMap = Relation::morphMap();
        Relation::morphMap(['user' => HostAccount::class]);
    }

    protected function tearDown(): void
    {
        Relation::morphMap($this->originalMorphMap, false);
        parent::tearDown();
    }

    #[TestWith([RoleTemplate::Administrator, false])]
    #[TestWith([RoleTemplate::Editor, false])]
    #[TestWith([RoleTemplate::Administrator, true])]
    #[TestWith([RoleTemplate::Editor, true])]
    public function test_a_page_opens_and_publishes(RoleTemplate $template, bool $onOneSite): void
    {
        $page = $this->pageOn(Site::factory()->createOne());
        Site::factory()->createOne();
        $this->actingAs($onOneSite ? $this->account([$template->value => $page->site]) : $this->everySiteAccount($template));

        $this->update([$this->titled($this->editor($page), 'Saved in the host panel', 'save')])->assertOk();

        $this->assertSame('Saved in the host panel', $page->translations()->sole()->title);
        $this->assertNull(resolve(PermissionRegistrar::class)->getPermissionsTeamId());
    }

    public function test_a_page_is_not_saved_for_somebody_who_signed_in_after_it_was_opened(): void
    {
        $page = $this->pageOn(Site::factory()->createOne());
        $before = $page->translations()->sole()->title;
        $this->actingAs($this->everySiteAccount(RoleTemplate::Editor));
        $opened = $this->titled($this->editor($page), 'Typed by the first person', 'save');

        $this->withHeader(RequireSamePersonAsPage::HEADER, 'the first person')->update([$opened])->assertStatus(419);

        $this->assertSame($before, $page->translations()->sole()->title);
    }

    public function test_an_author_saves_a_page_nobody_can_see_yet_without_publishing_it(): void
    {
        $page = $this->pageOn(Site::factory()->createOne(), live: false);
        $this->actingAs($this->account([RoleTemplate::Author->value => $page->site]));

        $this->update([$this->titled($this->editor($page), 'An author wrote this', 'save')])->assertOk();
        $this->update([$this->titled($this->editor($page), 'An author wrote this', 'saveAndPublish')]);

        $this->assertSame('An author wrote this', $page->translations()->sole()->title);
        $this->assertTrue($page->refresh()->isPending());
    }

    /** The host's own accounts and Capell's roles both count: who may see a draft is asked of each. */
    #[TestWith(['author', 200])]
    #[TestWith(['editor', 200])]
    #[TestWith(['host account without a role in Capell', 403])]
    #[TestWith(["another site's editor", 403])]
    #[TestWith(['visitor', 302])]
    public function test_a_draft_is_previewed_by_the_people_who_write_on_its_site(string $who, int $status): void
    {
        $page = $this->pageOn(Site::factory()->theme(Theme::factory()->defaultMeta()->createOne())->withTranslations()->createOne(), live: false);
        $this->app?->instance(ThemePreviewRendererInterface::class, new class implements ThemePreviewRendererInterface
        {
            #[Override]
            public function render(Theme $theme, Site $site, Page $page, ?Language $language = null, ?SiteDomain $siteDomain = null): Response
            {
                return new Response('draft body');
            }
        });
        $address = IssuePagePreviewTokenAction::run($page);

        if ($who !== 'visitor') {
            $this->actingAs($this->account(match ($who) {
                'author' => [RoleTemplate::Author->value => $page->site],
                'editor' => [RoleTemplate::Editor->value => $page->site],
                "another site's editor" => [RoleTemplate::Editor->value => Site::factory()->createOne()],
                default => [],
            }));
        }

        $response = $this->get($address)->assertStatus($status);
        $status === 200 ? $response->assertSee('draft body') : $response->assertDontSee('draft body');
    }

    public function test_one_sites_editor_cannot_open_or_save_a_page_of_another_site(): void
    {
        $theirs = $this->pageOn(Site::factory()->createOne());
        $other = $this->pageOn(Site::factory()->createOne());
        $live = $other->translations()->sole()->title;
        $this->actingAs($this->everySiteAccount(RoleTemplate::Editor));
        $stolen = $this->titled($this->editor($other), 'Written from the other site', 'save');

        $this->actingAs($this->account([RoleTemplate::Editor->value => $theirs->site]));

        $this->get(PageResource::getUrl('edit', ['record' => $other], panel: 'backoffice'))->assertNotFound();
        $this->get(PageResource::getUrl('edit', ['record' => $other, 'site' => $other->site_id], panel: 'backoffice'))->assertNotFound();
        $this->update([$stolen])->assertNotFound();
        // The same page sent along with one they may save.
        $this->update([$this->titled($this->editor($theirs), 'Their own words', 'save'), $stolen]);

        $this->assertSame($live, $other->translations()->sole()->title);
    }

    /** One Livewire request can carry two screens, and each keeps the role held on its own site. */
    public function test_two_screens_in_one_request_each_keep_their_own_site(): void
    {
        [$editorFirst, $editorLast, $authorFirst, $authorLast] = array_map(
            fn (Site $site): Page => $this->pageOn($site, live: false),
            [$edited = Site::factory()->createOne(), $edited, $written = Site::factory()->createOne(), $written],
        );
        $this->actingAs($this->account([RoleTemplate::Editor->value => $edited, RoleTemplate::Author->value => $written]));
        $publish = fn (Page $page): array => $this->titled($this->editor($page), 'Ready for visitors', 'saveAndPublish');

        $this->update([$publish($editorFirst), $publish($authorLast)]);
        $this->update([$publish($authorFirst), $publish($editorLast)]);

        $this->assertFalse($editorFirst->refresh()->isPending());
        $this->assertFalse($editorLast->refresh()->isPending());
        $this->assertTrue($authorFirst->refresh()->isPending());
        $this->assertTrue($authorLast->refresh()->isPending());
    }

    /** The host's own screens have no Capell site, whatever Capell screen is updated in the same request. */
    public function test_a_host_screen_updated_after_a_capell_screen_is_given_no_site(): void
    {
        $page = $this->pageOn(Site::factory()->createOne());
        $this->actingAs($this->account([RoleTemplate::Editor->value => $page->site]));
        $capell = $this->titled($this->editor($page), 'Saved beside a host screen', 'save');
        $host = $this->snapshots((string) $this->get('/backoffice')->assertOk()->getContent())[0];
        $seen = [];
        on('hydrate', static function (Component $component, array $memo) use (&$seen): void {
            $seen[$memo['path']] = resolve(PermissionRegistrar::class)->getPermissionsTeamId();
        });

        $this->update([$capell, ['snapshot' => $host, 'updates' => [], 'calls' => []]])->assertOk();

        $this->assertSame([sprintf('backoffice/pages/%s/edit', $page->getRouteKey()) => $page->site_id, 'backoffice' => null], $seen);
    }

    /** A record names its site to anyone who guesses its address, so that alone must not choose the site. */
    public function test_a_record_of_a_site_the_person_has_no_role_on_does_not_choose_the_site(): void
    {
        $own = $this->pageOn(Site::factory()->createOne());
        $other = $this->pageOn(Site::factory()->createOne());
        $account = $this->account([RoleTemplate::Editor->value => $own->site]);
        $this->actingAs($account);
        $siteFor = function (Page $page) use ($account): ?int {
            $request = Request::create(PageResource::getUrl('edit', ['record' => $page], panel: 'backoffice'));
            $request->setUserResolver(static fn (): HostAccount => $account);

            $route = Route::getRoutes()->match($request);
            $request->setRouteResolver(static fn () => $route);

            return resolve(SitePermissionScopeResolver::class)->permissionTeamId($request);
        };

        $this->assertSame($own->site_id, $siteFor($own));
        $this->assertSame($own->site_id, $siteFor($other));
    }

    public function test_people_with_every_site_see_every_site_until_they_choose_one(): void
    {
        $first = $this->pageOn(Site::factory()->createOne());
        $second = $this->pageOn(Site::factory()->createOne());
        $this->actingAs($this->everySiteAccount(RoleTemplate::Administrator));
        $list = PageResource::getUrl('index', panel: 'backoffice');

        $this->get($list)->assertOk()->assertSee($first->name)->assertSee($second->name);
        $this->get($list . '?site=' . $second->site_id)->assertOk()->assertDontSee($first->name)->assertSee($second->name);
        // A page opened from a link still opens in its own site.
        $this->get(PageResource::getUrl('edit', ['record' => $first], panel: 'backoffice'))->assertOk();
    }

    public function test_people_with_certain_sites_start_on_one_of_them_and_can_change_to_the_other(): void
    {
        $sites = Site::factory()->count(3)->create();
        $sites->each(static fn (Site $site): SiteDomain => SiteDomain::factory()->site($site)->default()->createOne(['domain' => 'site-' . $site->getKey() . '.test']));
        [$outside, $first, $second] = $sites->map(fn (Site $site): Page => $this->pageOn($site))->all();
        $this->actingAs($this->account([
            RoleTemplate::Author->value => $first->site,
            RoleTemplate::Editor->value => $second->site,
        ]));
        $list = PageResource::getUrl('index', panel: 'backoffice');

        $this->get($list)->assertOk()
            ->assertSee($first->name)
            ->assertDontSee($second->name)
            ->assertDontSee($outside->name)
            ->assertSee(__('capell-admin::generic.use_site_in_admin', ['site' => $second->site->name]))
            ->assertDontSee(__('capell-admin::generic.use_site_in_admin', ['site' => $outside->site->name]));
        $this->get($list . '?site=' . $second->site_id)->assertOk()->assertSee($second->name)->assertDontSee($first->name);

        // With the second site chosen, a page of the first still opens in its own, and the switcher says so.
        // The host's header has no Tools menu to hold the switcher on a small screen, so it is not hidden there.
        $html = (string) $this->get(PageResource::getUrl('edit', ['record' => $first], panel: 'backoffice'))->assertOk()
            ->assertSee(__('capell-admin::generic.site_switcher_label', ['site' => $first->site->name]))
            ->getContent();
        $this->assertMatchesRegularExpression('/<div[^>]*data-capell-site-switcher[^>]*>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<div[^>]*(max-lg:hidden[^>]*data-capell-site-switcher|data-capell-site-switcher[^>]*max-lg:hidden)[^>]*>/', $html);
    }

    public function test_settings_open_when_the_host_has_no_users_screen(): void
    {
        Site::factory()->createOne();
        $administrator = $this->everySiteAccount(RoleTemplate::Administrator);
        // The installer switches this on for the account it is given.
        $administrator->forceFill([DeveloperTools::COLUMN => true])->save();
        $this->actingAs($administrator);

        $this->get('/backoffice/settings')->assertOk();
    }

    /** What an extension's policy asks of the person's model, on every page that draws the menu. */
    public function test_a_screen_that_asks_the_hosts_user_model_for_a_permission_is_answered(): void
    {
        $site = Site::factory()->createOne();
        $author = $this->account([RoleTemplate::Author->value => $site]);
        Gate::policy(HostAccount::class, new class
        {
            public function viewAny(HostAccount $user): bool
            {
                return $user->checkPermissionTo('Update:Page');
            }
        }::class);

        $this->assertTrue(PermissionTeamContext::run($site->getKey(), static fn (): bool => Gate::forUser($author)->allows('viewAny', HostAccount::class)));
        $this->assertFalse(Gate::forUser($this->account([]))->allows('viewAny', HostAccount::class));
    }

    public function test_the_page_editor_keeps_words_as_they_are_typed(): void
    {
        $page = $this->pageOn(Site::factory()->createOne());
        $this->actingAs($this->everySiteAccount(RoleTemplate::Administrator));

        $this->get(PageResource::getUrl('edit', ['record' => $page], panel: 'backoffice'))->assertOk()->assertSee('data-page-editor-autosave', false);
    }

    /** Filament asks before leaving only where the panel says so, and this host's panel does not. */
    public function test_leaving_the_page_editor_with_unsaved_words_asks_first(): void
    {
        $page = $this->pageOn(Site::factory()->createOne());
        $this->actingAs($this->account([RoleTemplate::Editor->value => $page->site]));

        $this->assertFalse(Filament::getPanel('backoffice')?->hasUnsavedChangesAlerts());
        foreach ([PageResource::getUrl('edit', ['record' => $page], panel: 'backoffice'), PageResource::getUrl('create', panel: 'backoffice')] as $url) {
            $this->get($url)->assertOk()->assertSee('setUpFilamentUnsavedDataChangesAlert', false);
        }
    }

    public function test_detail_views_on_capells_screens_write_dates_as_its_lists_do_and_the_hosts_keep_their_own(): void
    {
        $this->actingAs($this->everySiteAccount(RoleTemplate::Administrator));
        Filament::setCurrentPanel('backoffice');
        Filament::bootCurrentPanel();

        $formats = static fn (Schema $schema): array => [$schema->getDefaultDateDisplayFormat(), $schema->getDefaultDateTimeDisplayFormat()];

        $this->assertSame(['j M Y', 'j M Y, H:i'], $formats(Schema::make(new ListPages)));
        $this->assertSame(['M j, Y', 'M j, Y H:i:s'], $formats(Schema::make(new ListHostUsers)));
        // Made first and given its screen later.
        $this->assertSame(['j M Y', 'j M Y, H:i'], $formats(Schema::make()->livewire(new ListPages)));
    }

    /** An application may start its panel itself, after Filament did. */
    public function test_a_panel_started_twice_in_one_request_still_opens_its_screens(): void
    {
        $page = $this->pageOn(Site::factory()->createOne());
        $this->actingAs($this->everySiteAccount(RoleTemplate::Administrator));
        Filament::setCurrentPanel('backoffice');
        Filament::getCurrentPanel()?->boot();
        Filament::getCurrentPanel()?->boot();

        // A section makes the schema of its foot before that has a screen.
        $this->assertSame('M j, Y', Schema::make()->getDefaultDateDisplayFormat());
        $this->assertSame('M j, Y H:i:s', Schema::make()->getDefaultDateTimeDisplayFormat());
        $this->assertSame('j M Y', Schema::make(new ListPages)->getDefaultDateDisplayFormat());
        $this->assertSame('M j, Y', Schema::make(new ListHostUsers)->getDefaultDateDisplayFormat());
        $this->get(PageResource::getUrl('edit', ['record' => $page], panel: 'backoffice'))->assertOk();
    }

    /** A host may call its panel "admin" too; where its sign-in leads is still the host's choice. */
    public function test_signing_in_leads_where_the_host_sends_people(): void
    {
        // A first run with the home page still to do, which is when Capell's own panel opens its editor.
        $this->app->instance(ResolveFirstRunStateAction::class, new class
        {
            public function handle(): FirstRunStateData
            {
                return new FirstRunStateData(isFirstRun: true, tasks: [
                    new FirstRunTaskData('homepage', 'Home page', 'Nobody has edited it.', 'Edit', complete: false, url: 'https://host.test/backoffice/pages/1/edit'),
                ]);
            }
        });
        Filament::setCurrentPanel(Panel::make()->id('admin')->path('elsewhere'));

        Auth::guard('web')->login($this->everySiteAccount(RoleTemplate::Administrator));

        $this->assertNull(session('url.intended'));
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return array_values(array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class ? HostPanelProvider::class : $provider,
            parent::getPackageProviders($app),
        ));
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        HostPanelProvider::$embedded = true;
        $app->make(Repository::class)->set('capell.install.mode', 'embedded');

        parent::getEnvironmentSetUp($app);

        $app->make(Repository::class)->set('auth.providers.users.model', HostAccount::class);
    }

    private function pageOn(Site $site, bool $live = true): Page
    {
        return Page::factory()->site($site)->withTranslations()->createOne([
            'visible_from' => $live ? now()->subDay() : PublishSentinel::draftValue(),
        ]);
    }

    private function everySiteAccount(RoleTemplate $template): HostAccount
    {
        $account = $this->account([]);
        resolve(UserAccess::class)->assignGlobally($account, $template->value);

        return $account;
    }

    /** @param  array<string, Site>  $roles */
    private function account(array $roles): HostAccount
    {
        $account = HostAccount::query()->create(['name' => 'Host person', 'email' => fake()->unique()->safeEmail(), 'password' => 'not-used']);

        foreach ($roles as $template => $site) {
            resolve(UserAccess::class)->assignOnSite($account, $site, $template);
        }

        return $account;
    }

    /** The page editor's Livewire snapshot, as the browser receives it. */
    private function editor(Page $page): string
    {
        return $this->snapshotOf(EditPage::class, PageResource::getUrl('edit', ['record' => $page], panel: 'backoffice'));
    }

    /**
     * Types a title and presses a button.
     *
     * @return array<string, mixed>
     */
    private function titled(string $snapshot, string $title, string $method): array
    {
        $translation = (string) array_key_first(json_decode($snapshot, true)['data']['data'][0]['translations'][0]);

        return [
            'snapshot' => $snapshot,
            'updates' => [sprintf('data.translations.%s.title', $translation) => $title],
            'calls' => [['path' => '', 'method' => $method, 'params' => []]],
        ];
    }
}
