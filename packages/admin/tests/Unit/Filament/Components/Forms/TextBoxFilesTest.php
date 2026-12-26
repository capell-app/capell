<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\Editor\TinyEditor;
use Capell\Admin\Support\Editor\TinyMceFiles;
use Capell\Admin\Tests\Fixtures\Livewire;
use Filament\Schemas\Schema;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\ViewErrorBag;

beforeEach(function (): void {
    view()->share('errors', new ViewErrorBag);
});

/** The text box as it is drawn on a page. */
function drawnTextBox(string $language = 'en', string $profile = 'default'): string
{
    $box = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([TinyEditor::make('content')->language($language)->profile($profile)])
        ->getComponents()[0] ?? null;

    throw_unless($box instanceof TinyEditor, RuntimeException::class, 'The text box was not registered.');

    return $box->toHtml();
}

/** @return list<string> */
function addressesIn(string $html): array
{
    preg_match_all('#https?:\\\\?/\\\\?/[^\s"\'<>]+#', $html, $found);

    return array_values(array_unique(array_map(stripslashes(...), $found[0])));
}

it('leaves TinyMCE away from a page without the text box', function (): void {
    expect(FilamentAsset::renderScripts())->not->toContain('tinymce')
        ->and(FilamentAsset::renderStyles())->not->toContain('tiny-css');
});

it('loads everything for the text box from the site itself', function (string $language, string $profile): void {
    $html = drawnTextBox($language, $profile);
    $elsewhere = array_filter(addressesIn($html), static fn (string $address): bool => ! str_starts_with($address, url('/')));

    expect($elsewhere)->toBe([])
        ->and($html)->toContain('data-tinymce="' . e(FilamentAsset::getScriptSrc('tinymce/tinymce.min', 'capell-admin')) . '"')
        ->toContain('x-load-src="' . e(FilamentAsset::getAlpineComponentSrc('text-box', 'capell-admin')) . '"')
        ->toContain('data-tinyeditor="' . e(FilamentAsset::getAlpineComponentSrc('tinyeditor', 'amidesfahani/filament-tinyeditor')) . '"')
        ->not->toContain('x-load-js');
})->with(['en', 'de', 'fr'])->with(['default', 'simple', 'minimal', 'full']);

it('labels the text box in the language of the admin, or in English where there are no labels', function (string $language, array $named, string $shown, string $file): void {
    config(['filament-tinyeditor.languages' => $named]);
    $html = drawnTextBox($language);

    expect($html)->toContain(sprintf("language: '%s'", $shown));
    $file === '' ? expect($html)->toContain("language_url: ''") : expect($html)->toContain($file);
})->with([
    'English' => ['en', [], 'en', ''],
    'German' => ['de', [], 'de', '/js/capell-admin/tinymce/langs/de.js'],
    'a language without labels' => ['fr', [], 'en', ''],
    'a language the site has a file for' => ['fr', ['fr' => '/labels/fr.js'], 'fr-FR', '/labels/fr.js'],
    'a language the site names with its country' => ['fr', ['fr-FR' => '/labels/fr.js'], 'fr-FR', '/labels/fr.js'],
    'the older spelling of a language' => ['pt_BR', ['pt_BR' => '/labels/pt.js'], 'pt-BR', '/labels/pt.js'],
]);

it('has a file for every plugin and style the profiles of the text box ask for', function (): void {
    $files = array_map(static fn (Js $file): string => $file->getId(), TinyMceFiles::assets());
    $plugins = collect((array) config('filament-tinyeditor.profiles'))->flatMap(static fn (array $profile): array => explode(' ', (string) $profile['plugins']))->unique();

    expect($plugins)->not->toBeEmpty();
    foreach ($plugins as $plugin) {
        expect($files)->toContain(sprintf('tinymce/plugins/%s/plugin.min', $plugin));
    }

    expect($files)->toContain(
        'tinymce/tinymce.min',
        'tinymce/themes/silver/theme.min',
        'tinymce/models/dom/model.min',
        'tinymce/icons/default/icons.min',
        'tinymce/skins/ui/oxide/skin',
        'tinymce/skins/ui/oxide/content',
        'tinymce/skins/ui/oxide-dark/skin',
        'tinymce/skins/ui/oxide-dark/content',
        'tinymce/skins/content/default/content',
        'tinymce/skins/content/dark/content',
        'tinymce/plugins/help/js/i18n/keynav/de',
        'tinymce/langs/de',
    );
});

it('knows when a site has a licence key for TinyMCE and takes it from there', function (mixed $key, bool $fromTinyMce): void {
    config(['filament-tinyeditor.version.licence_key' => $key]);

    expect(TinyMceFiles::comesFromTinyMce())->toBe($fromTinyMce)
        ->and(TinyMceFiles::scriptUrl())->toBe(FilamentAsset::getScriptSrc($fromTinyMce ? 'tinymce' : 'tinymce/tinymce.min', $fromTinyMce ? 'amidesfahani/filament-tinyeditor' : 'capell-admin'));
})->with([
    'no key' => ['no-api-key', false],
    'an empty key' => ['', false],
    'a key' => ['abc123', true],
]);
