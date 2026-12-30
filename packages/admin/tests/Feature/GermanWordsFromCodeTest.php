<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\BuildFrontendSourceMapAction;
use Capell\Admin\Actions\Themes\BuildThemeEditorPreviewAction;
use Capell\Admin\Data\Themes\ThemeEditorStateData;
use Capell\Admin\Support\Blueprints\BlueprintSubjectOptions;
use Capell\Core\EventSourcing\Rollback\Validators\PageReferentialIntegrityRollbackValidator;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;

beforeEach(function (): void {
    app()->setLocale('de');
});

it('names the parts of a page in German in its source map', function (): void {
    $page = Page::factory()
        ->withTranslations(Language::factory()->english()->create(), ['title' => 'Werkstatt', 'content' => '<p>Wir bauen Möbel.</p>'])
        ->create();

    expect(BuildFrontendSourceMapAction::run($page)->pluck('typeLabel')->all())
        ->toContain('Seite', 'Übersetzung der Seite', 'Seiteninhalt')
        ->not->toContain('Page', 'Page translation', 'Page content');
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
