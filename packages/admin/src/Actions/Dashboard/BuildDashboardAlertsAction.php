<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Collects every status card contribution, merges those sharing a key and orders the cards.
 * A contributor that throws is logged and skipped, so one package never blanks the strip.
 */
final class BuildDashboardAlertsAction
{
    use AsFake;
    use AsObject;

    /** @return list<DashboardAlertData> */
    public function handle(Authenticatable $actor, ?int $siteId): array
    {
        // Contributors must check current authority, including role and team changes.
        return $this->build($actor, $siteId);
    }

    /** @return list<DashboardAlertData> */
    public function build(Authenticatable $actor, ?int $siteId): array
    {
        $cards = [];
        foreach (app()->tagged(DashboardAlertContributor::TAG) as $contributor) {
            if (! $contributor instanceof DashboardAlertContributor) {
                continue;
            }

            try {
                $alerts = $contributor->alerts($actor, $siteId);
            } catch (Throwable $throwable) {
                Log::warning('A dashboard status card contributor failed and was skipped.', ['contributor' => $contributor::class, 'exception' => $throwable::class]);

                continue;
            }

            foreach ($alerts as $alert) {
                if ($alert instanceof DashboardAlertData) {
                    $cards[$alert->key] = isset($cards[$alert->key]) ? $cards[$alert->key]->merge($alert) : $alert;
                }
            }
        }

        $cards = array_values($cards);
        usort($cards, static fn (DashboardAlertData $left, DashboardAlertData $right): int => [$left->sort, $left->key] <=> [$right->sort, $right->key]);

        return $cards;
    }
}
