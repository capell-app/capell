<?php

declare(strict_types=1);

use Capell\Admin\Actions\Links\ResolveTypedLinkAction;
use Capell\Admin\Actions\Links\SearchPageLinksAction;
use Capell\Admin\Data\Links\PageLinkData;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->english = Language::factory()->english()->createOne(['default' => true]);
    $this->site = linkSite('bakery.test');
    test()->actingAsAdmin();
});

function linkSite(string $domain, ?string $path = null): Site
{
    return Site::factory()->language(test()->english)->withTranslations(languages: test()->english, siteDomainData: [
        'default' => true, 'domain' => $domain, 'scheme' => 'https', 'path' => $path,
    ])->createOne();
}

/** @param  array<string, mixed>  $attributes */
function linkPage(string $title, string $address, ?Site $site = null, array $attributes = []): Page
{
    $page = Page::factory()->site($site ?? test()->site)
        ->withTranslations(languages: test()->english, data: ['title' => $title], slug: $address)
        ->createOne(['name' => $title, 'visible_from' => now()->subDay(), ...$attributes]);
    defer()->invoke();

    return $page;
}

/** @return list<string> */
function pagesOffered(string $search = ''): array
{
    return array_map(
        static fn (PageLinkData $link): string => $link->title . ' ' . $link->address,
        SearchPageLinksAction::run($search, (int) test()->site->getKey()),
    );
}

it('turns what people type into an address that works', function (string $typed, string $address): void {
    $link = ResolveTypedLinkAction::run($typed);

    expect($link->address)->toBe($address)->and($link->problem)->toBeNull();
})->with([
    'www in capitals, with a path' => ['WWW.Example.com/menu?day=1', 'https://WWW.Example.com/menu?day=1'],
    'spaces around it' => ["  https://example.com\u{00A0}", 'https://example.com'],
    'a place on the page' => ['#prices', '#prices'],
    'an email with a subject' => ['mailto:shop@example.com?subject=Order', 'mailto:shop@example.com?subject=Order'],
    'a number copied from a contact card' => ["\u{202A}+44 (0)20 7946-0958\u{202C}", 'tel:+442079460958'],
    'a phone link with spaces' => ['TEL: 020 7946 0958', 'tel:02079460958'],
]);

it('refuses an address the public page would drop, and says why', function (string $typed, string $problem): void {
    $link = ResolveTypedLinkAction::run($typed, (int) $this->site->getKey());

    expect($link->address)->toBeNull()
        ->and($link->problem)->toBe(str_replace(':typed', $typed, $problem));
})->with([
    'script' => ['javascript:alert(1)', fn (): string => (string) __('capell-admin::link_box.problems.unusable')],
    'script split by a tab' => ["java\tscript:alert(1)", fn (): string => (string) __('capell-admin::link_box.problems.unusable')],
    'script split by an invisible mark' => ["java\u{200B}script:alert(1)", fn (): string => (string) __('capell-admin::link_box.problems.unusable')],
    'data' => ['data:text/html,x', fn (): string => (string) __('capell-admin::link_box.problems.unusable')],
    'another site without its scheme' => ['//example.com', fn (): string => (string) __('capell-admin::link_box.problems.unusable')],
    'half a web address' => ['https://', fn (): string => (string) __('capell-admin::link_box.problems.unusable')],
    'website without https' => ['example.com/menu', fn (): string => (string) __('capell-admin::link_box.problems.needs_https')],
    'half an email address' => ['shop@', fn (): string => (string) __('capell-admin::link_box.problems.email')],
    'phone link without a number' => ['tel:the shop', fn (): string => (string) __('capell-admin::link_box.problems.phone')],
    'nothing by that name' => ['weddings', fn (): string => (string) __('capell-admin::link_box.problems.no_page')],
]);

