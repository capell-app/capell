<?php

declare(strict_types=1);

use Capell\Core\Actions\Redirects\CreateAutomaticRedirectAction;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;

it('creates a permanent automatic redirect from an old url to a page', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne();

    $created = CreateAutomaticRedirectAction::run($page, $language, '/old', '/new');

    expect($created)->toBeTrue()
        ->and(PageUrl::query()->where('url', '/old')->first())
        ->type->toBe(UrlTypeEnum::Redirect)
        ->is_manual->toBeFalse()
        ->status_code->toBe(RedirectStatusCodeEnum::Permanent)
        ->target_url->toBe('/new');
});

it('uses the configured automatic redirect status code', function (): void {
    config()->set('capell-redirects.auto_redirects.status_code', RedirectStatusCodeEnum::Temporary->value);
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne();

    CreateAutomaticRedirectAction::run($page, $language, '/old', '/new');

    expect(PageUrl::query()->where('url', '/old')->first())
        ->status_code->toBe(RedirectStatusCodeEnum::Temporary);
});

it('updates an existing automatic redirect to the current page url', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne();
    PageUrl::factory()
        ->site($page->site)
        ->language($language)
        ->page($page)
        ->state([
            'url' => '/old',
            'target_url' => '/previous-current-url',
            'type' => UrlTypeEnum::Redirect,
            'is_manual' => false,
        ])
        ->createOne();

    expect(CreateAutomaticRedirectAction::run($page, $language, '/old', '/current-url'))->toBeTrue()
        ->and(PageUrl::query()->where('url', '/old')->sole())
        ->target_url->toBe('/current-url');
});

it('does not overwrite an existing manual redirect', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne();
    PageUrl::factory()
        ->manualRedirect()
        ->site($page->site)
        ->language($language)
        ->state(['url' => '/old', 'target_url' => '/manual-target'])
        ->create();

    $created = CreateAutomaticRedirectAction::run($page, $language, '/old', '/new');

    expect($created)->toBeFalse()
        ->and(PageUrl::query()->where('url', '/old')->count())->toBe(1)
        ->and(PageUrl::query()->where('url', '/old')->first())
        ->is_manual->toBeTrue()
        ->target_url->toBe('/manual-target');
});

it('does not create a redirect when source and current url match', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne();

    $created = CreateAutomaticRedirectAction::run($page, $language, '/same', '/same');

    expect($created)->toBeFalse()
        ->and(PageUrl::query()->where('url', '/same')->exists())->toBeFalse();
});

it('leaves every earlier address one step from the page, also when it goes back to one of them', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne();
    $addresses = fn (): array => PageUrl::query()->whereMorphedTo('pageable', $page)->redirects()
        ->orderBy('url')->pluck('target_url', 'url')->all();

    CreateAutomaticRedirectAction::run($page, $language, '/one', '/two');
    CreateAutomaticRedirectAction::run($page, $language, '/two', '/three');

    expect($addresses())->toBe(['/one' => '/three', '/two' => '/three']);

    CreateAutomaticRedirectAction::run($page, $language, '/three', '/one');

    expect($addresses())->toBe(['/three' => '/one', '/two' => '/one']);
});

it('moves a page on when older data gives another page one of its old addresses as well', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne();
    $other = Page::factory()->site($page->site)->createOne();
    CreateAutomaticRedirectAction::run($page, $language, '/one', '/two');
    // Saving a second use of an address is refused today, so only older data can hold one.
    PageUrl::factory()->site($page->site)->language($language)->page($other)->state(['url' => '/one'])->makeOne()->saveQuietly();

    CreateAutomaticRedirectAction::run($page, $language, '/two', '/three');

    expect(PageUrl::query()->where('url', '/one')->sole()->pageable_id)->toBe($other->id)
        ->and(PageUrl::query()->where('url', '/two')->sole()->target_url)->toBe('/three');
});
