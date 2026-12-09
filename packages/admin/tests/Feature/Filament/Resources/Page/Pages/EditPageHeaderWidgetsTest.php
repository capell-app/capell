<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Agent\AgentPageReadinessWidget;
use Capell\Core\Actions\Properties\EvaluatePropertyCompletenessAction;
use Capell\Core\Data\Properties\PropertyCompletenessData;
use Capell\Core\Models\Page;
use Livewire\Features\SupportEvents\SupportEvents;

use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

it('leaves an alerts widget with nothing to say off the page editor, so no empty row sits above the form', function (): void {
    test()->actingAsAdmin();
    EvaluatePropertyCompletenessAction::shouldRun()->andReturn(new PropertyCompletenessData([], []));
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);

    livewire(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertOk()
        ->assertDontSeeLivewire(AgentPageReadinessWidget::class);
});

it('still shows the alerts widget when it has an alert for the page', function (): void {
    test()->actingAsAdmin();
    EvaluatePropertyCompletenessAction::shouldRun()->andReturn(new PropertyCompletenessData(['product.price'], ['product.price']));
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);

    livewire(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertOk()
        ->assertSeeLivewire(AgentPageReadinessWidget::class);
});

it('shows an alert raised after the editor loaded once the page dispatches refresh-alerts', function (): void {
    test()->actingAsAdmin();
    $check = new class
    {
        public bool $incomplete = false;
    };
    EvaluatePropertyCompletenessAction::shouldRun()->andReturnUsing(static fn (): PropertyCompletenessData => $check->incomplete
        ? new PropertyCompletenessData(['product.price'], ['product.price'])
        : new PropertyCompletenessData([], []));
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);

    $editor = livewire(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSeeLivewire(AgentPageReadinessWidget::class);

    // The browser only sends an event to components that listen for it, such as
    // the web address table's refresh-alerts after the last address is deleted.
    expect(SupportEvents::getListenerEventNames($editor->instance()))->toContain('refresh-alerts');

    $check->incomplete = true;

    $editor->dispatch('refresh-alerts')
        ->assertSeeLivewire(AgentPageReadinessWidget::class);
});

it('gives the alerts check a copy of the page, so working out alerts cannot change the record being edited', function (): void {
    test()->actingAsAdmin();
    // An alerts check that loads or changes its record, as completeness checks may.
    EvaluatePropertyCompletenessAction::shouldRun()->andReturnUsing(static function (Page $page): PropertyCompletenessData {
        $page->setAttribute('name', 'Changed by the alerts check');

        return new PropertyCompletenessData([], []);
    });
    $page = Page::factory()->withTranslations()->createOne(['name' => 'Kept name', 'visible_from' => now()->subDay(), 'visible_until' => null]);

    $editor = livewire(EditPage::class, ['record' => $page->getRouteKey()]);

    expect($editor->instance()->getRecord()->getAttribute('name'))->toBe('Kept name');
});

it('renders the readiness alert with the editor instead of loading it after the page opens', function (): void {
    test()->actingAsAdmin();
    EvaluatePropertyCompletenessAction::shouldRun()->andReturn(new PropertyCompletenessData(['product.price'], ['product.price']));
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);

    get(PageResource::getUrl('edit', ['record' => $page]))
        ->assertOk()
        ->assertSeeText(__('capell-admin::agent.readiness_incomplete_title'));
});
