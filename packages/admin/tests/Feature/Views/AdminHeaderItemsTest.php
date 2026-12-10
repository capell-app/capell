<?php

declare(strict_types=1);

use Capell\Admin\Contracts\AdminTools\HeaderMenuItem;
use Capell\Admin\Enums\AdminHeaderItemEnum;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Feature\Views\Fixtures\FixtureAskAiHeaderMenuItem;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Sinnbeck\DomAssertions\Support\DomParser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

uses(CreatesAdminUser::class)->group('admin');

function createPreviewableSite(): void
{
    $language = Language::factory()->createOne();
    $site = Site::factory()->language($language)->withTranslations()->createOne(['name' => 'Only Site']);
    SiteDomain::factory()->for($site)->default()->createOne(['domain' => 'only.example.test']);
}

function headerItemsXPath(): DOMXPath
{
    $response = get('/admin');
    throw_unless($response instanceof TestResponse, RuntimeException::class, 'Expected the admin route to return an HTTP test response.');
    $response->assertOk();

    $html = $response->getContent();
    assert(is_string($html));

    return new DOMXPath(DomParser::new($html)->getDocument());
}

function headerItemCount(DOMXPath $xpath, string $query): int
{
    $nodes = $xpath->query($query);
    assert($nodes instanceof DOMNodeList);

    return $nodes->length;
}

function hasUserMenuTrigger(DOMXPath $xpath, DOMElement $element): bool
{
    $triggers = $xpath->query('.//*[contains(@class, "fi-user-menu-trigger")]', $element);

    return $triggers instanceof DOMNodeList && $triggers->length > 0;
}

/** @param  array<string, bool>  $items */
function saveHeaderItems(array $items): void
{
    $settings = AdminSettings::instance();
    $settings->header_items = $items;
    $settings->save();
}

const TOPBAR = '//*[contains(concat(" ", normalize-space(@class), " "), " fi-topbar-end ")]';
const TOOLS_MENU = TOPBAR . '//*[@data-capell-header-menu]';

it('shows preview site, search, tools and the user menu in the header, with the apps grid and package entries inside Tools', function (): void {
    test()->actingAsAdmin();
    app()->tag([FixtureAskAiHeaderMenuItem::class], HeaderMenuItem::TAG);
    createPreviewableSite();

    $xpath = headerItemsXPath();

    expect(headerItemCount($xpath, TOPBAR . '//*[@data-capell-site-preview]'))->toBe(1)
        ->and(headerItemCount($xpath, TOPBAR . '//*[contains(@class, "fi-global-search-ctn")]'))->toBe(1)
        ->and(headerItemCount($xpath, TOPBAR . '//button[@data-capell-tools-trigger]'))->toBe(1)
        ->and(headerItemCount($xpath, TOPBAR . '//*[contains(@class, "fi-user-menu-trigger")]'))->toBe(1)
        // Moved into Tools: the apps grid and package entries are rows of the Tools menu, not header buttons.
        ->and(headerItemCount($xpath, TOOLS_MENU . '//*[@data-capell-apps-trigger]'))->toBe(1)
        ->and(headerItemCount($xpath, TOOLS_MENU . '//*[@data-fixture-ask-ai]'))->toBe(1)
        ->and(headerItemCount($xpath, TOPBAR . '//*[@data-fixture-ask-ai][not(ancestor::*[@data-capell-header-menu])]'))->toBe(0)
        ->and(headerItemCount($xpath, TOPBAR . '//button[@aria-label="' . __('capell-admin::workspace.switcher_tools.open') . '"]'))->toBe(0);
});

