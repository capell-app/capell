<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Agent\AgentPageReadinessWidget;
use Capell\Core\Actions\Properties\EvaluatePropertyCompletenessAction;
use Capell\Core\Data\Properties\PropertyCompletenessData;
use Capell\Core\Models\Page;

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
