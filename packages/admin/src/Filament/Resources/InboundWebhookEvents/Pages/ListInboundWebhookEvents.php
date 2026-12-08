<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\InboundWebhookEvents\Pages;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Resources\InboundWebhookEvents\InboundWebhookEventResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Enums\InboundWebhookEventStatus;
use Capell\Core\Models\InboundWebhookEvent;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Override;

final class ListInboundWebhookEvents extends ListRecords
{
    use HasPrimaryHeaderAction;

    /** @return class-string<InboundWebhookEventResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<InboundWebhookEventResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::InboundWebhookEvent);

        return $resource;
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-admin::inbound_webhooks.list_subheading');
    }

    /** @return array<string, Tab> */
    #[Override]
    public function getTabs(): array
    {
        $counts = InboundWebhookEvent::query()
            ->whereIn('status', [InboundWebhookEventStatus::Failed, InboundWebhookEventStatus::Received])
            ->groupBy('status')
            ->selectRaw('status, count(*) as aggregate')
            ->pluck('aggregate', 'status');

        $tab = fn (InboundWebhookEventStatus $status, string $label, string $color): Tab => Tab::make($label)
            ->badge((int) ($counts[$status->value] ?? 0) ?: null)
            ->badgeColor($color)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $status));

        return [
            'all' => Tab::make(__('capell-admin::generic.all')),
            'failed' => $tab(InboundWebhookEventStatus::Failed, __('capell-admin::inbound_webhooks.statuses.failed'), 'danger'),
            'waiting' => $tab(InboundWebhookEventStatus::Received, __('capell-admin::inbound_webhooks.statuses.received'), 'warning'),
        ];
    }
}
