<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\SiteAdminMetricsPage;
use Capell\Admin\Filament\Resources\InboundWebhookEvents\InboundWebhookEventResource;
use Capell\Admin\Tests\Fixtures\Metrics\SiteAdminMetricsTestCollector;
use Capell\Admin\Tests\Support\StoredWebhookEvent;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsDeveloper();
});

it('keeps Site metrics out of the menu until something registers a metric, and opens it by address', function (): void {
    expect(SiteAdminMetricsPage::shouldRegisterNavigation())->toBeFalse();
    get(SiteAdminMetricsPage::getUrl())->assertOk();

    resolve(MetricCollectorRegistry::class)->register(SiteAdminMetricsTestCollector::class);

    expect(SiteAdminMetricsPage::shouldRegisterNavigation())->toBeTrue();
});

it('keeps Webhook events out of the menu until one arrives, and opens it by address', function (): void {
    expect(InboundWebhookEventResource::shouldRegisterNavigation())->toBeFalse();
    get(InboundWebhookEventResource::getUrl('index'))->assertOk();

    StoredWebhookEvent::create();

    expect(InboundWebhookEventResource::shouldRegisterNavigation())->toBeTrue();
});
