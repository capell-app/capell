<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Themes;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\Response;

/**
 * A theme preview renderer that can also show a record that is published like a page but is not one, such
 * as an article. Separate from {@see ThemePreviewRendererInterface} so a renderer written for pages alone keeps working.
 */
interface PreviewsPageLikeRecords
{
    /** @param  Model&Pageable<covariant Model>  $record */
    public function renderRecord(
        Theme $theme,
        Site $site,
        Model&Pageable $record,
        ?Language $language = null,
        ?SiteDomain $siteDomain = null,
    ): Response;
}
