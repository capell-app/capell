<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Actions\SiteDomains\NormalizeSiteDomainInputAction;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;

/** @internal */
final class ExistingSite
{
    /**
     * A site is recognised by its name, or by its address once it was renamed. The first site named to setup is the
     * one that is there, whatever it is called and wherever it moved to.
     */
    public static function find(string $name, string $url, bool $first): ?Site
    {
        $site = Site::query()->where('name', $name)->first();

        if ($site instanceof Site || Site::query()->doesntExist()) {
            return $site;
        }

        $address = NormalizeSiteDomainInputAction::run($url);

        return SiteDomain::query()
            ->where('domain', $address->host)
            ->where('path', $address->persistencePath())
            ->where('port', $address->port)
            ->first()
            ->site
            ?? ($first ? Site::query()->orderByDesc('default')->orderBy('id')->first() : null);
    }
}
