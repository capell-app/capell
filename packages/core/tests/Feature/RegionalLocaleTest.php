<?php

declare(strict_types=1);

use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Support\Locale\LanguageFallback;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/** Asks the framework for its translator again, as in an application with these language files of its own. */
function translatorWithOwnFiles(array $files): Translator
{
    $folder = sys_get_temp_dir() . '/capell-regional-' . bin2hex(random_bytes(6));

    foreach ($files as $name => $content) {
        File::ensureDirectoryExists(dirname($folder . '/' . $name));
        File::put($folder . '/' . $name, $content);
    }

    $loader = resolve('translation.loader');
    app()->useLangPath($folder);
    app()->forgetInstance('translation.loader');
    app()->forgetInstance('translator');
    Lang::clearResolvedInstances();
    array_map(resolve('translation.loader')->addJsonPath(...), $loader->jsonPaths());
    test()->folder = $folder;

    return resolve(Illuminate\Contracts\Translation\Translator::class);
}

afterEach(function (): void {
    if (property_exists($this, 'folder') && $this->folder !== null) {
        File::deleteDirectory($this->folder);
    }
});

it('looks in the language before it goes to the fallback', function (string $locale, array $expected): void {
    expect(LanguageFallback::locales([$locale, 'en']))->toBe($expected);
})->with([
    'a region' => ['de_DE', ['de_DE', 'de', 'en']],
    'written with a hyphen' => ['de-AT', ['de-AT', 'de', 'en']],
    'a script and a region' => ['zh_Hant_TW', ['zh_Hant_TW', 'zh_Hant', 'zh', 'en']],
    'the fallback of the same language' => ['en_GB', ['en_GB', 'en']],
    'no region' => ['de', ['de', 'en']],
]);

it('shows the words of the language on a regional locale, from both kinds of file', function (): void {
    app()->setLocale('de_DE');

    expect(__('capell::generic.page_not_found'))->toBe('Seite nicht gefunden')
        ->and(__('Hello!'))->toBe('Guten Tag!')
        ->and((string) new MailMessage()->line('Zwei neue Anfragen.')->render())->toContain('Guten Tag!')->toContain('Mit freundlichen Grüßen')->not->toContain('Regards,');

    app()->setLocale('en_GB');

    expect(__('capell::generic.page_not_found'))->toBe('Page not found')
        ->and(__('Hello!'))->toBe('Hello!');
});

it('keeps what an application wrote for the region, and fills the rest from the language', function (): void {
    $translator = translatorWithOwnFiles([
        'de/shop.php' => "<?php return ['cart' => 'Warenkorb', 'items' => '{1} ein Artikel|[2,*] :count Artikel'];",
        'de_AT/shop.php' => "<?php return ['cart' => 'Einkaufswagen'];",
        'de.json' => '{"Thanks": "Danke"}',
        'de_AT.json' => '{"Hello!": "Grüß Gott!"}',
        'zh_CN/shop.php' => "<?php return ['cart' => '购物车'];",
        'en/shop.php' => "<?php return ['cart' => 'Basket', 'items' => ':count items', 'pay' => 'Pay'];",
    ]);

    expect($translator->get('shop.cart', [], 'de_AT'))->toBe('Einkaufswagen')
        ->and($translator->choice('shop.items', 2, [], 'de_AT'))->toBe('2 Artikel')
        ->and($translator->get('shop.pay', [], 'de_AT'))->toBe('Pay')
        ->and($translator->get('Hello!', [], 'de_AT'))->toBe('Grüß Gott!')
        ->and($translator->get('Thanks', [], 'de_AT'))->toBe('Danke')
        ->and($translator->get('Regards,', [], 'de_AT'))->toBe('Mit freundlichen Grüßen')
        ->and($translator->get('shop.cart', [], 'zh_CN'))->toBe('购物车')
        ->and($translator->get('shop.cart', [], 'pt_BR'))->toBe('Basket')
        ->and($translator->hasForLocale('shop.items', 'de_AT'))->toBeFalse();
});

it('leaves the order an application sets on its translator', function (): void {
    app()->extend('translator', function (Translator $translator): Translator {
        $translator->determineLocalesUsing(static fn (array $locales): array => ['fr', ...$locales]);

        return $translator;
    });

    $translator = translatorWithOwnFiles([
        'fr/shop.php' => "<?php return ['cart' => 'Panier'];",
        'de/shop.php' => "<?php return ['cart' => 'Warenkorb'];",
    ]);

    expect($translator->get('shop.cart', [], 'de_DE'))->toBe('Panier');
});

it('stays the loader that extensions ask for, with every folder they gave it', function (): void {
    $loader = Lang::getLoader();

    expect($loader)->toBeInstanceOf(FileLoader::class)
        ->and(array_keys($loader->namespaces()))->toContain('capell', 'capell-core');
});

it('gives a new language the country its code usually stands for, and none that is only the code again', function (string $code, string $locale): void {
    expect(CreateDefaultLanguagesAction::run([$code])->sole()->locale)->toBe($locale);
})->with([
    'its own country' => ['de', 'de_DE'],
    'one country of another name' => ['cs', 'cs_CZ'],
    'several countries' => ['sv', 'sv'],
    'a country that was named' => ['pt_BR', 'pt_BR'],
    'a script' => ['sr_Latn', 'sr_Latn'],
]);
