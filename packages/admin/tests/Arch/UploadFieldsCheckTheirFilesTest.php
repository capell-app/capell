<?php

declare(strict_types=1);

use Capell\Tests\Support\UncheckedUploadFields;

/*
 * An upload field checks its file as the media library does: it names the kinds of file it takes, or it has
 * StorableUploadRule.
 */
it('checks the file in every upload field', function (): void {
    $root = dirname(__DIR__, 4);
    $directories = array_map(static fn (string $directory): string => 'packages/' . basename(dirname($directory)) . '/src', glob($root . '/packages/*/src', GLOB_ONLYDIR) ?: []);

    expect($directories)->not->toBeEmpty()
        ->and(UncheckedUploadFields::scan($root, $directories))->toBe([], 'Add ->rule(new StorableUploadRule), or name the kinds of file the field takes.');
});

it('knows an upload field without a check', function (string $field, bool $reported): void {
    expect(UncheckedUploadFields::inSource("<?php\nuse Filament\\Forms\\Components\\FileUpload;\n" . $field) !== [])->toBe($reported);
})->with([
    'any file' => ['FileUpload::make("picture");', true],
    'any picture' => ['FileUpload::make("picture")->image();', true],
    'drawings by name' => ['FileUpload::make("picture")->acceptedFileTypes(["image/png", "image/svg+xml"]);', true],
    'a kind of field' => ['class Picture extends FileUpload {}', true],
    'with the check' => ['FileUpload::make("picture")->image()->rule(new StorableUploadRule);', false],
    'photos only' => ['FileUpload::make("picture")->acceptedFileTypes(["image/png", "image/jpeg"]);', false],
    'a file that is only read' => ['FileUpload::make("list")->storeFiles(false);', false],
    'a kind of field with the check' => ['class Picture extends FileUpload { function setUp(): void { $this->rule(new StorableUploadRule); } }', false],
]);
