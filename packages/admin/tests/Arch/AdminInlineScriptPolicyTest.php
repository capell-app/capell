<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Vite;
use Symfony\Component\Finder\Finder;

/**
 * A host can enforce a Content-Security-Policy on the admin panel that runs an inline script only when
 * its tag carries the response's nonce, and never runs an inline event-handler attribute. A view that
 * misses either ships a control that quietly does nothing.
 */

/** @return list<string> the inline script tags and event-handler attributes that policy would block */
function adminInlineScriptOffences(string $source): array
{
    // Comments are not output, and Livewire runs the scripts between these directives itself.
    $source = (string) preg_replace(['/\{\{--.*?--\}\}/s', '/@(script|assets)\b.*?@end\1\b/s'], '', $source);
    $attribute = '(?:"[^"]*"|\'[^\']*\'|\{\{.*?\}\}|\{!!.*?!!\}|[^>"\'])';
    preg_match_all('/<script\b' . $attribute . '*>/s', $source, $scripts);
    preg_match_all('/\son(?:click|dblclick|change|submit|input|focus|blur|load|error|key[a-z]+|mouse[a-z]+|pointer[a-z]+|touch[a-z]+|drag[a-z]*|drop|toggle|scroll|select|reset|paste|play|pause|ended)\s*=\s*["\']/i', $source, $handlers);

    return [
        ...array_values(array_filter($scripts[0], static fn (string $tag): bool => preg_match('/\bsrc\s*=|\bnonce\s*=|\btype\s*=\s*["\']application\/(?:ld\+)?json["\']/i', $tag) !== 1)),
        ...$handlers[0],
    ];
}

it('keeps inline scripts without a nonce and inline event handlers out of every admin view', function (): void {
    $root = dirname(__DIR__, 3);
    $offenders = [];

    foreach ((new Finder)->files()->in([$root . '/admin/resources/views', $root . '/marketplace/resources/views'])->name('*.blade.php') as $file) {
        if (adminInlineScriptOffences($file->getContents()) !== []) {
            $offenders[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
        }
    }

    // Print the nonce as hidden-navigation-initial-state does, or use x-on: for a handler.
    expect($offenders)->toBe([]);
});

it('tells what the policy blocks from what it allows', function (string $source, bool $blocked): void {
    expect(adminInlineScriptOffences($source) !== [])->toBe($blocked);
})->with([
    'bare script' => ['<script>run()</script>', true],
    'script with only a data attribute' => ['<script data-probe>run()</script>', true],
    'inline handler' => ['<select class="wide" onchange="this.form.submit()">', true],
    'inline handler after a bound value' => ["<select\n    id=\"{{ \$record->id }}\"\n    onchange=\"go()\"\n>", true],
    'script with a nonce' => ['<script{!! $nonce !== null ? \' nonce="\' . e($nonce) . \'"\' : \'\' !!}>run()</script>', false],
    'script file' => ['<script src="/admin.js"></script>', false],
    'json data' => ['<script type="application/json">{}</script>', false],
    'Livewire component script' => ['@script<script>run()</script>@endscript', false],
    'Alpine listener' => ['<select x-on:change="$el.form.submit()">', false],
]);

it('prints the response nonce on the hidden navigation script, and none when there is none', function (): void {
    $view = 'capell-admin::components.hidden-navigation-initial-state';

    expect(view($view)->render())->toStartWith('<script')->not->toContain('nonce');

    Vite::useCspNonce('probe-nonce');

    expect(view($view)->render())->toMatch('/^<script\s+nonce="probe-nonce"\s*>/');
});
