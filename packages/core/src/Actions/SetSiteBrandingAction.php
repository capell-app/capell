<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Data\SiteBrandingData;
use Capell\Core\Models\Site;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** Replaces the site's colour overrides, preserving the installed theme and unrelated site metadata. */
final class SetSiteBrandingAction
{
    use AsFake;
    use AsObject;

    public function handle(Site $site, SiteBrandingData $branding): Site
    {
        $meta = $site->meta ?? [];
        $colors = $branding->colors();

        if ($colors === []) {
            unset($meta['branding']);
        } else {
            $meta['branding'] = ['theme_key' => $site->theme->key, 'colors' => $colors];
        }

        $site->meta = $meta;
        $site->save();

        return $site;
    }
}
