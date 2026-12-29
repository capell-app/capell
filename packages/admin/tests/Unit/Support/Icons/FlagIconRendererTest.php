<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Support\FlagIconRenderer as FlagIconRendererContract;
use Capell\Admin\Support\Icons\FlagIconRenderer;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

it('renders a flag glyph without the address package', function (): void {
    $html = resolve(FlagIconRendererContract::class)
        ->render('flag-4x3-fr', 'France', attributes: ['class' => 'flag-renderer-test-class'])
        ->toHtml();

    expect($html)
        ->toContain("\u{1F1EB}\u{1F1F7}")
        ->toContain('aria-label="France"')
        ->toContain('flag-renderer-test-class')
        ->not->toContain('<img')
        ->not->toContain('capell-address');
});

it('renders England, Scotland and Wales with the United Kingdom flag so no browser shows a plain black flag', function (string $code): void {
    $html = resolve(FlagIconRenderer::class)->render($code, 'England')->toHtml();

    expect($html)
        ->toContain("\u{1F1EC}\u{1F1E7}")
        ->not->toContain("\u{1F3F4}")
        ->toContain('aria-label="England"');
})->with(['gb-eng', 'gb-sct', 'gb-wls', 'flag-4x3-gb-eng']);

it('keeps optional address package components out of admin blades', function (): void {
    $bladeFiles = collect(File::allFiles(__DIR__ . '/../../../../resources/views'))
        ->filter(fn (SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.blade.php'));

    expect($bladeFiles)->not->toBeEmpty();

    foreach ($bladeFiles as $bladeFile) {
        expect($bladeFile->getContents())
            ->not->toContain('capell-address::')
            ->not->toContain('x-capell-address');
    }
});
