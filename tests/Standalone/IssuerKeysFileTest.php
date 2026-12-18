<?php

declare(strict_types=1);

use Capell\Core\Support\Marketplace\TrustedMarketplaceIssuerKeys;

/*
 * TrustedMarketplaceIssuerKeys drops any entry that is not "key id => base64 32-byte Ed25519 key"
 * without an error. A pasted key in another shape (for example the App's verifier-key object with
 * a public_key field) or with a lost character would leave issuer enforcement off while the file
 * looks pinned, so every committed entry must survive that filter.
 */
it('commits only issuer keys that Core actually trusts', function (): void {
    $path = dirname(__DIR__, 2) . '/packages/core/resources/marketplace/issuer-keys.json';
    $file = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);

    expect($file)->toBeArray()
        ->and(array_keys($file))->toBe(['description', 'keys'])
        ->and($file['keys'])->toBeArray();

    $trusted = new TrustedMarketplaceIssuerKeys($path)->pinned();

    expect(array_keys($trusted))->toBe(array_map(strval(...), array_keys($file['keys'])));
});
