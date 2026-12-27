<?php

declare(strict_types=1);

use Capell\Admin\Data\MarketingStudioActionData;
use Capell\Admin\Enums\MarketingStudioSectionEnum;
use Capell\Admin\Facades\CapellAdmin;

it('sorts visible marketing studio actions by section and sort order', function (): void {
    CapellAdmin::registerMarketingStudioAction(new MarketingStudioActionData(
        key: 'test.hidden',
        label: 'Hidden',
        url: '/admin/hidden',
        section: MarketingStudioSectionEnum::Campaigns,
        sort: 1,
        visible: false,
    ));

    CapellAdmin::registerMarketingStudioAction(new MarketingStudioActionData(
        key: 'test.audience',
        label: 'Audience',
        url: '/admin/audience',
        section: MarketingStudioSectionEnum::Audience,
        sort: 10,
    ));

    CapellAdmin::registerMarketingStudioAction(new MarketingStudioActionData(
        key: 'test.campaigns',
        label: 'Campaigns',
        url: '/admin/campaigns',
        section: MarketingStudioSectionEnum::Campaigns,
        sort: 20,
    ));

    $actions = CapellAdmin::getMarketingStudioActions();

    expect(array_keys($actions))->toContain(
        MarketingStudioSectionEnum::Campaigns->value,
        MarketingStudioSectionEnum::Audience->value,
    )
        ->and(collect($actions[MarketingStudioSectionEnum::Campaigns->value])->pluck('key')->all())
        ->toContain('test.campaigns')
        ->not->toContain('test.hidden')
        ->and(collect($actions[MarketingStudioSectionEnum::Audience->value])->pluck('key')->all())
        ->toContain('test.audience');
});

it('lists the actions of a section by their sort number, then by name', function (): void {
    foreach ([['late', 30], ['early', 10], ['middle b', 20], ['middle a', 20]] as [$label, $sort]) {
        CapellAdmin::registerMarketingStudioAction(new MarketingStudioActionData(
            key: 'order.' . $label,
            label: $label,
            url: '/admin/' . $sort,
            section: MarketingStudioSectionEnum::Audience,
            sort: $sort,
        ));
    }

    $labels = collect(CapellAdmin::getMarketingStudioActions()[MarketingStudioSectionEnum::Audience->value])
        ->filter(fn (MarketingStudioActionData $action): bool => str_starts_with($action->key, 'order.'))
        ->map(fn (MarketingStudioActionData $action): string => $action->resolvedLabel())
        ->values()
        ->all();

    expect($labels)->toBe(['early', 'middle a', 'middle b', 'late']);
});
