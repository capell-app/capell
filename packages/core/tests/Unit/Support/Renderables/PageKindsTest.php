<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Renderables\PageKinds;

it('names the extension that brings a page component while it is off, and guesses from the prefix once it is gone', function (): void {
    CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(name: 'capell-app/kitchen-notes', overrides: [
        'displayName' => 'Kitchen Notes',
        'contributes' => [['type' => 'content-widget', 'key' => 'renderable:page:kitchen.recipe', 'providerBucket' => 'runtime']],
    ])));

    expect(resolve(PageKinds::class)->extensionOf('kitchen.recipe'))->toBe('Kitchen Notes')
        ->and(resolve(PageKinds::class)->extensionOf('capell-site-plans::page.plan'))->toBe('Site Plans')
        ->and(resolve(PageKinds::class)->extensionOf('plans.page'))->toBeNull();
});
