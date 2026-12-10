<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Support\ResponsiveVisibilityGuard;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\get;

use Sinnbeck\DomAssertions\Asserts\AssertElement;
use Sinnbeck\DomAssertions\Asserts\BaseAssert;
use Sinnbeck\DomAssertions\Support\DomParser;

uses(CreatesAdminUser::class)->group('admin');

it('keeps the site and tool controls in the topbar at every width and never in the sidebar', function (bool $editPage): void {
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
                    // Large screens only; below lg the site rows sit in the Tools menu.
                    ->has('class', 'max-lg:hidden')
                    ->doesntHave('class', 'hidden')
                    ->containsText($site->name)
                    ->find('[aria-current="true"]'))
                ->find('[data-capell-header-actions]', fn (AssertElement $actions): BaseAssert => $actions
                    ->doesntHave('class', 'max-lg:hidden')
                    ->doesntHave('class', 'hidden')
                    ->find('[data-capell-header-menu] [data-capell-apps-trigger]')
                    ->find('button[data-capell-tools-trigger]'))
                ->find('.fi-global-search-ctn input[type="search"]')
                ->find('.fi-user-menu-trigger'),
        );

    $html = $response->getContent();
    assert(is_string($html));
    $xpath = new DOMXPath(DomParser::new($html)->getDocument());

    // One copy of each control, so nothing is duplicated into the slide-out sidebar for narrow screens.
    $wrappers = $xpath->query('//*[@data-capell-site-switcher or @data-capell-header-actions or @data-capell-site-preview or @data-capell-mobile-header]');
    assert($wrappers instanceof DOMNodeList);

    expect($wrappers->length)->toBe(2);

    foreach ($wrappers as $wrapper) {
        assert($wrapper instanceof DOMElement);
        expect(ResponsiveVisibilityGuard::hasConflict($wrapper->getAttribute('class')))->toBeFalse();
    }

    $inSidebar = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-sidebar ")]//*[@data-capell-site-switcher or @data-capell-header-actions or @data-capell-site-preview]');
    assert($inSidebar instanceof DOMNodeList);

    expect($inSidebar->length)->toBe(0);

    // Below lg the site switcher becomes Tools rows: switch to the other site, and preview the current one.
    $siteRows = $xpath->query('//*[@data-capell-header-actions]//*[@data-capell-mobile-site-rows][contains(concat(" ", normalize-space(@class), " "), " lg:hidden ")]//*[@data-capell-site-row]');
    assert($siteRows instanceof DOMNodeList);

    expect($siteRows->length)->toBe(2);

    // The site, then the search box, then Tools, so the reading order matches the header: preview, search, tools, user menu.
    $topbarOrder = [];
    $topbarNodes = $xpath->query('//*[contains(@class, "fi-topbar-end")]//*[@data-capell-header-actions or @data-capell-site-switcher or contains(@class, "fi-global-search-ctn")]');
    assert($topbarNodes instanceof DOMNodeList);

    foreach ($topbarNodes as $node) {
        assert($node instanceof DOMElement);
        $topbarOrder[] = $node->hasAttribute('data-capell-header-actions')
            ? 'actions'
            : ($node->hasAttribute('data-capell-site-switcher') ? 'sites' : 'search');
    }

    expect(array_values(array_unique($topbarOrder)))->toBe(['sites', 'search', 'actions']);

    // Workspaces open in a labelled Filament modal, and the vendor clear-cache trash button is gone.
    $dialogs = $xpath->query('//*[starts-with(@id, "admin-workspaces-")][@role="dialog"]');
    assert($dialogs instanceof DOMNodeList);

    expect($dialogs->length)->toBe(1)
        ->and($html)->toContain(__('capell-admin::workspace.switcher_tools.modal_heading'))
        ->and($html)->toContain(__('capell-admin::workspace.switcher_tools.modal_description'))
        ->and($html)->not->toContain('filament-clear-cache');

    $searches = $xpath->query('//input[starts-with(@id, "admin-workspace-search-") or starts-with(@id, "capell-header-navigation-search-")]');
    assert($searches instanceof DOMNodeList);
    $searchIds = [];

    foreach ($searches as $search) {
        assert($search instanceof DOMElement);
        $searchIds[] = $search->getAttribute('id');
    }

    expect($searchIds)->toHaveCount(2)
        ->and(array_unique($searchIds))->toHaveCount(2);

    foreach ($searchIds as $id) {
        $labels = $xpath->query('//label[@for="' . $id . '"]');
        assert($labels instanceof DOMNodeList);
        expect($labels->length)->toBe(1);
    }
})->with([
    'dashboard' => false,
    'page edit' => true,
]);

