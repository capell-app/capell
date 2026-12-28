<?php

declare(strict_types=1);

use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('pages');

beforeEach(function (): void {
    $this->actingAsAdmin();
});

/** @param array<string, mixed> $meta */
function titledPage(string $title, array $meta = []): Translation
{
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->createOne();
    $page = Page::factory()->recycle($language)->site($site)->withTranslations($language, ['title' => $title], slug: 'fish')->published()->createOne();
    $translation = $page->translations()->sole();
    $translation->update(['meta' => [...$translation->meta ?? [], ...$meta]]);

    return $translation;
}

function pageForm(Translation $translation): Testable
{
    return Livewire::test(EditPage::class, ['record' => $translation->translatable_id])->assertSuccessful();
}

function headingAction(string $name, Translation $translation): TestAction
{
    return TestAction::make($name)->schemaComponent(sprintf('translations.record-%d.page-title-with-slug-input-wrapper.page-title', $translation->id), schema: 'form');
}

it('gives the heading a little formatting and leaves the title plain', function (): void {
    $translation = titledPage('Fish & Chips');

    pageForm($translation)
        ->mountAction(headingAction('editHeadingAsHtml', $translation))
        ->assertActionDataSet(['html' => 'Fish &amp; Chips'])
        ->setActionData(['html' => 'Fish <em onclick="alert(1)">&amp;</em> <span class="accent">Chips</span><script>alert(1)</script>'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSee(__('capell-admin::form.heading_formatted'))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($translation->refresh()->title)->toBe('Fish & Chips')
        ->and($translation->getMeta('title_html'))->toBe('Fish <em>&amp;</em> <span class="accent">Chips</span>')
        ->and($translation->slug)->toBe('fish');
});

it('shows the preview without anything that is not allowed', function (): void {
    $translation = titledPage('Fish');

    pageForm($translation)
        ->mountAction(headingAction('editHeadingAsHtml', $translation))
        ->setActionData(['html' => '<strong>Fish</strong><img src=x onerror="alert(1)"><span class="muted" style="color:red">y</span>'])
        ->assertMountedActionModalSeeHtml('<strong>Fish</strong><span class="muted">y</span>')
        ->assertMountedActionModalDontSeeHtml('<img src=x');
});

it('refuses a heading of tags without words', function (): void {
    $translation = titledPage('Fish');

    pageForm($translation)
        ->callAction(headingAction('editHeadingAsHtml', $translation), ['html' => '<em></em><br>'])
        ->assertHasFormErrors(['html']);
});

it('refuses a heading that is too long once it is written as HTML', function (): void {
    $translation = titledPage('Fish');

    pageForm($translation)
        ->callAction(headingAction('editHeadingAsHtml', $translation), ['html' => str_repeat('&', 400)])
        ->assertHasFormErrors(['html']);
});

it('keeps nothing beside the title when no formatting was added', function (): void {
    $translation = titledPage('Fish & Chips');

    pageForm($translation)
        ->callAction(headingAction('editHeadingAsHtml', $translation), ['html' => 'Fish &amp; Chips'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($translation->refresh()->meta)->not->toHaveKey('title_html');
});

it('takes the formatted heading away', function (): void {
    $translation = titledPage('Fish', ['title_html' => '<em>Fish</em>', 'summary' => 'Kept']);

    pageForm($translation)
        ->callAction(headingAction('removeFormattedHeading', $translation))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($translation->refresh()->meta)->not->toHaveKey('title_html')->toHaveKey('summary', 'Kept')
        ->and($translation->title)->toBe('Fish');
});

it('never changes the formatted heading with the title, says that the words differ and offers the new title', function (): void {
    $translation = titledPage('Fish', ['title_html' => '<em>Fish</em>']);
    $differ = __('capell-admin::form.heading_words_differ');

    pageForm($translation)
        ->assertDontSee($differ)
        ->fillForm([sprintf('translations.record-%d.title', $translation->id) => 'Chips'])
        ->assertSee($differ)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($translation->refresh()->title)->toBe('Chips')
        ->and($translation->getMeta('title_html'))->toBe('<em>Fish</em>');

    pageForm($translation)
        ->assertSee($differ)
        ->callAction(headingAction('useNewTitle', $translation))
        ->assertDontSee($differ)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($translation->refresh()->meta)->not->toHaveKey('title_html');
});

it('still asks for the plain title', function (): void {
    $translation = titledPage('Fish', ['title_html' => '<em>Fish</em>']);
    $title = sprintf('translations.record-%d.title', $translation->id);

    pageForm($translation)->fillForm([$title => ''])->call('save')->assertHasFormErrors([$title]);
});

it('cleans a heading that the browser sends past the window', function (): void {
    $translation = titledPage('Fish');

    pageForm($translation)
        ->set(sprintf('data.translations.record-%d.meta.title_html', $translation->id), '<b onclick="alert(1)">Fish</b><script>alert(1)</script>')
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($translation->refresh()->getMeta('title_html'))->toBe('<b>Fish</b>');
});

it('waits with the draft and leaves the live page alone until it is published', function (): void {
    $translation = titledPage('Fish');

    pageForm($translation)
        ->callAction(headingAction('editHeadingAsHtml', $translation), ['html' => '<em>Fish</em>'])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    expect($translation->refresh()->meta)->not->toHaveKey('title_html');

    pageForm($translation)
        ->assertFormSet([sprintf('translations.record-%d.meta.title_html', $translation->id) => '<em>Fish</em>'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($translation->refresh()->getMeta('title_html'))->toBe('<em>Fish</em>');
});

it('goes along when the page is copied', function (): void {
    $translation = titledPage('Fish', ['title_html' => '<em>Fish</em>']);
    $page = $translation->translatable;
    assert($page instanceof Page);

    $copy = ReplicatePageAction::run($page, resolve(ReplicatePageAction::class)->getDefaults($page));

    expect($copy->translations()->sole()->getMeta('title_html'))->toBe('<em>Fish</em>');
});
