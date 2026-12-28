<?php

declare(strict_types=1);

use Capell\Frontend\Actions\GetCriticalCssContentAction;
use Capell\Tests\Support\ScriptFixture;

function criticalCssFromBuild(string $css): string
{
    $public = new ScriptFixture;
    $public->write('build/manifest.json', json_encode([
        'resources/css/critical.css' => ['file' => 'assets/critical-1a2b.css', 'src' => 'resources/css/critical.css', 'isEntry' => true],
    ], JSON_THROW_ON_ERROR));
    $public->write('build/assets/critical-1a2b.css', $css);

    app()->usePublicPath($public->root);

    try {
        return GetCriticalCssContentAction::run('resources/css/critical.css', 'build');
    } finally {
        $public->close();
    }
}

it('reads critical css from the built asset', function (): void {
    expect(criticalCssFromBuild('body { color: red; }'))->toBe('body { color: red; }');
});

it('removes validator hostile css from inline critical css without dropping the critical path', function (): void {
    $css = criticalCssFromBuild(implode('', [
        '@supports (((-webkit-hyphens:none)) and (not (margin-trim: inline))) {',
        '*{--tw-border-style:solid}',
        '}',
        '.\\@container, .\\[container-type\\:inline-size\\] { container-type: inline-size; }',
        '.hero{display:grid}',
    ]));

    expect($css)
        ->toContain('@supports (((-webkit-hyphens:none)) and (not (color:rgb(from red r g b))))')
        ->toContain('*{--tw-border-style:solid}')
        ->toContain('.hero{display:grid}')
        ->not->toContain('margin-trim')
        ->not->toContain('container-type');
});
