<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Contracts\Agent\AgentAdminTool;
use Capell\Admin\Data\Agent\AgentAdminToolInvocationData;
use Capell\Admin\Data\Agent\AgentAdminToolResultData;
use Capell\Admin\Http\Middleware\ThrottleAgentToolInvocations;
use Capell\Admin\Support\Agent\AgentAdminConfirmationStore;
use Capell\Admin\Support\Agent\AgentAdminToolInvocationService;
use Capell\Admin\Support\Agent\AgentAdminToolRegistry;
use Capell\Core\Data\Agent\AgentToolBindingData;
use Capell\Core\Data\Agent\AgentToolDefinitionData;
use Capell\Core\Enums\Agent\AgentToolBindingType;
use Capell\Core\Enums\Agent\AgentToolEffect;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Security\LockdownStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

it('requires the existing admin session for tool discovery', function (): void {
    test()->getJson(route('capell-admin.agent.tools'))
        ->assertUnauthorized();
});

it('only discovers tools for a site and permissions assigned to the current session', function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;

    $assignedSite = Site::factory()->createOne();
    $otherSite = Site::factory()->createOne();
    $user = test()->createUser();
    $panelRole = Role::findOrCreate(Utils::getPanelUserRoleName(), 'web');
    $user->assignedSiteIds = collect([$assignedSite->getKey()]);

    $permission = Permission::findOrCreate('View:Page', 'web');
    $role = Role::findOrCreate('agent-page-viewer', 'web');
    $role->givePermissionTo($permission);
    DB::table('model_has_roles')->insert([
        'role_id' => $panelRole->getKey(),
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->getKey(),
        'team_id' => $assignedSite->getKey(),
    ]);
    DB::table('model_has_roles')->insert([
        'role_id' => $role->getKey(),
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->getKey(),
        'team_id' => $assignedSite->getKey(),
    ]);

    test()->actingAs($user);
    $this->withSession(['capell.current_site_id' => $assignedSite->getKey()]);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($assignedSite->getKey());

    test()->getJson(route('capell-admin.agent.tools'))
        ->assertOk()
        ->assertJsonFragment(['name' => 'admin.page.properties.read'])
        ->assertJsonMissing(['name' => 'admin.page.properties.write']);

    $this->withSession(['capell.current_site_id' => $otherSite->getKey()])
        ->getJson(route('capell-admin.agent.tools'))
        ->assertForbidden();
});

it('uses the only site there is for an administrator of every site, and asks for one as soon as there are two', function (): void {
    test()->actingAsAdmin();

    test()->getJson(route('capell-admin.agent.tools'))->assertStatus(422);

    Site::factory()->createOne();
    test()->getJson(route('capell-admin.agent.tools'))
        ->assertOk()
        ->assertJsonFragment(['name' => 'admin.page.properties.read']);

    Site::factory()->createOne();
    test()->getJson(route('capell-admin.agent.tools'))->assertStatus(422);
});

it('does not take the only site for somebody who has no right to it', function (): void {
    Site::factory()->createOne();
    $user = test()->createUser();
    $user->assignRole(Role::findOrCreate(Utils::getPanelUserRoleName(), 'web'));
    $user->assignedSiteIds = collect();

    test()->actingAs($user);

    test()->getJson(route('capell-admin.agent.tools'))
        ->assertStatus(422)
        ->assertJsonPath('message', __('capell-admin::agent.active_site_required'));
});

it('names the page beside its number when it asks for a confirmation', function (): void {
    $site = Site::factory()->createOne();
    $page = Page::factory()->site($site)->create(['name' => 'Opening times']);
    test()->actingAsAdmin();

    $asked = $this->withSession(['capell.current_site_id' => $site->getKey()])->postJson(route('capell-admin.agent.tools.invoke'), [
        'tool' => 'admin.page.publish',
        'payload' => ['page_id' => $page->getKey()],
    ])->assertOk()->assertJsonPath('mode', 'confirmation_required');

    expect(array_slice((array) $asked->json('data'), 0, 2, true))->toBe(['page_id' => $page->getKey(), 'page_name' => 'Opening times']);
});

