<?php

declare(strict_types=1);

use Capell\Frontend\Contracts\Fragments\PublicFragmentUrlResolver;
use Capell\Frontend\Data\Fragments\PublicFragmentReferenceData;
use Capell\Frontend\Exceptions\PublicFragmentReferenceInvalid;
use Capell\Frontend\Support\Fragments\PublicFragmentUrlResolverRegistry;

it('gives a fragment an address only through the package that owns it', function (): void {
    // As a package does it: bind a resolver and tag it.
    app()->bind('tests.fragment-owner', static fn (): PublicFragmentUrlResolver => new class implements PublicFragmentUrlResolver
    {
        public function owner(): string
        {
            return 'owning-package';
        }

        public function url(PublicFragmentReferenceData $reference): string
        {
            return '/_owning-package/' . $reference->contentVersion;
        }
    });
    app()->tag('tests.fragment-owner', PublicFragmentUrlResolver::TAG);
    app()->forgetScopedInstances();

    $reference = static fn (string $owner): PublicFragmentReferenceData => new PublicFragmentReferenceData(
        owner: $owner,
        formatVersion: 1,
        pageableType: 'page',
        pageableId: 41,
        siteId: 7,
        languageId: 3,
        contentVersion: 'version-1',
        ownerContext: [],
    );
    $addresses = resolve(PublicFragmentUrlResolverRegistry::class);

    expect($addresses->url($reference('owning-package')))->toBe('/_owning-package/version-1')
        ->and(fn (): string => $addresses->url($reference('another-package')))->toThrow(PublicFragmentReferenceInvalid::class);
});
