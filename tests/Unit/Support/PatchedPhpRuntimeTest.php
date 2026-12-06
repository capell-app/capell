<?php

declare(strict_types=1);

use Capell\Tests\Support\PatchedPhpRuntime;

it('returns the evaluated outcome even when the patched file raises a deprecation', function (): void {
    $patchedFile = tempnam(sys_get_temp_dir(), 'capell-patched-') . '.php';
    // A dependency that prints a deprecation on this PHP version used to corrupt the JSON read from stdout.
    file_put_contents($patchedFile, "<?php\ntrigger_error('Patched dependency is deprecated', E_USER_DEPRECATED);\nfunction patchedValue(): int { return 42; }\n");

    try {
        expect(PatchedPhpRuntime::evaluate($patchedFile, "['value' => patchedValue()]"))->toBe(['value' => 42]);
    } finally {
        unlink($patchedFile);
    }
});
