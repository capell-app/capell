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

it('renders subdivision flags as full tag sequences, never a bare black flag', function (string $code, string $tags): void {
    $html = resolve(FlagIconRenderer::class)
        ->render($code, 'Label')
        ->toHtml();

    expect($html)
        ->toContain("\u{1F3F4}" . $tags . "\u{E007F}")
        ->toContain('aria-label="Label"')
        ->not->toContain('<img');

    expect($html)->not->toContain(">\u{1F3F4}<");
})->with([
    'england' => ['gb-eng', "\u{E0067}\u{E0062}\u{E0065}\u{E006E}\u{E0067}"],
    'scotland' => ['gb-sct', "\u{E0067}\u{E0062}\u{E0073}\u{E0063}\u{E0074}"],
    'wales' => ['gb-wls', "\u{E0067}\u{E0062}\u{E0077}\u{E006C}\u{E0073}"],
]);

it('keeps optional address package components out of admin blades', function (): void {
    $bladeFiles = collect(File::allFiles(__DIR__ . '/../../../../resources/views'))
        ->filter(fn (SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.blade.php'));

    foreach ($bladeFiles as $bladeFile) {
        expect($bladeFile->getContents())
            ->not->toContain('capell-address::')
            ->not->toContain('x-capell-address');
    }
});
