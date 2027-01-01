<?php

declare(strict_types=1);

use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Actions\Page\NewPageAction;
use Capell\Admin\Filament\Actions\Table\ReplicatePageAction as RowReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    foreach (RoleTemplate::cases() as $template) {
        foreach (resolve(RoleTemplatePermissions::class)->permissionsFor($template) as $name) {
            Permission::findOrCreate($name, 'web');
        }
    }

    $this->actingAsAdmin();
    $language = Language::factory()->english()->createOne(['default' => true]);
    $site = Site::factory()->language($language)->withTranslations($language)->createOne();
    $this->ordinary = Blueprint::factory()->createOne(['type' => 'page', 'name' => 'Ordinary', 'default' => true]);
    $this->other = Blueprint::factory()->createOne(['type' => 'page', 'name' => 'Another']);
    $this->kept = Blueprint::factory()->createOne(['type' => 'page', 'name' => 'Kept for managers']);
    $this->kept->syncRoleRestrictions([Role::findOrCreate('manager', 'web')->id]);

    $this->page = Page::factory()->createOne(['site_id' => $site->id, 'name' => 'Prices', 'blueprint_id' => $this->ordinary->id]);
    $this->page->translations()->create(['language_id' => $language->id, 'title' => 'Prices', 'content' => '<p>x</p>', 'meta' => ['slug' => 'prices']]);

    SeedRolePresetRolesAction::run();
    $person = User::factory()->createOne();
    $person->assignRole(RolePreset::Author->roleName());

    $author = User::query()->whereKey($person->getKey())->firstOrFail();
    $author->assignedSiteIds = collect([(int) $site->id]);
    $this->actingAs($author);
});

function createPageOfType(int $type): void
{
    $form = Livewire::test(CreatePage::class);
    $key = array_key_first((array) $form->get('data.translations'));
    $form->set('data.name', 'Made')
        ->set(sprintf('data.translations.%s.title', $key), 'Made')
        ->set(sprintf('data.translations.%s.meta.slug', $key), 'made')
        ->set('data.blueprint_id', $type)
        ->call('createAsDraft');
}

it('refuses to copy a page into a type the copy window does not offer', function (string $type): void {
    Livewire::test(ListPages::class)
        ->mountAction(TestAction::make(RowReplicatePageAction::class)->table($this->page))
        ->set('mountedActions.0.data.blueprint_id', $this->{$type}->id)
        ->callMountedAction();

    expect(Page::query()->whereKeyNot($this->page->id)->count())->toBe(0);
})->with(['kept', 'other']);

it('refuses a new page of a type kept for other roles', function (): void {
    createPageOfType($this->kept->id);

    expect(Page::query()->where('blueprint_id', $this->kept->id)->count())->toBe(0);
});

it('still creates a new page of a type open to the person', function (): void {
    createPageOfType($this->ordinary->id);

    expect(Page::query()->where('name', 'Made')->value('blueprint_id'))->toBe($this->ordinary->id);
});

it('does not offer a type kept for other roles under New page', function (): void {
    Livewire::test(ListPages::class)
        ->mountAction(NewPageAction::getDefaultName())
        ->set('mountedActions.0.data.name', 'Made')
        ->set('mountedActions.0.data.blueprint_id', $this->kept->id)
        ->callMountedAction();

    expect(Page::query()->where('blueprint_id', $this->kept->id)->count())->toBe(0);
});
