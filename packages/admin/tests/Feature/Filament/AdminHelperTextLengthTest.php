<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Lang;
use Symfony\Component\Finder\Finder;

/**
 * A field hint is at most two short lines. Every translated hint the foundation's
 * admin forms pass to helperText() or hint() must exist and stay within the limit.
 */
const ADMIN_HINT_MAX_LENGTH = 120;

/**
 * @return array<string, list<string>> translation key => files that use it as a hint
 */
function adminHintTranslationKeys(): array
{
    $root = dirname(__DIR__, 5);
    $keys = [];
    $sources = glob($root . '/packages/*/src', GLOB_ONLYDIR) ?: [];

    throw_if($sources === [], RuntimeException::class, 'No package sources found under ' . $root . '/packages.');

    $files = Finder::create()->files()->name('*.php')->in($sources);

    foreach ($files as $file) {
        preg_match_all(
            "/(?:helperText|hint)\\(\\s*(?:__|\\\$this->translationString)\\(\\s*'([a-z-]+::[A-Za-z0-9_.-]+)'/",
            $file->getContents(),
            $matches,
        );

        foreach ($matches[1] as $key) {
            $keys[$key][] = str_replace($root . '/', '', $file->getPathname());
        }
    }

    ksort($keys);

    return $keys;
}

it('keeps every admin field hint to two short lines', function (): void {
    $root = dirname(__DIR__, 5);
    $registered = Lang::getLoader()->namespaces();

    // The admin test app does not boot every package; read their language files directly.
    foreach (glob($root . '/packages/*/resources/lang', GLOB_ONLYDIR) ?: [] as $path) {
        $namespace = 'capell-' . basename(dirname($path, 2));

        if (! array_key_exists($namespace, $registered)) {
            Lang::addNamespace($namespace, $path);
        }
    }

    $keys = adminHintTranslationKeys();
    $tooLong = [];
    $missing = [];

    foreach ($keys as $key => $files) {
        $text = __($key, [], 'en');

        if (! is_string($text) || $text === $key) {
            $missing[] = $key . ' (' . implode(', ', array_unique($files)) . ')';

            continue;
        }

        if (mb_strlen($text) > ADMIN_HINT_MAX_LENGTH) {
            $tooLong[] = sprintf('%s is %d characters', $key, mb_strlen($text));
        }
    }

    expect(count($keys))->toBeGreaterThan(100)
        ->and($missing)->toBe([])
        ->and($tooLong)->toBe([]);
});
