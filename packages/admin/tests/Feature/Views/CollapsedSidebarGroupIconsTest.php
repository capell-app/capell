<?php

declare(strict_types=1);

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\SidebarCollapseEnum;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class)->group('admin');

function renderAdminWithSidebar(SidebarCollapseEnum $mode): TestResponse
{
    test()->actingAsAdmin();

    $settings = AdminSettings::instance();
    $settings->sidebar_collapsible = $mode;
    $settings->save();

    $site = Site::factory()->language(Language::factory()->createOne())->withTranslations()->createOne();

    $response = get('/admin?site=' . $site->getKey());
    throw_unless($response instanceof TestResponse, RuntimeException::class, 'Expected the admin route to return an HTTP test response.');

    return $response->assertOk();
}

it("shows one icon per sidebar group in the collapsed rail, opening that group's items", function (): void {
    $response = renderAdminWithSidebar(SidebarCollapseEnum::Collapsible);

    foreach ([NavigationGroupEnum::Website, NavigationGroupEnum::Settings] as $group) {
        $response->assertElementExists(
            '.fi-sidebar-group[data-group-label="' . $group->getLabel() . '"] .fi-sidebar-group-dropdown-trigger-btn',
            fn ($trigger) => $trigger->has('aria-label', $group->getLabel()),
        );
    }
});

it('keeps groups without icons when the sidebar never collapses to a rail', function (SidebarCollapseEnum $mode): void {
    renderAdminWithSidebar($mode)
        ->assertElementExists('.fi-sidebar-group[data-group-label="' . NavigationGroupEnum::Settings->getLabel() . '"]')
        ->assertDontSee('fi-sidebar-group-dropdown-trigger-btn', escape: false);
})->with([
    'never collapses' => [SidebarCollapseEnum::None],
    'hides fully' => [SidebarCollapseEnum::FullyCollapsible],
]);