it('takes the authenticated user and session from the request rather than the tool payload', function (): void {
    $site = Site::factory()->createOne();
    $user = test()->actingAsAdmin()->authenticatedUser();
    $this->withSession(['capell.current_site_id' => $site->getKey()]);
    $captured = new stdClass;
    $tool = new readonly class($captured) implements AgentAdminTool
    {
        public function __construct(private stdClass $captured) {}

        public function definition(): AgentToolDefinitionData
        {
            return new AgentToolDefinitionData(
                name: 'test.admin.read',
                description: 'Test admin read.',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                effect: AgentToolEffect::Read,
                binding: new AgentToolBindingData(AgentToolBindingType::Endpoint, '/test'),
            );
        }

        public function isAvailable(AgentAdminToolInvocationData $invocation): bool
        {
            return true;
        }

        public function authorize(AgentAdminToolInvocationData $invocation): void
        {
            $this->captured->invocation = $invocation;
        }

        public function preview(AgentAdminToolInvocationData $invocation): AgentAdminToolResultData
        {
            return $this->execute($invocation);
        }

        public function execute(AgentAdminToolInvocationData $invocation): AgentAdminToolResultData
        {
            return new AgentAdminToolResultData(
                ok: true,
                mode: 'executed',
                tool: $invocation->tool,
            );
        }
    };
    $registry = new AgentAdminToolRegistry;
    $registry->register($tool);

    app()->instance(
        AgentAdminToolInvocationService::class,
        new AgentAdminToolInvocationService($registry, new AgentAdminConfirmationStore),
    );

    $this->postJson(route('capell-admin.agent.tools.invoke'), [
        'site_id' => 999999,
        'tool' => 'test.admin.read',
        'payload' => [
            'user_id' => 999999,
            'session_id' => 'forged-session',
        ],
        'confirmation_token' => null,
    ])->assertStatus(422);

    $response = $this->postJson(route('capell-admin.agent.tools.invoke'), [
        'tool' => 'test.admin.read',
        'payload' => [
            'user_id' => 999999,
            'session_id' => 'forged-session',
        ],
        'confirmation_token' => null,
    ]);

    $response->assertOk();

    expect($captured->invocation->tool)->toBe('test.admin.read')
        ->and($captured->invocation->payload['user_id'])->toBe(999999)
        ->and($captured->invocation->user)->toBe($user)
        ->and($captured->invocation->siteId)->toBe($site->getKey())
        ->and($captured->invocation->sessionId)->not->toBe('forged-session');
});

it('does not emit the admin tool schema in public HTML', function (): void {
    test()->get('/')->assertDontSee('capellAgentSchema', false);
});

it('blocks standalone admin routes in lockdown and permits the break-glass user', function (): void {
    $allowed = test()->actingAsAdmin()->authenticatedUser();
    $blocked = test()->actingAsAdmin()->authenticatedUser();
    $store = resolve(LockdownStore::class);
    $store->activateFor($allowed);

    try {
        test()->actingAs($blocked);
        foreach ([
            ['get', route('capell-admin.agent.tools')],
            ['post', route('capell-admin.agent.tools.invoke')],
            ['get', route('capell-admin.api.page-tree')],
            ['post', route('capell-admin.profile.language.update')],
            ['get', route('capell-admin.avatar', ['initials' => 'AB'])],
        ] as [$method, $url]) {
            $response = $method === 'post' ? $this->post($url) : $this->get($url);
            $response->assertStatus(423);
        }

        $site = Site::factory()->createOne();
        test()->actingAs($allowed)->withSession(['capell.current_site_id' => $site->getKey()])
            ->getJson(route('capell-admin.agent.tools'))->assertOk();
    } finally {
        $store->deactivate();
    }
});

it('limits how often one user can invoke admin agent tools', function (): void {
    config()->set('capell-admin.agent.tool_invocations_per_minute', 2);
    test()->actingAsAdmin();

    $invoke = fn (): int => $this->postJson(route('capell-admin.agent.tools.invoke'), ['tool' => 'missing.tool', 'payload' => []])->baseResponse->getStatusCode();

    expect([$invoke(), $invoke()])->not->toContain(429);

    $this->postJson(route('capell-admin.agent.tools.invoke'), ['tool' => 'missing.tool', 'payload' => []])
        ->assertStatus(429)
        ->assertHeader('Retry-After');

    test()->actingAsAdmin();

    expect($invoke())->not->toBe(429);
});

it('enforces the limit when concurrent checks observe the same stale count', function (): void {
    config()->set('capell-admin.agent.tool_invocations_per_minute', 2);

    $limiter = new class(cache()->store('array')) extends RateLimiter
    {
        #[Override]
        public function tooManyAttempts($key, $maxAttempts): bool
        {
            // Simulate requests that all read the count before any increments.
            return false;
        }
    };
    $middleware = new ThrottleAgentToolInvocations($limiter);
    $request = Request::create('/agent-tools', Symfony\Component\HttpFoundation\Request::METHOD_POST, server: ['REMOTE_ADDR' => '192.0.2.123']);
    $next = fn (): Response => new Response(status: 204);

    $statuses = [];
    for ($i = 0; $i < 4; $i++) {
        $statuses[] = $middleware->handle($request, $next)->getStatusCode();
    }

    expect($statuses)->toBe([204, 204, 429, 429]);
});
