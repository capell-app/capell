<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Frontend\Contracts\FrontendKernelInterface;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Illuminate\Http\Request;

uses(TestingFrontend::class);

it('provides site, page, theme, and language in context', function (): void {
    $theme = Theme::factory()->createOne();
    $site = Site::factory()->theme($theme)->withTranslations()->create();
    $page = Page::factory()->site($site)->home()->withTranslations(slug: '/')->create();
    $domain = $site->siteDomains->first();

    $kernel = resolve(FrontendKernelInterface::class);

    $server = ['HTTP_HOST' => $domain->domain];
    if (($domain->scheme ?? 'https') === 'https') {
        $server['HTTPS'] = 'on';
    }

    $basePath = $domain->path ?? '/';
    $result = $kernel->bootstrap(Request::create($basePath, Symfony\Component\HttpFoundation\Request::METHOD_GET, server: $server));

    $context = expectPresent($result->context);

    expect($context->site()?->is($site))->toBeTrue()
        ->and($context->page()?->is($page))->toBeTrue()
        ->and($context->theme()?->is($theme))->toBeTrue()
        ->and($context->language()?->is($site->language))->toBeTrue();
});
