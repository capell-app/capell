<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use Capell\Core\Enums\InboundWebhookEventStatus;
use Capell\Core\Models\InboundWebhookEvent;

/** One stored delivery, which is what puts Webhook events in the menu. */
final class StoredWebhookEvent
{
    public static function create(): InboundWebhookEvent
    {
        return InboundWebhookEvent::query()->create([
            'provider' => 'payments.example',
            'event_id' => 'evt_' . bin2hex(random_bytes(6)),
            'type' => 'invoice.paid',
            'occurred_at' => now(),
            'status' => InboundWebhookEventStatus::Processed,
            'payload' => ['id' => 1],
            'payload_hash' => hash('sha256', 'payload'),
            'handler' => 'Vendor\\Payments\\HandleInvoicePaid',
            'attempts' => 1,
        ]);
    }
}
