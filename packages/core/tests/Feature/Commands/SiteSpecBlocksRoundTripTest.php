<?php

declare(strict_types=1);

use Capell\Core\Actions\BuildCapellSiteFromSpecAction;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Actions\ExportSiteSpecAction;
use Capell\Core\Actions\FindIgnoredSiteSpecFieldsAction;
use Capell\Core\Actions\PlanSiteSpecAction;
use Capell\Core\Actions\ValidateSiteSpecAction;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\SiteSpec\SiteSpecJson;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Symfony\Component\Console\Command\Command;

beforeEach(function (): void {
    CreateDefaultLanguagesAction::run(['en']);
    Queue::fake();
    $this->specDirectory = sys_get_temp_dir() . '/capell-site-spec-blocks-' . bin2hex(random_bytes(6));
    mkdir($this->specDirectory);
});

afterEach(function (): void {
    foreach (glob($this->specDirectory . '/*') ?: [] as $file) {
        unlink($file);
    }

    rmdir($this->specDirectory);
});

/** @return list<array<string, mixed>> */
function siteSpecBlocks(): array
{
    return [
        ['type' => 'hero', 'data' => ['heading' => 'Engines rebuilt', 'cta' => ['label' => 'Book', 'url' => '/contact']]],
        ['type' => 'rich-text', 'data' => ['content' => '<p>Family run since 1990.</p>']],
        ['type' => 'logos', 'data' => ['media_key' => 'abc123', 'heading' => 'Trusted by']],
    ];
}

/** @param list<array<string, mixed>> $blocks */
function blockBuiltSite(array $blocks): Site
{
    return BuildCapellSiteFromSpecAction::run(CapellSiteSpecData::validateAndCreate([
        'site' => ['name' => 'Harbour Garage'],
        'theme' => ['key' => 'default'],
        'pages' => [
            ['name' => 'Home', 'slug' => 'home', 'title' => 'Welcome', 'pageType' => 'default', 'sections' => [['type' => 'content', 'content' => '<p>Home.</p>']]],
            ['name' => 'Services', 'slug' => 'services', 'title' => 'What we do', 'pageType' => 'default', 'order' => 1, 'contentStructure' => 'blocks', 'blocks' => $blocks],
        ],
        'initialVisibility' => 'public',
        'acknowledgePublic' => true,
    ]));
}

function servicesTranslation(Site $site): Translation
{
    $page = $site->pages()->with('translations')->get()->first(
        static fn (Page $page): bool => ($page->translations->first()?->meta['slug'] ?? null) === 'services',
    );
    assert($page instanceof Page);
    $translation = $page->translations->first();
    assert($translation instanceof Translation);

    return $translation->fresh() ?? $translation;
}

it('stores a block-built page from a spec as blocks', function (): void {
    $translation = servicesTranslation(blockBuiltSite(siteSpecBlocks()));
    $page = $translation->translatable;
    assert($page instanceof Page);

    expect($page->content_structure)->toBe(ContentStructure::Blocks)
        ->and($translation->content)->toBe(siteSpecBlocks());
});

it('exports a block-built page and plans no change when the export is applied back', function (): void {
    $site = blockBuiltSite(siteSpecBlocks());

    $export = ExportSiteSpecAction::run($site, true);
    $services = collect($export->spec->pages)->firstWhere('slug', 'services');

    expect($services?->contentStructure)->toBe('blocks')
        ->and($services?->blocks)->toBe(siteSpecBlocks())
        ->and($services?->sections)->toBe([])
        ->and($export->omittedPages)->toBe([])
        ->and($export->omittedParts['block_media'] ?? [])->toBe(['Services: logos'])
        ->and(PlanSiteSpecAction::run($export->spec, $site)->hasChanges())->toBeFalse();
});

it('imports an exported block-built page into a new site unchanged', function (): void {
    $source = blockBuiltSite(siteSpecBlocks());
    $path = $this->specDirectory . '/site.json';
    $payload = json_decode(SiteSpecJson::encode(ExportSiteSpecAction::run($source, true)->spec), true, flags: JSON_THROW_ON_ERROR);
    // Another site: an unchanged spec would be recognised as the site it was imported to.
    $payload['site']['name'] = 'Harbour Garage North';
    file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));
    // A new site takes the install's default domain, which the source site holds here.
    DB::table('site_domains')->where('site_id', $source->getKey())->delete();

    $code = Artisan::call('capell:site-spec-import', ['spec' => $path]);
    expect($code)->toBe(Command::SUCCESS, Artisan::output());

    $imported = Site::query()->where('name', 'Harbour Garage North')->firstOrFail();

    // The file sorts object keys, so compare with keys sorted too.
    expect(SiteSpecJson::sortKeys((array) servicesTranslation($imported)->content))->toBe(SiteSpecJson::sortKeys(siteSpecBlocks()));
});

