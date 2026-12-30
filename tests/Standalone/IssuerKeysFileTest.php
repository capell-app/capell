<?php

declare(strict_types=1);

use Capell\Core\Support\Marketplace\TrustedMarketplaceIssuerKeys;

/*
 * A key entry in a wrong form fails here. The form is "key id => base64 of a 32-byte Ed25519 public
 * key"; an object with a public_key field or a value with a lost character is not.
 */
it('holds only issuer keys that Core can read', function (): void {
    $path = TrustedMarketplaceIssuerKeys::defaultPath();
    $keys = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR)['keys'] ?? null;

    expect($keys)->toBeArray()
        ->and(array_keys(new TrustedMarketplaceIssuerKeys($path)->pinned()))->toBe(array_keys($keys));
});
