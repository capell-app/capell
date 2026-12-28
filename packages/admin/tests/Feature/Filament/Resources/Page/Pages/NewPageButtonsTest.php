<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->language = Language::factory()->createOne();
    test()->site = Site::factory()->recycle(test()->language)->withTranslations()->create();
    test()->blueprint = Blueprint::factory()->page()->create();
    test()->layout = Layout::factory()->createOne();
});

/** @return array{main: list<string>, menu: list<string>} the words somebody reads on the button and behind its arrow */
function newPageButtons(Testable $form): array
{
    $page = $form->instance();
    assert($page instanceof CreatePage);
    $main = [];
    $menu = [];

    foreach ($page->getCachedHeaderActions() as $action) {
        if ($action instanceof ActionGroup) {
            $menu = [...$menu, ...array_filter($action->getFlatActions(), static fn (Action $item): bool => $item->isVisible())];
        } elseif ($action->isVisible()) {
            $main[] = $action;
        }
    }

    $words = static fn (array $actions): array => array_values(array_map(static fn (Action $action): string => is_string($label = $action->getLabel()) ? $label : '', $actions));

    return ['main' => $words($main), 'menu' => $words($menu)];
}

function newPageNamed(string $name): Testable
{
    return Livewire::test(CreatePage::class)->set('data.translations', [])->fillForm([
        'name' => $name,
        'blueprint_id' => test()->blueprint->id,
        'layout_id' => test()->layout->id,
        'translations' => [(string) Str::uuid() => ['language_id' => test()->language->id, 'title' => $name]],
    ]);
}

it('has one main button for a new page, with the rest behind its arrow', function (): void {
    test()->actingAsAdmin();
    $form = newPageNamed('Opening hours');

    expect(newPageButtons($form))->toBe(['main' => ['Publish'], 'menu' => ['Save draft', 'Cancel']])
        // Nothing is left under the form.
        ->and(new ReflectionMethod($form->instance(), 'getFormActions')->invoke($form->instance()))->toBe([]);

    $form->callAction('create')->assertHasNoFormErrors();

    expect(Page::query()->where('name', 'Opening hours')->sole()->isPending())->toBeFalse();
});

it('keeps a new page from visitors when it is saved from behind the arrow', function (): void {
    test()->actingAsAdmin();

    newPageNamed('Not ready')->callAction('createAsDraft')->assertHasNoFormErrors();

    expect(PublishSentinel::isDraftValue(Page::query()->where('name', 'Not ready')->sole()->visible_from))->toBeTrue();
});

it('makes Save draft the one button for somebody who may not publish', function (): void {
    foreach ($permissions = ['ViewAny:Page', 'View:Page', 'Create:Page', 'Update:Page'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $role = Role::findOrCreate('writes-pages', 'web');
    $role->syncPermissions($permissions);

    $writer = test()->createUserWithRole($role);
    $writer->assignedSiteIds = collect([test()->site->getKey()]);

    test()->actingAs($writer);

    expect(newPageButtons(newPageNamed('By a writer')))->toBe(['main' => ['Save draft'], 'menu' => ['Cancel']]);
});
