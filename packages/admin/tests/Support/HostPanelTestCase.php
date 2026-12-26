<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use Acme\HostPanel\HostPanelProvider;
use Acme\HostPanel\Models\HostMember;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Override;
use RuntimeException;

/**
 * Capell as a guest in the "backoffice" panel of an application whose people have roles of the application's own.
 */
abstract class HostPanelTestCase extends AdminTestCase
{
    private const array ROLE_TABLES = ['roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions'];

    /** @var array<string, class-string<Model>> */
    private array $earlierMorphMap = [];

    private bool $earlierMorphRule = false;

    protected function setUp(): void
    {
        // Both are kept for the whole test process, so an earlier test must not decide what is seen here.
        $this->earlierMorphMap = Relation::morphMap();
        $this->earlierMorphRule = Relation::requiresMorphMap();
        Relation::morphMap([], merge: false);
        Relation::requireMorphMap(false);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Relation::morphMap($this->earlierMorphMap, merge: false);
        Relation::requireMorphMap($this->earlierMorphRule);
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

        $app->make(Repository::class)->set('auth.providers.users.model', HostMember::class);
    }

    protected function backoffice(): Panel
    {
        return Filament::getPanel('backoffice') ?? throw new RuntimeException('The application has no backoffice panel.');
    }

    /** The address holds no name, so a search for a name finds only the person who has it. */
    protected function member(string $name = 'Host person'): HostMember
    {
        return HostMember::query()->create(['name' => $name, 'email' => fake()->unique()->numerify('person-########@example.test'), 'password' => 'not-used']);
    }

    protected function owner(): HostMember
    {
        $owner = $this->withCapellRole(RoleTemplate::Administrator, null);
        $owner->forceFill([DeveloperTools::COLUMN => true])->save();

        return $owner;
    }

    /** @param  Site|null  $site  null for every site */
    protected function withCapellRole(RoleTemplate $role, ?Site $site, string $name = 'Host person'): HostMember
    {
        $member = $this->member($name);
        $site instanceof Site
            ? resolve(UserAccess::class)->assignOnSite($member, $site, $role->value)
            : resolve(UserAccess::class)->assignGlobally($member, $role->value);

        return $member;
    }

    /** Stored as the application stored it before Capell was added: under the name of its model. */
    protected function withHostRole(string $name): HostMember
    {
        $member = $this->member();
        $role = DB::table('roles')->where('name', $name)->value('id')
            ?? DB::table('roles')->insertGetId(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => HostMember::class, 'model_id' => $member->getKey()]);

        return $member;
    }

    /** Everything in the application's own role and permission tables, to compare with later. */
    protected function hostRoleTables(): string
    {
        return json_encode(array_map(
            static fn (string $table): array => DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->all(),
            self::ROLE_TABLES,
        ), JSON_THROW_ON_ERROR);
    }
}