it('hides a header item the site has switched off', function (string $key, string $query): void {
    test()->actingAsAdmin();
    app()->tag([FixtureAskAiHeaderMenuItem::class], HeaderMenuItem::TAG);
    createPreviewableSite();

    expect(headerItemCount(headerItemsXPath(), $query))->toBeGreaterThan(0);

    saveHeaderItems([$key => false]);
    app()->forgetInstance(AdminSettings::class);

    expect(headerItemCount(headerItemsXPath(), $query))->toBe(0);
})->with([
    // In the topbar on large screens and as a Tools row below lg; the switch removes both.
    'preview site' => [AdminHeaderItemEnum::SitePreview->value, TOPBAR . '//*[@data-capell-site-preview or @data-capell-site-preview-row]'],
    'search' => [AdminHeaderItemEnum::Search->value, TOPBAR . '//*[contains(@class, "fi-global-search-ctn")]'],
    'apps' => [AdminHeaderItemEnum::Apps->value, TOOLS_MENU . '//*[@data-capell-apps-trigger]'],
    'package entry' => ['fixture_ask_ai', TOOLS_MENU . '//*[@data-fixture-ask-ai]'],
]);

it('gives a signed-in non-administrator the header with a Tools menu holding the apps grid and package entries', function (): void {
    Role::findOrCreate('panel_user', 'web');
    test()->actingAsRole('panel_user');
    app()->tag([FixtureAskAiHeaderMenuItem::class], HeaderMenuItem::TAG);
    // Lockdown is for administrators to lift; it must not turn everyone else's Tools button into its control.
    $lockdown = resolve(LockdownStore::class);
    $lockdown->activateFor(test()->authenticatedUser());

    try {
        $xpath = headerItemsXPath();
    } finally {
        $lockdown->deactivate();
    }

    $tools = TOPBAR . '//*[@data-capell-header-actions]';

    // In the topbar: Tools and the user menu. This user has no site, so no Preview site, and no searchable
    // resource, so Filament shows no Search box.
    expect(headerItemCount($xpath, $tools . '//button[@data-capell-tools-trigger]'))->toBe(1)
        ->and(headerItemCount($xpath, $tools . '//button[@title="' . __('capell-admin::button.disable_lockdown_tooltip') . '"]'))->toBe(0)
        ->and(headerItemCount($xpath, TOPBAR . '//*[contains(@class, "fi-user-menu-trigger")]'))->toBe(1)
        // In Tools: the apps grid and the package entry.
        ->and(headerItemCount($xpath, TOOLS_MENU . '//*[@data-capell-apps-trigger][contains(@class, "fi-dropdown-list-item")]'))->toBe(1)
        ->and(headerItemCount($xpath, TOOLS_MENU . '//*[@data-fixture-ask-ai]'))->toBe(1)
        ->and(headerItemCount($xpath, TOPBAR . '//*[@data-capell-apps-trigger or @data-fixture-ask-ai][not(ancestor::*[@data-capell-header-actions])]'))->toBe(0)
        // Not for them: the administrator site tools.
        ->and(headerItemCount($xpath, $tools . '//*[@*[name()="wire:click"]="clearCache"]'))->toBe(0);
});

it('lists every header item on the admin settings page, on by default, and saves a switched-off item', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    app()->tag([FixtureAskAiHeaderMenuItem::class], HeaderMenuItem::TAG);

    $page = Livewire::test(SettingsPage::class)->assertSuccessful();

    foreach ([...array_map(fn (AdminHeaderItemEnum $item): string => $item->value, AdminHeaderItemEnum::cases()), 'fixture_ask_ai'] as $key) {
        $page->assertFormFieldExists('admin.header_items.' . $key)
            ->assertSet('data.admin.header_items.' . $key, true);
    }

    $page->fillForm(['admin' => ['header_items' => ['search' => false]]])
        ->call('save')
        ->assertHasNoFormErrors();

    app()->forgetInstance(AdminSettings::class);
    $settings = AdminSettings::instance();

    expect($settings->showsHeaderItem('search'))->toBeFalse()
        ->and($settings->showsHeaderItem('apps'))->toBeTrue()
        ->and($settings->showsHeaderItem('fixture_ask_ai'))->toBeTrue();
});