it('matches a word to a page only when exactly one live page fits', function (): void {
    linkPage('Get in touch', '/contact');
    linkPage('Prices', '/shop/prices');
    linkPage('Menu', '/menu');
    linkPage('Christmas menu', '/christmas/menu');
    linkPage('Weddings', '/weddings', attributes: ['visible_from' => now()->addWeek()]);
    $resolve = static fn (string $typed): ?string => ResolveTypedLinkAction::run($typed, (int) test()->site->getKey())->address;
    $problem = static fn (string $typed): ?string => ResolveTypedLinkAction::run($typed, (int) test()->site->getKey())->problem;

    expect($resolve('Contact'))->toBe('/contact')
        ->and($resolve('get in touch'))->toBe('/contact')
        ->and($resolve('shop/prices'))->toBe('/shop/prices')
        ->and($problem('menu'))->toBe(__('capell-admin::link_box.problems.several_pages', ['typed' => 'menu']))
        ->and($problem('weddings'))->toBe(__('capell-admin::link_box.problems.no_page', ['typed' => 'weddings']))
        ->and($resolve('c_ntact'))->toBeNull()
        ->and($resolve('%'))->toBeNull();
});

it('gives the address visitors use on a site kept under a folder', function (): void {
    $this->site = linkSite('example.test', '/bakery');
    linkPage('Contact', '/contact');

    expect(pagesOffered('cont'))->toBe(['Contact /bakery/contact']);
});

it('offers only pages of this site that the person may see', function (): void {
    $limited = Blueprint::factory()->page()->create();
    $limited->syncRoleRestrictions([Role::create(['name' => 'accounts', 'guard_name' => 'web'])->id]);
    linkPage('Contact', '/contact');
    linkPage('Contact wholesale', '/contact-wholesale', attributes: ['blueprint_id' => $limited->getKey()]);
    linkPage('Contact the other shop', '/other', linkSite('other.test'));
    linkPage('Contact, old', '/old')->delete();

    expect(pagesOffered('contact'))->toBe(['Contact /contact', 'Contact wholesale /contact-wholesale']);

    Permission::findOrCreate('ViewAny:Page');
    $editor = test()->createUserWithPermission('ViewAny:Page');
    $editor->assignedSiteIds = collect([(int) $this->site->getKey()]);

    test()->actingAs($editor);

    expect(pagesOffered('contact'))->toBe(['Contact /contact'])
        ->and(ResolveTypedLinkAction::run('contact-wholesale', (int) $this->site->getKey())->address)->toBeNull();

    $editor->assignedSiteIds = collect();

    expect(pagesOffered('contact'))->toBe([]);

    $withoutPages = test()->createUser();
    $withoutPages->assignedSiteIds = collect([(int) $this->site->getKey()]);

    test()->actingAs($withoutPages);

    expect(pagesOffered('contact'))->toBe([]);
});

it('links a phone number that starts with neither 0 nor +', function (string $typed, string $address): void {
    expect(ResolveTypedLinkAction::run($typed, (int) $this->site->getKey())->address)->toBe($address);
})->with([
    'three groups' => ['555 123 4567', 'tel:5551234567'],
    'brackets and a dash' => ['(555) 123-4567', 'tel:5551234567'],
    'a leading 1' => ['1 800 555 0100', 'tel:18005550100'],
    'dots' => ['555.123.4567', 'tel:5551234567'],
    'the fewest digits' => ['555-0100', 'tel:5550100'],
    'the most digits' => ['123456789012345', 'tel:123456789012345'],
]);

it('does not take other figures for a phone number', function (string $typed): void {
    linkPage('Prices', '/prices');
    $link = ResolveTypedLinkAction::run($typed, (int) $this->site->getKey());

    expect($link->address)->toBeNull()->and($link->problem)->not->toBeNull();
})->with([
    'a year' => ['2026'],
    'two years' => ['2026-2027'],
    'a date, year first' => ['2026-12-22'],
    'a date, day first' => ['22.12.2026'],
    'a date that starts with 0' => ['01.02.2026'],
    'a short date that starts with 0' => ['01-02-26'],
    'a date with spaces' => ['22 12 2026'],
    'a date without spaces' => ['20261222'],
    'too few digits' => ['555 010'],
    'too many digits' => ['1234567890123456'],
    'a computer address' => ['192.168.10.20'],
    'digits and words' => ['555 123 4567 ext 2'],
]);

it('prefers a live page to a phone number, even when its name is a number', function (): void {
    linkPage('555 0100', '/our-story');

    expect(ResolveTypedLinkAction::run('555 0100', (int) $this->site->getKey())->address)->toBe('/our-story')
        ->and(ResolveTypedLinkAction::run('555 0101', (int) $this->site->getKey())->address)->toBe('tel:5550101');
});
