<?php

declare(strict_types=1);

use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\Frontend\Support\Security\PublicLivewireScripts;

it('empties the session token on the Livewire runtime tag and nothing else', function (string $tag): void {
    $html = '<body><script src="/other.js" data-csrf="keep-me"></script>' . $tag . '</body>';

    $sanitised = PublicLivewireScripts::withoutSessionToken($html);

    expect($sanitised)
        ->toContain('data-csrf=""')
        ->toContain('data-update-uri="/livewire/update"')
        ->toContain('data-csrf="keep-me"')
        ->not->toContain('abc123');
})->with([
    'double-quoted' => ['<script src="/livewire/livewire.js" data-csrf="abc123" data-module-url="/livewire" data-update-uri="/livewire/update"></script>'],
    'single-quoted' => ["<script src='/livewire/livewire.js' data-csrf='abc123' data-module-url='/livewire' data-update-uri=\"/livewire/update\"></script>"],
    'attribute order changed' => ['<script data-update-uri="/livewire/update" data-module-url="/livewire" data-csrf="abc123" src="/livewire/livewire.js"></script>'],
]);

it('leaves HTML without the Livewire runtime tag alone', function (): void {
    $html = '<body><script data-csrf="abc123"></script></body>';

    expect(PublicLivewireScripts::withoutSessionToken($html))->toBe($html);
});

it('produces a tag the shared cache accepts', function (): void {
    $html = '<body><script src="/livewire/livewire.js" data-csrf="abc123" data-module-url="/livewire" data-update-uri="/livewire/update"></script></body>';
    $inspector = resolve(PublicHtmlSafetyInspector::class);

    expect($inspector->containsBakedCsrfToken($html))->toBeTrue()
        ->and($inspector->containsBakedCsrfToken(PublicLivewireScripts::withoutSessionToken($html)))->toBeFalse();
});
