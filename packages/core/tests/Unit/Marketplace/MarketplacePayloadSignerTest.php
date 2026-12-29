<?php

declare(strict_types=1);

use Capell\Core\Support\Marketplace\MarketplacePayloadSigner;

it('canonicalizes marketplace payloads with recursively sorted object keys', function (): void {
    $signer = new MarketplacePayloadSigner;

    expect($signer->canonicalJson([
        'zeta' => true,
        'alpha' => [
            'delta' => 4,
            'beta' => 2,
        ],
        'items' => [
            ['name' => 'second', 'id' => 2],
            ['name' => 'first', 'id' => 1],
        ],
    ]))->toBe('{"alpha":{"beta":2,"delta":4},"items":[{"id":2,"name":"second"},{"id":1,"name":"first"}],"zeta":true}');
});

it('creates prefixed marketplace signatures and signed payload metadata', function (): void {
    $signer = new MarketplacePayloadSigner;

    $payload = $signer->signedPayload([
        'event_type' => 'extension_health_report',
        'instance_id' => 'install-123',
    ], 'secret');
    $signedText = sprintf(
        '{"event_type":"extension_health_report","instance_id":"install-123","signature_algorithm":"hmac-sha256","signature_issued_at":"%s","signature_nonce":"%s"}',
        $payload['signature_issued_at'],
        $payload['signature_nonce'],
    );

    expect($payload['signature_algorithm'])->toBe('hmac-sha256')
        ->and($payload['signature_nonce'])->toBeString()
        ->and($payload['signature_issued_at'])->toBeString()
        ->and($payload['signature'])->toBe('sha256=' . hash_hmac('sha256', $signedText, 'secret'))
        ->and($signer->verify($payload, 'secret'))->toBeTrue();
});

it('verifies legacy raw marketplace hashes as well as prefixed signatures', function (): void {
    $signer = new MarketplacePayloadSigner;
    $payload = [
        'alert_id' => 'trusted-runtime-alert',
        'severity' => 'warning',
        'category' => 'compatibility',
    ];
    $hash = hash_hmac('sha256', '{"alert_id":"trusted-runtime-alert","category":"compatibility","severity":"warning"}', 'secret');

    expect($signer->verify($payload, 'secret', 'sha256=' . $hash))->toBeTrue()
        ->and($signer->verify($payload, 'secret', $hash))->toBeTrue()
        ->and($signer->verify($payload, 'other-secret', $hash))->toBeFalse()
        ->and($signer->rawSignature($payload, 'secret'))->toBe($hash);
});