it('shows Preview site in the topbar on large screens and in the Tools menu below lg', function (): void {
    test()->actingAsAdmin();

    $language = Language::factory()->createOne();
    $site = Site::factory()->language($language)->withTranslations()->createOne(['name' => 'Only Site']);
    SiteDomain::factory()->for($site)->default()->createOne(['domain' => 'only.example.test']);

    $response = get('/admin');
    throw_unless($response instanceof TestResponse, RuntimeException::class, 'Expected the admin route to return an HTTP test response.');

    $label = __('capell-admin::generic.preview_site');

    $response
        ->assertOk()
        ->assertElementExists(
            '.fi-topbar-end',
            fn (AssertElement $topbar): BaseAssert => $topbar
                ->find('a[data-capell-site-preview]', fn (AssertElement $preview): BaseAssert => $preview
                    ->has('aria-label', $label)
                    ->has('target', '_blank')
                    ->has('class', 'max-lg:hidden'))
                ->find('[data-capell-header-actions] [data-capell-mobile-site-rows]', fn (AssertElement $rows): BaseAssert => $rows
                    ->has('class', 'lg:hidden')
                    ->find('a[data-capell-site-preview-row]', fn (AssertElement $preview): BaseAssert => $preview
                        ->has('href', 'http://only.example.test')
                        ->has('target', '_blank')
                        ->containsText($label))),
        );

    $html = $response->getContent();
    assert(is_string($html));
    $xpath = new DOMXPath(DomParser::new($html)->getDocument());
    $previews = $xpath->query('//*[@data-capell-site-preview]');
    $inSidebar = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-sidebar ")]//*[@data-capell-site-preview or @data-capell-header-actions]');
    assert($previews instanceof DOMNodeList && $inSidebar instanceof DOMNodeList);

    expect($previews->length)->toBe(1)
        ->and($inSidebar->length)->toBe(0);
});

it('leaves no unlabelled icon in the header: Tools open by name from the account menu at every width', function (): void {
    test()->actingAsAdmin();

    $response = get('/admin');
    throw_unless($response instanceof TestResponse, RuntimeException::class, 'Expected the admin route to return an HTTP test response.');

    $response
        ->assertOk()
        ->assertElementExists(
            '.fi-topbar-end',
            fn (AssertElement $topbar): BaseAssert => $topbar
                ->find('.fi-global-search-ctn input[type="search"]')
                ->find('.fi-user-menu-trigger'),
        );

    $html = $response->getContent();
    assert(is_string($html));
    $xpath = new DOMXPath(DomParser::new($html)->getDocument());

    // The Tools button is out of sight at every width; it stays in the page, over the account icon, as the menu's anchor.
    $triggers = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-topbar-end ")]//button[@data-capell-tools-trigger]');
    assert($triggers instanceof DOMNodeList);
    $trigger = $triggers->item(0);
    assert($trigger instanceof DOMElement);

    expect($triggers->length)->toBe(1)
        ->and($trigger->getAttribute('style'))->toContain('visibility: hidden')->toContain('pointer-events: none')
        ->and($trigger->getAttribute('aria-hidden'))->toBe('true')
        ->and($trigger->getAttribute('class'))->not->toContain('max-sm:');

    // Every other header button carries a visible name.
    $headerButtons = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-topbar-end ")]//button[not(@data-capell-tools-trigger)][not(ancestor::*[contains(@class, "fi-dropdown-panel")])][not(contains(@class, "fi-user-menu-trigger"))]');
    assert($headerButtons instanceof DOMNodeList);
    foreach ($headerButtons as $button) {
        assert($button instanceof DOMElement);
        expect(trim($button->textContent))->not->toBe('', 'Unlabelled header button: ' . $button->ownerDocument?->saveHTML($button));
    }

    // The account menu carries one Tools entry, at every width, that opens the Tools menu.
    $toolsItems = $xpath->query('//*[@*[contains(., "[data-capell-tools-trigger]")] and @x-show]');
    assert($toolsItems instanceof DOMNodeList);
    $toolsItem = $toolsItems->item(0);
    assert($toolsItem instanceof DOMElement);

    expect($toolsItems->length)->toBe(1)
        ->and($toolsItem->textContent)->toContain(__('capell-admin::button.site_tools'))
        ->and($toolsItem->getAttribute('x-show'))->not->toContain('phone');
});
