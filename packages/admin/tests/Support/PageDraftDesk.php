<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** A live page on a site with an Author and two Editors, who have the roles Capell creates. */
final class PageDraftDesk
{
    public Site $site;

    public Person $author;

    public Person $editor;

    public Person $colleague;

    public Page $page;

    public function __construct()
    {
        config(['permission.teams' => true, 'auth.providers.users.model' => Person::class]);
        resolve(PermissionRegistrar::class)->teams = true;
        AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
        EnsureCapellPermissionsAction::run();
        SeedDefaultRolesAction::run();

        $this->site = Site::factory()->withTranslations()->createOne();
        $this->author = $this->personOn($this->site, 'Ada Author', RolePreset::Author);
        $this->editor = $this->personOn($this->site, 'Ed Editor', RolePreset::Editor);
        $this->colleague = $this->personOn($this->site, 'Cleo Colleague', RolePreset::Editor);
        $this->page = $this->pageNamed('Opening hours');
        $this->signIn($this->editor);
    }

    public function close(): void
    {
        auth()->logout();
        resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
        resolve(PermissionRegistrar::class)->teams = false;
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function personOn(Site $site, string $name, RolePreset $role): Person
    {
        $person = new Person;
        $person->forceFill(['name' => $name, 'email' => fake()->unique()->safeEmail(), 'password' => 'password'])->save();
        $person->assignRoleForSite($site, Role::query()->where('name', $role->roleName())->firstOrFail());

        return $person->refresh();
    }

    /** @param  array<string, mixed>  $attributes */
    public function pageNamed(string $name, array $attributes = []): Page
    {
        return Page::factory()->site($this->site)->withTranslations(expectPresent($this->site->siteDomains->first())->language)
            ->createOne(['name' => $name, 'meta' => ['note' => 'live'], 'visible_from' => now()->subDay(), 'visible_until' => null, ...$attributes])
            ->refresh();
    }

    public function signIn(Person $person): void
    {
        resolve(PermissionRegistrar::class)->setPermissionsTeamId($this->site->getKey());
        auth()->login($person->refresh());
    }

    /** @return array<string, array<string, mixed>> Two parts of a draft that change a page made by pageNamed(). */
    public function twoParts(string $name = 'Opening hours'): array
    {
        return [
            'name' => ['from' => $name, 'to' => 'Winter hours'],
            'meta' => ['from' => ['note' => 'live'], 'to' => ['note' => 'draft']],
        ];
    }

    /** Every row of a page that visitors are served from, as the database holds it. */
    public function liveRows(Page $page): string
    {
        return (string) json_encode([
            DB::table(TableName::resolve('pages'))->where('id', $page->id)->get(),
            DB::table(TableName::resolve('translations'))->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->get(),
            DB::table(TableName::resolve('page_urls'))->where('pageable_id', $page->id)->get(),
            DB::table('stored_events')->where('aggregate_uuid', $page->uuid)->count(),
        ]);
    }
}
