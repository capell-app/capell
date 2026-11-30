<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Support\ResponsiveVisibilityGuard;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\get;

use Sinnbeck\DomAssertions\Asserts\AssertElement;
use Sinnbeck\DomAssertions\Asserts\BaseAssert;
use Sinnbeck\DomAssertions\Support\DomParser;

uses(CreatesAdminUser::class)->group('admin');

it('keeps mobile header controls in navigation and desktop controls in the topbar', function (bool $editPage): void {
    test()->actingAsAdmin();

    $settings = AdminSettings::instance();
    $settings->enable_header_navigation_tree = true;
    $settings->save();

    $language = Language::factory()->createOne();
    $site = Site::factory()->language($language)->withTranslations()->createOne(['name' => 'Editorial Site With A Long Name']);
    // The switcher is for installs with more than one site; a single site gets a plain preview link instead.
    Site::factory()->language($language)->withTranslations()->createOne(['name' => 'Second Site']);
    $page = $editPage ? Page::factory()->site($site)->withTranslations()->createOne() : null;
    $url = $page instanceof Page ? EditPage::getUrl(['record' => $page->getRouteKey()]) : '/admin';

    $response = get($url . '?site=' . $site->getKey());
    throw_unless($response instanceof TestResponse, RuntimeException::class, 'Expected the admin route to return an HTTP test response.');

    $response
        ->assertOk()
        ->assertElementExists(
            '.fi-topbar-end',
            fn (AssertElement $topbar): BaseAssert => $topbar
                ->find('[data-capell-site-switcher]', fn (AssertElement $switcher): BaseAssert => $switcher
                    ->has('class', 'block max-lg:hidden')
                    ->doesntHave('class', 'hidden'))
                ->find('[data-capell-header-actions]', fn (AssertElement $actions): BaseAssert => $actions
                    ->has('class', 'flex max-lg:hidden')
                    ->doesntHave('class', 'hidden'))
                ->find('.fi-global-search-ctn input[type="search"]')
                ->find('.fi-user-menu-trigger'),
        )
        ->assertElementExists(
            '.fi-sidebar-nav [data-capell-mobile-header]',
            fn (AssertElement $mobile): BaseAssert => $mobile
                ->has('class', 'flex flex-wrap lg:hidden')
                ->find('[data-capell-site-switcher]', fn (AssertElement $switcher): BaseAssert => $switcher
                    ->doesntHave('class', 'hidden')
                    ->containsText($site->name)
                    ->find('[aria-current="true"]'))
                ->find('[data-capell-header-actions]', fn (AssertElement $actions): BaseAssert => $actions
                    ->has('class', 'flex')
                    ->doesntHave('class', 'hidden')
                    ->find('button[aria-label="' . __('capell-admin::workspace.switcher_tools.open') . '"]')
                    ->find('button[title="' . __('capell-admin::button.site_tools') . '"]')),
        );

    $html = $response->getContent();
    assert(is_string($html));
    $xpath = new DOMXPath(DomParser::new($html)->getDocument());
    $wrappers = $xpath->query('//*[@data-capell-site-switcher or @data-capell-header-actions or @data-capell-mobile-header]');
    assert($wrappers instanceof DOMNodeList);

    expect($wrappers->length)->toBe(5);

    foreach ($wrappers as $wrapper) {
        assert($wrapper instanceof DOMElement);
        expect(ResponsiveVisibilityGuard::hasConflict($wrapper->getAttribute('class')))->toBeFalse();
    }

    // Workspaces, tools, then the site, all before the search box, so the first-time reading order is left to right.
    $topbarOrder = [];
    $topbarNodes = $xpath->query('//*[contains(@class, "fi-topbar-end")]//*[@data-capell-header-actions or @data-capell-site-switcher or contains(@class, "fi-global-search-ctn")]');
    assert($topbarNodes instanceof DOMNodeList);

    foreach ($topbarNodes as $node) {
        assert($node instanceof DOMElement);
        $topbarOrder[] = $node->hasAttribute('data-capell-header-actions')
            ? 'actions'
            : ($node->hasAttribute('data-capell-site-switcher') ? 'sites' : 'search');
    }

    expect(array_values(array_unique($topbarOrder)))->toBe(['actions', 'sites', 'search']);

    // Workspaces open in a labelled Filament modal, one per header, and the vendor clear-cache trash button is gone.
    $dialogs = $xpath->query('//*[starts-with(@id, "admin-workspaces-")][@role="dialog"]');
    assert($dialogs instanceof DOMNodeList);

    expect($dialogs->length)->toBe(2)
        ->and($html)->toContain(__('capell-admin::workspace.switcher_tools.modal_heading'))
        ->and($html)->toContain(__('capell-admin::workspace.switcher_tools.modal_description'))
        ->and($html)->not->toContain('filament-clear-cache');

    $panels = $xpath->query('//*[@data-capell-mobile-header]//*[@x-ref="panel"]');
    assert($panels instanceof DOMNodeList);

    // Sites, tools and the navigation tree are dropdown panels; workspaces is a modal and has none.
    expect($panels->length)->toBe(3);

    foreach ($panels as $panel) {
        assert($panel instanceof DOMElement);
        expect($panel->hasAttribute('x-float.placement.bottom-end.size.flip.shift.teleport.offset')
            || $panel->hasAttribute('x-float.placement.left-start.size.flip.shift.teleport.offset'))->toBeTrue();
    }

    $searches = $xpath->query('//input[starts-with(@id, "admin-workspace-search-") or starts-with(@id, "capell-header-navigation-search-")]');
    assert($searches instanceof DOMNodeList);
    $searchIds = [];

    foreach ($searches as $search) {
        assert($search instanceof DOMElement);
        $searchIds[] = $search->getAttribute('id');
    }

    expect($searchIds)->toHaveCount(4)
        ->and(array_unique($searchIds))->toHaveCount(4);

    foreach ($searchIds as $id) {
        $labels = $xpath->query('//label[@for="' . $id . '"]');
        assert($labels instanceof DOMNodeList);
        expect($labels->length)->toBe(1);
    }
})->with([
    'dashboard' => false,
    'page edit' => true,
]);
