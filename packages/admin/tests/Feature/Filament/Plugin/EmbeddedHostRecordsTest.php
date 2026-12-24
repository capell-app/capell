<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\Models\HostMember;
use Capell\Admin\Actions\Notifications\ResolveDefaultPackageOperationRecipientsAction;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Policies\RolePolicy;
use Capell\Admin\Policies\UserPolicy;
use Capell\Admin\Support\Diagnostics\Checks\EarlierUserNameCheck;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Support\Permissions\EmbeddedExtensionPermissions;
use Capell\Admin\Support\Upgrade\RefreshAdminPanelUpgradeTask;
use Capell\Admin\Tests\Fixtures\Permissions\AuthorWritingPermissions;
use Capell\Admin\Tests\Fixtures\Permissions\EditorOnlyPermissions;
use Capell\Admin\Tests\Support\HostPanelTestCase;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\AdminResourceResolver;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Mockery;
use RuntimeException;

/** What Capell reads, tells and leaves alone in an application that has it in its own panel. */
final class EmbeddedHostRecordsTest extends HostPanelTestCase
{
    public function test_an_extension_gives_the_default_roles_what_it_declares_and_the_applications_roles_nothing(): void
    {
        $site = Site::factory()->createOne();
        $people = [
            'administrator' => $this->withCapellRole(RoleTemplate::Administrator, $site),
            'editor' => $this->withCapellRole(RoleTemplate::Editor, $site),
            'author' => $this->withCapellRole(RoleTemplate::Author, $site),
            'host editor' => $this->withHostRole('editor'),
        ];
        $before = $this->hostRoleTables();
        $may = fn (string $permission): array => array_keys(array_filter(
            $people,
            static fn (HostMember $person): bool => PermissionTeamContext::run($site->getKey(), static fn (): bool => CapellAbility::allowsFor($person, $permission), $person),
        ));

        $this->assertSame([], $may('fixture.write-articles'));

        foreach (['vendor/writing' => AuthorWritingPermissions::class, 'vendor/editing' => EditorOnlyPermissions::class] as $name => $permissions) {
            CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(name: $name, overrides: ['contributes' => [['type' => 'permission', 'class' => $permissions]]])));
            CapellCore::forcePackageInstalled($name);
        }

        $this->app->forgetInstance(EmbeddedExtensionPermissions::class);

        $this->assertSame(['administrator', 'editor', 'author'], $may('fixture.write-articles'));
        $this->assertSame(['administrator', 'editor'], $may('fixture.for-editor'));
        $this->assertSame([], $may('fixture.for-nobody'));
        $this->assertTrue(CapellAbility::allowsFor($this->owner(), 'fixture.for-nobody'));
        $this->assertSame($before, $this->hostRoleTables());
    }

    /** Capell lends these policies to an application without its own. Being Capell's owner adds nothing there. */
    public function test_the_owner_gains_nothing_over_the_applications_accounts(): void
    {
        $owner = $this->owner();
        $stranger = $this->withHostRole('admin');

        $this->assertTrue(new UserPolicy()->viewAny($owner));
        $this->assertFalse(new UserPolicy()->delete($owner, $stranger));
        $this->assertFalse(new UserPolicy()->update($owner, $stranger));
        $this->assertFalse(new RolePolicy()->viewAny($owner));
        $this->assertFalse(new RolePolicy()->create($owner));
        $this->assertNotContains(UserResource::class, $this->backoffice()->getResources());
    }

    public function test_package_alerts_go_to_capells_owners_without_reading_every_account(): void
    {
        $owner = $this->owner();
        $this->withCapellRole(RoleTemplate::Administrator, null);
        $tools = $this->withHostRole('admin');
        $tools->forceFill([DeveloperTools::COLUMN => true])->save();

        $this->assertSame([$owner->getKey()], ResolveDefaultPackageOperationRecipientsAction::run()->modelKeys());
    }

    public function test_the_applications_menu_opens_when_capells_part_of_it_fails(): void
    {
        $site = Site::factory()->createOne();
        $this->actingAs($this->withCapellRole(RoleTemplate::Author, $site));
        $this->app->bind(EmbeddedExtensionPermissions::class, static fn () => throw new RuntimeException('An extension is broken.'));
        Exceptions::fake();

        $this->get('/backoffice')->assertOk()->assertSee('Acme operations overview');

        Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'An extension is broken.');
    }

    /** While an earlier release was installed the application stored its people under another name. */
    public function test_the_doctor_and_an_upgrade_name_the_rows_the_application_no_longer_finds(): void
    {
        $member = $this->withHostRole('admin');
        $this->assertStringNotContainsString('model_has_roles', resolve(EarlierUserNameCheck::class)->check()->message);

        DB::table('model_has_roles')->update(['model_type' => 'User']);
        $before = $this->hostRoleTables();
        $check = resolve(EarlierUserNameCheck::class)->check();

        $this->assertTrue($check->passed);
        $this->assertStringContainsString('model_has_roles.model_type (1)', $check->message);
        $this->assertStringContainsString(HostMember::class, $check->message);

        $kernel = Mockery::mock(Kernel::class);
        $kernel->allows('call')->andReturn(0);
        $kernel->allows('output')->andReturn('');
        $this->app->instance(Kernel::class, $kernel);
        $context = new UpgradeContext([], [], []);
        resolve(RefreshAdminPanelUpgradeTask::class)->run($context);
        $this->assertContains($check->message, $context->takeNotes());
        $this->assertSame($before, $this->hostRoleTables());
        $this->assertFalse($member->hasRole('admin'));
    }

    public function test_a_pages_edit_link_is_found_in_whichever_panel_has_capell(): void
    {
        $page = Page::factory()->createOne();
        $resolver = Mockery::mock(AdminResourceResolver::class);
        $resolver->allows('hasPageResource')->andReturnFalse();
        $this->app->instance(AdminResourceResolver::class, $resolver);

        $this->assertStringContainsString('/backoffice/pages/' . $page->getKey() . '/edit', (string) GetEditPageResourceUrlAction::run($page));
    }
}
