<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;

function runFooterLineMigration(): void
{
    (require dirname(__DIR__, 3) . '/database/migrations/2026_12_25_000010_let_the_footer_line_follow_the_business_name.php')->up();
}

/** @param array<string, mixed> $meta */
function siteWithFooterMeta(string $name, array $meta): Site
{
    $language = Language::query()->first() ?? Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations($language)->create(['name' => $name]);
    DB::table(TableName::resolve('translations'))->where('id', $site->translation?->id)->update(['meta' => json_encode($meta)]);

    return $site;
}

/** @return array<string, mixed> */
function storedFooterMeta(Site $site): array
{
    return json_decode((string) DB::table(TableName::resolve('translations'))->where('id', $site->translation?->id)->value('meta'), true);
}

it('puts a name that follows the business into the footer line the installer wrote', function (): void {
    $asInstalled = siteWithFooterMeta('Tideway Pottery', ['footer_copy' => '<p>&copy; :year Tideway Pottery</p>', 'label' => 'Pots']);
    $renamed = siteWithFooterMeta('Harbour Bakery', ['footer_copy' => '<p>&copy; :year Harbour Bakery</p>']);
    $renamed->update(['name' => 'Harbour Bread']);

    runFooterLineMigration();
    runFooterLineMigration();

    expect(storedFooterMeta($asInstalled))->toEqual(['footer_copy' => '© :year :name', 'label' => 'Pots'])
        ->and(storedFooterMeta($renamed))->toBe(['footer_copy' => '© :year :name']);
});

it('follows the title of the site in a line that holds its internal name', function (): void {
    $site = siteWithFooterMeta('Hollin', ['footer_copy' => '<p>&copy; :year Hollin</p>']);
    $site->translation?->update(['title' => 'Hollin | Stoves']);

    runFooterLineMigration();

    expect(storedFooterMeta($site))->toBe(['footer_copy' => '© :year :name']);
});

it('leaves a footer line somebody wrote as it is', function (string $line): void {
    $site = siteWithFooterMeta('Tideway Pottery', ['footer_copy' => $line]);

    runFooterLineMigration();

    expect(storedFooterMeta($site))->toBe(['footer_copy' => $line]);
})->with([
    'own words' => '<p>&copy; :year Tideway Pottery. Fired in Cornwall.</p>',
    'another name' => '<p>&copy; :year Tideway Holdings</p>',
    'no year' => '<p>&copy; Tideway Pottery</p>',
]);

it('publishes nothing from the old box that no page read', function (): void {
    $site = siteWithFooterMeta('Tideway Pottery', ['footer_copy' => '<p>&copy; :year Tideway Pottery</p>']);
    $site->update(['meta' => ['footer_content' => 'Never seen by a visitor']]);

    runFooterLineMigration();

    expect($site->refresh()->meta)->toHaveKey('footer_content', 'Never seen by a visitor')
        ->and(storedFooterMeta($site))->toBe(['footer_copy' => '© :year :name']);
});
