<?php

declare(strict_types=1);

use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

require_once dirname(__DIR__, 6) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class)->group('admin');

it('keeps the change, when and live marker on a phone and moves the other version columns to wider screens', function (): void {
    // Catches: every version column showing at 390 wide, pushing "Changed by" and "When" off the right edge.
    test()->actingAsAdmin();
    $page = Page::factory()->site(Site::factory()->withTranslations()->createOne())->createOne();
    Translation::factory()->translatable($page)->language(Language::factory()->createOne())->create(['title' => 'First']);
    $page->load(['translations', 'pageUrls']);
    $page->save();

    $html = Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class])->html();

    expect(versionHistoryHeaders($html, true))->toEqualCanonicalizing(['Version', 'Changed by', 'Type'])
        ->and(versionHistoryHeaders($html, false))->toContain('Change', 'When');
});

/** @return list<string> */
function versionHistoryHeaders(string $html, bool $hiddenOnPhone): array
{
    $headers = [];

    foreach (domElements(domXPath($html), '//th[contains(@class, "fi-ta-header-cell")]') as $header) {
        $label = trim((string) preg_replace('/\s+/', ' ', $header->textContent));

        if ($label !== '' && str_contains($header->getAttribute('class'), ':fi-visible') === $hiddenOnPhone) {
            $headers[] = $label;
        }
    }

    return $headers;
}

it('puts the focus on the history panel itself, so a phone does not scroll to a column heading', function (): void {
    // Catches: opening History focusing the "When" heading, which in German sits far enough right to push Restore off screen.
    test()->actingAsAdmin();
    $page = Page::factory()->site(Site::factory()->withTranslations()->createOne())->createOne();

    $action = Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->mountAction('versionHistory')
        ->instance()
        ->getMountedAction();

    expect($action?->getExtraModalWindowAttributes())->toMatchArray(['autofocus' => true, 'tabindex' => '-1']);
});