it('sanitises markup in block data on import', function (): void {
    $translation = servicesTranslation(blockBuiltSite([
        ['type' => 'rich-text', 'data' => ['content' => '<p>Hello</p><script>alert(1)</script>', 'items' => [['body' => '<img src=x onerror="alert(1)">']]]],
    ]));

    $content = (array) $translation->content;

    expect($content[0]['data']['content'])->toContain('<p>Hello</p>')->not->toContain('<script')
        ->and($content[0]['data']['items'][0]['body'])->not->toContain('onerror');
});

it('keeps plain text with a less-than sign, and a block with no data, as written', function (): void {
    $translation = servicesTranslation(blockBuiltSite([
        ['type' => 'hero', 'data' => ['heading' => 'I <3 Capell', 'note' => 'a < b']],
        ['type' => 'divider'],
    ]));

    expect($translation->content)->toBe([
        ['type' => 'hero', 'data' => ['heading' => 'I <3 Capell', 'note' => 'a < b']],
        ['type' => 'divider'],
    ]);
});

it('refuses a block that links to a script address', function (): void {
    $result = ValidateSiteSpecAction::run([
        'site' => ['name' => 'Harbour Garage'],
        'theme' => ['key' => 'default'],
        'pages' => [['name' => 'Home', 'slug' => 'home', 'title' => 'Welcome', 'pageType' => 'default', 'contentStructure' => 'blocks',
            'blocks' => [['type' => 'call-to-action', 'data' => ['cta' => ['url' => ' JavaScript:alert(1)']]]]]],
    ], [], [], []);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveKey('pages.0.blocks.0.data.cta.url');
});

it('plans no change for a stored block whose markup an import would strip', function (): void {
    $site = blockBuiltSite(siteSpecBlocks());
    $translation = servicesTranslation($site);
    $content = (array) $translation->content;
    $content[1]['data']['content'] = '<p>Family run since 1990.</p><iframe src="https://example.com"></iframe>';
    $translation->forceFill(['content' => $content])->save();

    expect(PlanSiteSpecAction::run(ExportSiteSpecAction::run($site, true)->spec, $site)->hasChanges())->toBeFalse();
});

it('refuses blocks on an HTML page and sections on a blocks page', function (): void {
    $page = ['name' => 'Home', 'slug' => 'home', 'title' => 'Welcome', 'pageType' => 'default'];
    $base = ['site' => ['name' => 'Harbour Garage'], 'theme' => ['key' => 'default']];

    $htmlWithBlocks = ValidateSiteSpecAction::run([...$base, 'pages' => [[...$page, 'blocks' => [['type' => 'hero']]]]], [], [], []);
    $blocksWithSections = ValidateSiteSpecAction::run([...$base, 'pages' => [[...$page, 'contentStructure' => 'blocks', 'sections' => [['type' => 'content', 'content' => '<p>x</p>']]]]], [], [], []);

    expect($htmlWithBlocks['valid'])->toBeFalse()
        ->and($htmlWithBlocks['errors'])->toHaveKey('pages.0.blocks')
        ->and($blocksWithSections['valid'])->toBeFalse()
        ->and($blocksWithSections['errors'])->toHaveKey('pages.0.sections');
});

it('warns about every spec field the import does not use', function (): void {
    $path = $this->specDirectory . '/site.json';
    file_put_contents($path, json_encode([
        'site' => ['name' => 'Harbour Garage', 'tagline' => 'Since 1990'],
        'theme' => ['key' => 'default', 'logo' => 'logo.png'],
        'pages' => [[
            'name' => 'Home', 'slug' => 'home', 'title' => 'Welcome', 'pageType' => 'default', 'url' => '/start',
            'sections' => [['type' => 'content', 'content' => '<p>Home.</p>', 'summary' => 'Intro', 'layout' => 'wide']],
        ]],
    ], JSON_THROW_ON_ERROR));

    $command = $this->artisan('capell:site-spec-import', ['spec' => $path, '--plan' => true]);
    assert($command instanceof PendingCommand);
    $command
        ->expectsOutputToContain('site.tagline, theme.logo, pages.0.url, pages.0.sections.0.summary, pages.0.sections.0.layout')
        ->assertExitCode(Command::SUCCESS);
});

it('finds no ignored field in an export', function (): void {
    $site = blockBuiltSite(siteSpecBlocks());
    $payload = json_decode(SiteSpecJson::encode(ExportSiteSpecAction::run($site, true)->spec), true, flags: JSON_THROW_ON_ERROR);

    expect(FindIgnoredSiteSpecFieldsAction::run($payload))->toBe([]);
});
