<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\BuildFrontendSourceMapAction;
use Capell\Admin\Actions\Themes\BuildThemeEditorPreviewAction;
use Capell\Admin\Data\Themes\ThemeEditorStateData;
use Capell\Admin\Support\Blueprints\BlueprintSubjectOptions;
use Capell\Core\Actions\Upgrade\BuildUpgradeReadinessReportAction;
use Capell\Core\Data\Upgrade\UpgradeReadinessCheckData;
use Capell\Core\EventSourcing\Rollback\Validators\PageReferentialIntegrityRollbackValidator;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Support\Content\RecordTypeName;
use Filament\Facades\Filament;

beforeEach(function (): void {
    app()->setLocale('de');
});

it('names the parts of a page in German in its source map', function (): void {
    $page = Page::factory()
        ->withTranslations(Language::factory()->english()->create(), ['title' => 'Werkstatt', 'content' => '<p>Wir bauen Möbel.</p>'])
        ->create();

    expect(BuildFrontendSourceMapAction::run($page)->pluck('typeLabel')->all())
        ->toContain('Seite', 'Übersetzung der Seite', 'Seiteninhalt')
        ->not->toContain('Page')
        ->not->toContain('Page translation')
        ->not->toContain('Page content');
});

it('offers what a blueprint is for in German', function (): void {
    expect(BlueprintSubjectOptions::all())->toMatchArray(['page' => 'Seite', 'site' => 'Website'])
        ->and(BlueprintSubjectOptions::label('page'))->toBe('Seite');
});

it('says in German why an earlier version cannot come back', function (): void {
    $issues = new PageReferentialIntegrityRollbackValidator()->validate(Page::factory()->createOne(), [
        'attributes' => ['blueprint_id' => 987654, 'layout_id' => 987654, 'parent_id' => 987654],
    ]);

    expect($issues)->toHaveCount(3);

    foreach ($issues as $issue) {
        expect($issue->message)->toContain('gibt es nicht mehr')->not->toContain('no longer');
    }
});

it('shows the sample page of the theme editor in German', function (): void {
    $state = ThemeEditorStateData::defaults();
    $state->header['enabled'] = true;

    expect(BuildThemeEditorPreviewAction::run($state)->html)
        ->toContain('Theme-Vorschau')
        ->not->toContain('Theme preview')
        ->not->toContain('Shape the site system');
});

it('names every kind of record in German', function (): void {
    $sameInBothLanguages = ['blueprint', 'layout', 'theme'];
    $english = [];
    $resources = Filament::getPanel('admin')?->getResources() ?? [];

    expect($resources)->not->toBeEmpty();

    foreach ($resources as $resource) {
        app()->setLocale('en');
        $names = [mb_strtolower($resource::getModelLabel()), mb_strtolower($resource::getPluralModelLabel())];
        app()->setLocale('de');

        if (in_array($names[0], $sameInBothLanguages, true)) {
            continue;
        }

        if ($names[0] === mb_strtolower($resource::getModelLabel()) || $names[1] === mb_strtolower($resource::getPluralModelLabel())) {
            $english[] = $resource;
        }
    }

    expect($english)->toBe([]);
});

it('checks in German whether an upgrade can start', function (): void {
    $messages = BuildUpgradeReadinessReportAction::run()->checks;

    expect(collect($messages)->pluck('message')->implode(' '))
        ->toContain('Die Tabellen für Upgrades', 'Die Verbindung zur Datenbank steht.')
        ->not->toContain('available');
});

it('names the kind of a record in German, and an unknown kind after its class', function (): void {
    expect(RecordTypeName::one(new Page))->toBe('Seite')
        ->and(RecordTypeName::many(Page::class))->toBe('Seiten')
        ->and(RecordTypeName::one('App\\Models\\OpeningHours'))->toBe('Opening Hours');
});

it('names every upgrade check in German', function (): void {
    $labels = array_map(static fn (UpgradeReadinessCheckData $check): string => $check->label(), BuildUpgradeReadinessReportAction::run()->checks);

    expect($labels)->toContain('Tabellen für Upgrades', 'Verbindung zur Datenbank')
        ->and(new UpgradeReadinessCheckData('legacy_upgrade_command:capell-app/blog', true, '')->label())->toBe('Älterer Aktualisierungsschritt');
});

it('keeps the capital of a German noun inside a sentence', function (): void {
    expect(RecordTypeName::inSentence('Seiten'))->toBe('Seiten');

    app()->setLocale('en');

    expect(RecordTypeName::inSentence('Pages'))->toBe('pages');
});
