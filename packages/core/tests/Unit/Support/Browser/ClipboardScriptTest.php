<?php

declare(strict_types=1);

use Capell\Core\Support\Browser\ClipboardScript;
use Capell\Tests\Support\ClipboardScriptRunner;

it('copies through a selected hidden field on a plain-HTTP host, where the Clipboard API is missing', function (): void {
    $outcome = ClipboardScriptRunner::run(ClipboardScript::copy(json_encode('composer remove capell-app/installer', JSON_THROW_ON_ERROR)), 'missing');

    expect($outcome['error'])->toBeNull()
        ->and($outcome['result'])->toBeTrue()
        ->and($outcome['execCommand'])->toBe([['command' => 'copy', 'value' => 'composer remove capell-app/installer', 'selected' => true]])
        ->and($outcome['leftoverFields'])->toBe(0);
});

it('uses the Clipboard API when the browser offers it', function (): void {
    $outcome = ClipboardScriptRunner::run(ClipboardScript::copy(json_encode('https://example.test/file.pdf', JSON_THROW_ON_ERROR)), 'works');

    expect($outcome['error'])->toBeNull()
        ->and($outcome['result'])->toBeTrue()
        ->and($outcome['writeText'])->toBe(['https://example.test/file.pdf'])
        ->and($outcome['execCommand'])->toBe([]);
});

it('falls back to the hidden field when the browser refuses clipboard access', function (): void {
    $outcome = ClipboardScriptRunner::run(ClipboardScript::copy(json_encode('diagnostics', JSON_THROW_ON_ERROR)), 'denied');

    expect($outcome['error'])->toBeNull()
        ->and($outcome['result'])->toBeTrue()
        ->and($outcome['writeText'])->toBe(['diagnostics'])
        ->and($outcome['execCommand'])->toBe([['command' => 'copy', 'value' => 'diagnostics', 'selected' => true]])
        ->and($outcome['leftoverFields'])->toBe(0);
});