it('leaves only the menu button, search, Tools and the user menu in the topbar below lg, with Preview site inside Tools', function (): void {
    test()->actingAsAdmin();
    app()->tag([FixtureAskAiHeaderMenuItem::class], HeaderMenuItem::TAG);
    createPreviewableSite();

    $xpath = headerItemsXPath();
    $children = $xpath->query(TOPBAR . '/*');
    assert($children instanceof DOMNodeList);
    $onPhones = [];

    foreach ($children as $child) {
        assert($child instanceof DOMElement);
        $classes = preg_split('/\s+/', trim($child->getAttribute('class'))) ?: [];

        // A control marked max-lg:hidden (or plain hidden) is not shown below the lg breakpoint.
        if (array_intersect($classes, ['max-lg:hidden', 'hidden']) !== []) {
            continue;
        }

        $onPhones[] = match (true) {
            in_array('fi-global-search-ctn', $classes, true) => 'search',
            $child->hasAttribute('data-capell-header-actions') => 'tools',
            in_array('fi-user-menu', $classes, true) || hasUserMenuTrigger($xpath, $child) => 'user menu',
            default => $child->getAttribute('class') ?: $child->nodeName,
        };
    }

    expect($onPhones)->toBe(['search', 'tools', 'user menu'])
        // The menu button opens the sidebar from the start of the topbar.
        ->and(headerItemCount($xpath, '//*[contains(@class, "fi-topbar-open-sidebar-btn")]'))->toBeGreaterThan(0)
        ->and(headerItemCount($xpath, TOOLS_MENU . '/ancestor::*[1]//*[@data-capell-mobile-site-rows][contains(concat(" ", normalize-space(@class), " "), " lg:hidden ")]//a[@data-capell-site-preview-row]'))->toBe(1);
});

it('hides the account menu Tools entry on large screens when Tools would open nothing there', function (): void {
    Role::findOrCreate('panel_user', 'web');
    $language = Language::factory()->createOne();
    $sites = collect(['first.example.test', 'second.example.test'])->map(function (string $domain) use ($language): Site {
        $site = Site::factory()->language($language)->withTranslations()->createOne();
        SiteDomain::factory()->for($site)->default()->createOne(['domain' => $domain]);

        return $site;
    });
    // Not a global administrator, but assigned to both sites, so the phone-only site rows are the only Tools rows.
    $user = test()->createUserWithRole('panel_user');
    $user->assignedSiteIds = $sites->map(fn (Site $site): int => (int) $site->getKey());

    test()->actingAs($user);
    saveHeaderItems([AdminHeaderItemEnum::Apps->value => false]);
    app()->forgetInstance(AdminSettings::class);

    $xpath = headerItemsXPath();

    // The Tools wrapper is hidden from the large breakpoint up.
    expect(headerItemCount($xpath, TOPBAR . '//*[@data-capell-tools][contains(concat(" ", normalize-space(@class), " "), " lg:hidden ")]//button[@data-capell-tools-trigger]'))->toBe(1);

    $items = $xpath->query('//*[@x-show="shown"][@*[contains(., "[data-capell-tools-trigger]")]]');
    assert($items instanceof DOMNodeList);
    $item = $items->item(0);
    assert($item instanceof DOMElement);
    $state = $item->getAttribute('x-data');

    // Run the entry's own check against a page where that wrapper is hidden, then shown.
    $script = <<<'JS_WRAP'
    const [state] = process.argv.slice(1);
    const result = {};
    for (const [name, offsetParent] of [['hidden', null], ['shown', {}]]) {
        globalThis.document = { querySelector: () => ({ closest: () => ({ offsetParent }) }) };
        const entry = eval('(' + state + ')');
        entry.check();
        result[name] = entry.shown;
    }
    process.stdout.write(JSON.stringify(result));
    JS_WRAP;
    $process = new Process(['node', '-e', $script, $state]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe(['hidden' => false, 'shown' => true]);
});
