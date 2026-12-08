<?php

declare(strict_types=1);

use Capell\Core\Support\Browser\ClipboardScript;
use Capell\Tests\Support\ClipboardScriptRunner;

it('copies through a selected hidden field on a plain-HTTP host, where the Clipboard API is missing', function (): void {
    $outcome = ClipboardScriptRunner::run(ClipboardScript::copy(json_encode('composer remove capell-app/installer', JSON_THROW_ON_ERROR)), 'missing');

    expect($outcome['error'])->toBeNull()
        ->and($outcome['result'])->toBeTrue()
        ->and($outcome['execCommand'])->toBe([['command' => 'copy', 'value' => 'composer remove capell-app/installer', 'selected' => true]])
        ->and($outcome['leftoverFields'])->toBe(0)
        // The hidden field takes focus only to be selected, then hands it back without scrolling, so a keyboard user keeps their place.
        ->and($outcome['focus'])->toBe([['target' => 'field', 'preventScroll' => true], ['target' => 'button', 'preventScroll' => true]])
        ->and($outcome['focusReturned'])->toBeTrue()
        ->and($outcome['fieldStyles'][0])->toMatchArray(['position' => 'fixed', 'top' => '0', 'left' => '0']);
});

it('uses the Clipboard API when the browser offers it', function (): void {
    $outcome = ClipboardScriptRunner::run(ClipboardScript::copy(json_encode('https://example.test/file.pdf', JSON_THROW_ON_ERROR)), 'works');

    expect($outcome['error'])->toBeNull()
        ->and($outcome['result'])->toBeTrue()
        ->and($outcome['writeText'])->toBe(['https://example.test/file.pdf'])
        ->and($outcome['execCommand'])->toBe([])
        ->and($outcome['focus'])->toBe([])
        ->and($outcome['focusReturned'])->toBeTrue();
});

it('falls back to the hidden field when the browser refuses clipboard access', function (): void {
    $outcome = ClipboardScriptRunner::run(ClipboardScript::copy(json_encode('diagnostics', JSON_THROW_ON_ERROR)), 'denied');

    expect($outcome['error'])->toBeNull()
        ->and($outcome['result'])->toBeTrue()
        ->and($outcome['writeText'])->toBe(['diagnostics'])
        ->and($outcome['execCommand'])->toBe([['command' => 'copy', 'value' => 'diagnostics', 'selected' => true]])
        ->and($outcome['leftoverFields'])->toBe(0)
        ->and($outcome['focusReturned'])->toBeTrue();
});
