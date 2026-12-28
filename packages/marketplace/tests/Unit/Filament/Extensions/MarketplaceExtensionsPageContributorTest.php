<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Marketplace\Filament\Actions\MarketplaceConnectionFormModel;
use Capell\Marketplace\Filament\Extenders\MarketplaceExtensionsPageExtender;
use Capell\Marketplace\Jobs\WarmMarketplaceCatalogueCacheJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;

it('says Marketplace still needs configuring when it has no address', function (): void {
    config(['capell-marketplace.marketplace.base_url' => null]);

    $content = view('capell-marketplace::filament.pages.extensions-page-marketplace-status', [
        'marketplaceConnection' => resolve(MarketplaceConnectionFormModel::class),
    ])->render();

    expect($content)
        ->toContain(__('capell-marketplace::marketplace.marketplace.status_badge'))
        ->toContain(__('capell-marketplace::marketplace.marketplace.status.needs_configuration.label'));
});

it('does not queue marketplace catalogue warming during Livewire update renders', function (): void {
    Bus::fake();
    Cache::flush();
    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);
    $extender = resolve(MarketplaceExtensionsPageExtender::class);
    $page = resolve(ExtensionsPage::class);

    app()->instance('request', Request::create('/livewire/update', Symfony\Component\HttpFoundation\Request::METHOD_POST));
    $extender->getBeforeTableContent($page);

    Bus::assertNotDispatchedAfterResponse(WarmMarketplaceCatalogueCacheJob::class);

    app()->instance('request', Request::create('/admin/extensions'));
    $extender->getBeforeTableContent($page);

    Bus::assertDispatchedAfterResponse(WarmMarketplaceCatalogueCacheJob::class);
});
